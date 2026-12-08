<?php

declare(strict_types=1);

namespace Drupal\canvas_override\Storage;

use Drupal\canvas\Entity\ContentTemplate;
use Drupal\canvas\Entity\ComponentTreeEntityInterface;
use Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItem;
use Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItemList;
use Drupal\canvas\Storage\ComponentTreeLoader;
use Drupal\canvas_override\Hook\CanvasOverrideHooks;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\node\NodeInterface;

/**
 * Extends ComponentTreeLoader to allow per-node Canvas layouts.
 *
 * Bypasses the upstream entity type restriction for any node bundle that has
 * canvas_override enabled via third-party settings.
 *
 * When a per-entity canvas field is empty (first-time editor open), copies
 * the default ContentTemplate components into the node field so the template
 * layout becomes the starting point for per-entity customisation.
 *
 * A template with an exposed slot is different: the page always renders the
 * template's own components (the shared chrome) and places the per-entity
 * tree in the exposed slot. The node field then holds only that per-entity
 * slot content, so nothing is copied from the template, and copies of
 * template components stored by earlier versions are left out of the tree.
 */
class CanvasOverrideComponentTreeLoader extends ComponentTreeLoader {

  public function __construct(
    EntityFieldManagerInterface $entityFieldManager,
    ModuleHandlerInterface $moduleHandler,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct($entityFieldManager, $moduleHandler);
  }

  /**
   * {@inheritdoc}
   *
   * When loading a per-entity canvas tree that is empty (first editor open),
   * copies the default ContentTemplate components into the node so the editor
   * immediately shows, and the user can customise, the shared default layout
   * as their starting point.
   *
   * When the ContentTemplate has an exposed slot, the tree holds only the
   * per-entity slot content instead.
   *
   * @see self::perContentSlotItems()
   */
  public function load(ComponentTreeEntityInterface|FieldableEntityInterface $entity): ComponentTreeItemList {
    if ($entity instanceof ComponentTreeEntityInterface) {
      return $entity->getComponentTree();
    }

    $field_name = $this->getCanvasFieldName($entity);
    $item = $entity->get($field_name);
    \assert($item instanceof ComponentTreeItemList);

    if (!$entity instanceof NodeInterface) {
      return $item;
    }

    // Canvas does not render a disabled template, so it is no starting point
    // either: the editor starts empty, as for a type without a template.
    $template = $this->loadContentTemplate($entity);
    if (!$template instanceof ContentTemplate || !$template->status()) {
      return $item;
    }

    // The page renders the template's components around the exposed slot and
    // ignores stored copies of them, so the editor must not offer them: an
    // edit to a copy would be saved and never shown. Keep only the per-entity
    // slot content, which is what the page places in the slot.
    // @see \Drupal\canvas_override\Hook\CanvasOverrideHooks::buildExposedSlotHybrid()
    if (self::hasExposedSlot($template)) {
      if (!$item->isEmpty()) {
        $stored = $item->getValue();
        $own = self::perContentSlotItems($stored, self::templateUuids($template, $entity));
        if ($own !== $stored) {
          // In memory only: the next save from the editor stores the cleaned
          // tree, and the page already renders it the same way.
          $item->setValue($own);
        }
      }
      return $item;
    }

    // A tree stored while the template exposed a slot holds slot content only.
    // The page renders it in the slot the template used to expose, so the
    // editor shows the same merged tree; saving it stores a full layout.
    // @see \Drupal\canvas_override\Hook\CanvasOverrideHooks::slotFor()
    if (!$item->isEmpty() && $template->status()) {
      $former = \Drupal::state()->get(CanvasOverrideHooks::FORMER_EXPOSED_SLOTS_STATE, [])[$template->id()] ?? NULL;
      $stored = $item->getValue();
      if (\is_array($former) && self::isSlotContent($stored, self::templateUuids($template, $entity))) {
        $item->setValue(self::mergeSlotContent(
          $template->getComponentTree($entity)->getValue(),
          $stored,
          $former['component_uuid'] ?? NULL,
          $former['slot_name'] ?? NULL,
        ));
        return $item;
      }
    }

    // Seed from ContentTemplate only when the per-entity field is truly empty.
    // Copy the template component values into $item (the node's own field list)
    // rather than returning a dangling ComponentTreeItemList from
    // ContentTemplate::getComponentTree(). Returning a dangling list causes a
    // 500 error: content_moderation's entityFieldAccess hook calls getEntity()
    // on the list, gets a config-entity adapter whose getEntityTypeId() returns
    // "" and EntityTypeManager throws "The "" entity type does not exist."
    if ($item->isEmpty()) {
      $template_tree = $template->getComponentTree($entity);
      if (!$template_tree->isEmpty()) {
        // setValue() with the raw component array seeds the node's own list
        // in-memory without saving; the editor persists it on user save.
        // Each node gets its own component UUIDs: Canvas keys state such as
        // block form errors by component UUID alone, so copies sharing the
        // template's UUIDs would share that state across nodes.
        $item->setValue(self::seedTree($template_tree->getValue(), $entity->uuid()));
      }
    }

    return $item;
  }

  /**
   * Loads the full view mode content template for a node.
   *
   * @param \Drupal\node\NodeInterface $entity
   *   The node.
   *
   * @return \Drupal\canvas\Entity\ContentTemplate|null
   *   The content template, enabled or not, or NULL when there is none.
   */
  protected function loadContentTemplate(NodeInterface $entity): ?ContentTemplate {
    return ContentTemplate::loadForEntity($entity, 'full');
  }

  /**
   * Whether a template renders per-entity content in an exposed slot.
   *
   * Matches the condition the node page uses for the exposed-slot render.
   *
   * @see \Drupal\canvas_override\Hook\CanvasOverrideHooks::entityViewAlter()
   */
  public static function hasExposedSlot(ContentTemplate $template): bool {
    return $template->status() && $template->getExposedSlots() !== [];
  }

  /**
   * Whether a stored tree is an unchanged copy of a template's tree.
   *
   * The editor starts a content item without a per-content layout from a copy
   * of its content template (see ::load()). Saving that copy unchanged would
   * freeze the template into the item, so callers drop it instead. Differences
   * that come only from storage are ignored: inputs stored as JSON, and an
   * empty parent, slot or label. Component UUIDs are compared by position, not
   * by value, because a copy seeded for one content item may carry UUIDs of
   * its own: a component and its parent must sit at the same place in both
   * trees.
   *
   * @param array<int, array<string, mixed>> $stored
   *   The stored component tree items, as ComponentTreeItemList::getValue()
   *   returns them.
   * @param array<int, array<string, mixed>> $template
   *   The template's component tree items.
   *
   * @return bool
   *   TRUE when both trees hold the same components, in the same order, with
   *   the same inputs.
   */
  public static function isTemplateCopy(array $stored, array $template): bool {
    if ($stored === [] || \count($stored) !== \count($template)) {
      return FALSE;
    }
    return self::normalizeTree($stored) === self::normalizeTree($template);
  }

  /**
   * Normalizes a component tree for comparison.
   *
   * Each component UUID, and each parent UUID that points at a component of
   * the tree, is replaced by that component's position in the tree.
   *
   * @param array<int, array<string, mixed>> $items
   *   Component tree items.
   *
   * @return array<int, array<string, mixed>>
   *   The normalized items.
   */
  private static function normalizeTree(array $items): array {
    $items = \array_values($items);
    $positions = [];
    foreach ($items as $delta => $item) {
      if (\is_string($item['uuid'] ?? NULL)) {
        $positions[$item['uuid']] = $delta;
      }
    }
    return \array_map(static fn (array $item): array => self::normalizeTreeItem($item, $positions), $items);
  }

  /**
   * Returns tree items with their component instances updated.
   *
   * Canvas updates outdated component versions in a tree before it serves it
   * to the editor, and auto-saves the result. A copy of a template with
   * outdated components therefore holds newer versions than the template, and
   * still is an unchanged copy. The update runs on a detached copy of the
   * field, so neither the field nor its entity is changed.
   *
   * @param \Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItemList $field
   *   The component tree field the items belong in.
   * @param array<int, array<string, mixed>> $items
   *   The component tree items.
   *
   * @return array<int, array<string, mixed>>
   *   The items, updated as Canvas would update them.
   *
   * @see \Drupal\canvas\Controller\ApiLayoutController::buildRegion()
   */
  public static function updatedTreeItems(ComponentTreeItemList $field, array $items): array {
    $copy = clone $field;
    $copy->setContext(NULL, NULL);
    $copy->setValue($items);
    \Drupal::service('Drupal\canvas\ComponentSource\ComponentSourceManager')->updateComponentInstances($copy);
    return $copy->getValue();
  }

  /**
   * Normalizes a component tree item for comparison.
   *
   * @param array<string, mixed> $item
   *   A component tree item.
   * @param array<string, int> $positions
   *   The position of each component in the tree, keyed by its UUID.
   *
   * @return array<string, mixed>
   *   The item's identifying values, with inputs decoded and sorted by key,
   *   and component UUIDs replaced by their position in the tree.
   */
  private static function normalizeTreeItem(array $item, array $positions): array {
    $inputs = $item['inputs'] ?? [];
    if (\is_string($inputs)) {
      $inputs = \json_decode($inputs, TRUE) ?? [];
    }
    $sort = static function (mixed $value) use (&$sort): mixed {
      if (!\is_array($value)) {
        return $value;
      }
      \ksort($value);
      return \array_map($sort, $value);
    };
    $uuid = $item['uuid'] ?? NULL;
    $normalized = [
      'uuid' => \is_string($uuid) && isset($positions[$uuid]) ? $positions[$uuid] : $uuid,
      'component_id' => $item['component_id'] ?? NULL,
      'component_version' => $item['component_version'] ?? NULL,
      'inputs' => $sort($inputs),
    ];
    foreach (['parent_uuid', 'slot', 'label'] as $key) {
      $normalized[$key] = ($item[$key] ?? '') === '' ? NULL : $item[$key];
    }
    $parent = $normalized['parent_uuid'];
    if (\is_string($parent) && isset($positions[$parent])) {
      $normalized['parent_uuid'] = $positions[$parent];
    }
    return $normalized;
  }

  /**
   * Returns the UUIDs of a template's components.
   *
   * @return string[]
   *   The component instance UUIDs of the template's tree, followed by the
   *   UUIDs the same components get in a copy seeded for the entity, and the
   *   stored UUIDs of copies seeded for another entity (a duplicate of a node
   *   keeps the original's UUIDs).
   *
   * @see self::seedTree()
   */
  public static function templateUuids(ContentTemplate $template, FieldableEntityInterface $entity): array {
    $uuids = \array_column($template->getComponentTree($entity)->getValue(), 'uuid');
    $entity_uuid = $entity->uuid();
    if (!\is_string($entity_uuid) || $entity_uuid === '') {
      return $uuids;
    }
    $stored = $entity->hasField(\CANVAS_OVERRIDE_FIELD_NAME)
      ? \array_column($entity->get(\CANVAS_OVERRIDE_FIELD_NAME)->getValue(), 'uuid')
      : [];
    return \array_values(\array_unique(\array_merge(
      $uuids,
      \array_map(
        static fn (string $uuid): string => self::seededUuid($entity_uuid, $uuid),
        $uuids,
      ),
      self::seededCopyUuids($uuids, $stored),
    )));
  }

  /**
   * Returns the stored UUIDs that are seeded copies of template components.
   *
   * A seeded UUID starts with a part derived from the template component's
   * UUID alone (see ::seededUuid()), so a copy is recognized whichever entity
   * it was seeded for.
   *
   * @param string[] $template_uuids
   *   The component instance UUIDs of the template.
   * @param array<int, mixed> $stored_uuids
   *   The UUIDs of the stored per-entity tree.
   *
   * @return string[]
   *   The stored UUIDs seeded from a template component.
   */
  public static function seededCopyUuids(array $template_uuids, array $stored_uuids): array {
    $prefixes = [];
    foreach ($template_uuids as $uuid) {
      $prefixes[\substr(self::seededUuid('', $uuid), 0, 18)] = TRUE;
    }
    return \array_values(\array_filter(
      $stored_uuids,
      static fn (mixed $uuid): bool => \is_string($uuid) && isset($prefixes[\substr($uuid, 0, 18)]),
    ));
  }

  /**
   * Copies a template's tree for one entity, with UUIDs of its own.
   *
   * Every component UUID, and every parent UUID that points at one, is
   * replaced by a UUID derived from the entity's UUID and the template's.
   * The result is the same on every load, so an unchanged copy stays
   * unchanged, and no two entities share a component UUID.
   *
   * @param array<int, array<string, mixed>> $items
   *   The template's component tree items.
   * @param string|null $entity_uuid
   *   The UUID of the entity the copy is for.
   *
   * @return array<int, array<string, mixed>>
   *   The items with the entity's UUIDs; unchanged without an entity UUID.
   */
  public static function seedTree(array $items, ?string $entity_uuid): array {
    if ($entity_uuid === NULL || $entity_uuid === '') {
      return $items;
    }
    $map = [];
    foreach ($items as $item) {
      if (\is_string($item['uuid'] ?? NULL)) {
        $map[$item['uuid']] = self::seededUuid($entity_uuid, $item['uuid']);
      }
    }
    foreach ($items as &$item) {
      if (\is_string($item['uuid'] ?? NULL)) {
        $item['uuid'] = $map[$item['uuid']];
      }
      $parent = $item['parent_uuid'] ?? NULL;
      if (\is_string($parent) && isset($map[$parent])) {
        $item['parent_uuid'] = $map[$parent];
      }
    }
    return $items;
  }

  /**
   * Derives an entity's UUID for a template component.
   *
   * The first half (up to the version digit and the three digits after it)
   * depends on the template component alone, so a seeded copy is recognized
   * without knowing the entity it was seeded for; the second half depends on
   * the entity too.
   *
   * @param string $entity_uuid
   *   The entity's UUID.
   * @param string $template_uuid
   *   The template component's UUID.
   *
   * @return string
   *   A name-based (version 5 style) UUID.
   *
   * @see self::seededCopyUuids()
   */
  public static function seededUuid(string $entity_uuid, string $template_uuid): string {
    $component = \sha1('canvas_override:' . $template_uuid);
    $hash = \sha1($entity_uuid . ':' . $template_uuid);
    return \sprintf(
      '%s-%s-5%s-%x%s-%s',
      \substr($component, 0, 8),
      \substr($component, 8, 4),
      \substr($component, 12, 3),
      (\hexdec($hash[16]) & 0x3) | 0x8,
      \substr($hash, 17, 3),
      \substr($hash, 20, 12),
    );
  }

  /**
   * Filters a stored per-entity tree down to its own slot content.
   *
   * Drops stored copies of template components (same UUID as a template
   * component), and moves their per-entity children to the root, which is
   * where the exposed-slot render and the editor both expect slot content.
   * Deeper descendants keep their parent, which is per-entity too.
   *
   * @param array<int, array<string, mixed>> $items
   *   The stored component tree items, as ComponentTreeItemList::getValue()
   *   returns them.
   * @param string[] $template_uuids
   *   The component instance UUIDs of the template.
   *
   * @return array<int, array<string, mixed>>
   *   The per-entity items, in their stored order.
   */
  public static function perContentSlotItems(array $items, array $template_uuids): array {
    $template = \array_fill_keys($template_uuids, TRUE);
    $own = [];
    foreach ($items as $item) {
      $uuid = $item['uuid'] ?? NULL;
      if ($uuid === NULL || isset($template[$uuid])) {
        continue;
      }
      $parent = $item['parent_uuid'] ?? NULL;
      if (\is_string($parent) && isset($template[$parent])) {
        $item['parent_uuid'] = NULL;
        $item['slot'] = NULL;
      }
      $own[] = $item;
    }
    return $own;
  }

  /**
   * Whether a stored tree is slot content rather than a copied layout.
   *
   * A layout copied from the template always holds template components. A
   * tree holding none of them was stored while the template exposed a slot.
   *
   * @param array<int, array<string, mixed>> $stored
   *   The stored component tree items.
   * @param string[] $template_uuids
   *   The component instance UUIDs of the template.
   *
   * @return bool
   *   TRUE when the tree is not empty and holds no template component.
   */
  public static function isSlotContent(array $stored, array $template_uuids): bool {
    if ($stored === []) {
      return FALSE;
    }
    return \array_intersect(\array_column($stored, 'uuid'), $template_uuids) === [];
  }

  /**
   * Places a stored per-entity tree in a slot of the template's tree.
   *
   * Stored copies of template components are left out (see
   * ::perContentSlotItems()). The per-entity root items go into the given slot
   * of the given template component, or after the template's own components
   * when that component is not in the template (any more).
   *
   * @param array<int, array<string, mixed>> $template_items
   *   The template's component tree items.
   * @param array<int, array<string, mixed>> $stored
   *   The stored per-entity component tree items.
   * @param string|null $parent_uuid
   *   The UUID of the template component holding the slot.
   * @param string|null $slot
   *   The slot name.
   *
   * @return array<int, array<string, mixed>>
   *   The merged component tree items.
   */
  public static function mergeSlotContent(array $template_items, array $stored, ?string $parent_uuid, ?string $slot): array {
    $existing_uuids = \array_column($template_items, 'uuid');
    if (!\in_array($parent_uuid, $existing_uuids, TRUE)) {
      $parent_uuid = NULL;
      $slot = NULL;
    }

    $merged = $template_items;
    foreach (self::perContentSlotItems($stored, $existing_uuids) as $value) {
      if (\in_array($value['uuid'], $existing_uuids, TRUE)) {
        continue;
      }
      if (($value['parent_uuid'] ?? NULL) === NULL || ($value['parent_uuid'] ?? '') === '') {
        $value['parent_uuid'] = $parent_uuid;
        $value['slot'] = $slot;
      }
      $merged[] = $value;
      $existing_uuids[] = $value['uuid'];
    }
    return $merged;
  }

  /**
   * {@inheritdoc}
   */
  public function getCanvasFieldName(FieldableEntityInterface $entity): string {
    // For nodes with canvas_override enabled, bypass the upstream restriction.
    if ($entity instanceof NodeInterface) {
      $node_type = $this->entityTypeManager->getStorage('node_type')->load($entity->bundle());
      if ($node_type && $node_type->getThirdPartySetting('canvas_override', 'enabled', FALSE)) {
        // The page renders field_canvas_layout, so the editor must edit it,
        // even when the bundle has another component tree field.
        if ($entity->hasField(CANVAS_OVERRIDE_FIELD_NAME)) {
          return CANVAS_OVERRIDE_FIELD_NAME;
        }
        $map = $this->entityFieldManager->getFieldMapByFieldType(ComponentTreeItem::PLUGIN_ID);
        foreach ($map[$entity->getEntityTypeId()] ?? [] as $field_name => $info) {
          if (\in_array($entity->bundle(), $info['bundles'], TRUE)) {
            return $field_name;
          }
        }
        throw new \LogicException("Node bundle '{$entity->bundle()}' has canvas_override enabled but no component_tree field.");
      }
    }

    // Fall back to the original behavior for everything else.
    return parent::getCanvasFieldName($entity);
  }

}
