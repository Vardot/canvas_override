<?php

declare(strict_types=1);

namespace Drupal\canvas_override\Storage;

use Drupal\canvas\Entity\ContentTemplate;
use Drupal\canvas\Entity\ComponentTreeEntityInterface;
use Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItem;
use Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItemList;
use Drupal\canvas\Storage\ComponentTreeLoader;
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

    $template = ContentTemplate::loadForEntity($entity, 'full');
    if (!$template instanceof ContentTemplate) {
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
        $item->setValue($template_tree->getValue());
      }
    }

    return $item;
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
   * Returns the UUIDs of a template's components.
   *
   * @return string[]
   *   The component instance UUIDs of the template's tree.
   */
  public static function templateUuids(ContentTemplate $template, FieldableEntityInterface $entity): array {
    return \array_column($template->getComponentTree($entity)->getValue(), 'uuid');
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
