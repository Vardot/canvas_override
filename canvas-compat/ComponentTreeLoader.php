<?php

declare(strict_types=1);

// phpcs:ignoreFile
// cspell:disable
//
// OPTION 2 (issue #3621557): unpatched-Canvas replacement for
// Drupal\canvas\Storage\ComponentTreeLoader.
//
// This is a VERBATIM copy of Canvas's own ComponentTreeLoader with exactly two
// changes, identical to the #3567225 PHP patch:
//   1. the class is no longer `final`;
//   2. the promoted $entityFieldManager and $moduleHandler constructor
//      properties are `protected`, not `private` ($entityTypeManager stays
//      private, so a subclass may keep a property of that name).
// Everything else must stay byte-for-byte identical to Canvas.
//
// It is NOT autoloaded by the module's PSR-4 rules (it deliberately lives
// outside src/ and declares Canvas's namespace). It is required, under Canvas's
// own FQCN, by canvas_override.class_override.php ONLY when the installed Canvas
// still ships ComponentTreeLoader as `final` (i.e. the #3567225 patch is not
// applied). On patched Canvas — or any Canvas whose class is already
// un-finalised — this file is never loaded and Canvas's real class is used.
//
// MAINTENANCE: re-sync this copy with Canvas's src/Storage/ComponentTreeLoader.php
// on every Canvas release (re-apply the two changes above). Last synced with:
//   drupal/canvas 1.14.0
// canvas_override.class_override.php loads this copy only when Canvas's class
// matches it apart from those two changes; on any other Canvas release it
// stands aside. Raise the drupal/canvas requirement in composer.json when
// re-syncing.
//
// @see \Drupal\canvas_override\CanvasOverrideClassOverride
// @see https://www.drupal.org/project/canvas_override/issues/3621557
// @see https://www.drupal.org/project/canvas_override/issues/3567225

namespace Drupal\canvas\Storage;

use Drupal\canvas\Entity\ComponentTreeEntityInterface;
use Drupal\canvas\Entity\ContentTemplate;
use Drupal\canvas\Entity\Page;
use Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItem;
use Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItemList;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;

/**
 * Handles loading a component tree from entities.
 */
class ComponentTreeLoader {

  /**
   * Per-request memo of exposed-slot bundles, keyed by entity type.
   *
   * @var array<string, string[]>
   */
  private array $exposedSlotBundles = [];

  public function __construct(
    protected readonly EntityFieldManagerInterface $entityFieldManager,
    protected readonly ModuleHandlerInterface $moduleHandler,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Loads a component tree from an entity.
   *
   * @param \Drupal\canvas\Entity\ComponentTreeEntityInterface|\Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity that stores the component tree. If it does not specifically
   *   implement ComponentTreeEntityInterface, then it is expected to be a
   *   fieldable entity with at least one field that stores a component tree.
   *
   * @return \Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItemList
   */
  public function load(ComponentTreeEntityInterface|FieldableEntityInterface $entity): ComponentTreeItemList {
    if ($entity instanceof ComponentTreeEntityInterface) {
      return $entity->getComponentTree();
    }
    $field_name = $this->getCanvasFieldName($entity);
    $item = $entity->get($field_name);
    \assert($item instanceof ComponentTreeItemList);
    return $item;
  }

  /**
   * Loads every component tree stored on an entity.
   *
   * Unlike ::load(), this supports templated entities, which have one
   * `component_tree` field per exposed slot.
   *
   * @param \Drupal\canvas\Entity\ComponentTreeEntityInterface|\Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity.
   *
   * @return \Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItemList[]
   *   The entity's component tree lists (empty if it has none).
   */
  public function loadAll(ComponentTreeEntityInterface|FieldableEntityInterface $entity): array {
    if ($entity instanceof ComponentTreeEntityInterface) {
      return [$entity->getComponentTree()];
    }
    $map = $this->entityFieldManager->getFieldMapByFieldType(ComponentTreeItem::PLUGIN_ID);
    $lists = [];
    foreach ($map[$entity->getEntityTypeId()] ?? [] as $field_name => $info) {
      if (\in_array($entity->bundle(), $info['bundles'], TRUE) && $entity->hasField($field_name)) {
        $item = $entity->get($field_name);
        \assert($item instanceof ComponentTreeItemList);
        $lists[] = $item;
      }
    }
    return $lists;
  }

  /**
   * Finds the component tree list on an entity that holds a component instance.
   *
   * @param \Drupal\canvas\Entity\ComponentTreeEntityInterface|\Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity.
   * @param string $componentInstanceUuid
   *   The component instance UUID to locate.
   *
   * @return \Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItemList|null
   *   The list containing the instance, or NULL if none does.
   */
  public function findItemListContaining(ComponentTreeEntityInterface|FieldableEntityInterface $entity, string $componentInstanceUuid): ?ComponentTreeItemList {
    foreach ($this->loadAll($entity) as $list) {
      if ($list->getComponentTreeItemByUuid($componentInstanceUuid) !== NULL) {
        return $list;
      }
    }
    return NULL;
  }

  /**
   * Gets the Canvas field name from the entity.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity.
   *
   * @return string
   *   The Canvas field name, or throws an exception
   *   if not found or not supported entity type/bundle.
   *
   * @throws \LogicException
   */
  public function getCanvasFieldName(FieldableEntityInterface $entity): string {
    // @todo Remove this restriction once other entity types and bundles are
    //   allowed in https://drupal.org/i/3498525.
    $articles_allowed_only_on_tests = $entity->getEntityTypeId() === 'node' && $entity->bundle() === 'article' && (drupal_valid_test_ua() || $this->moduleHandler->moduleExists('canvas_test_article_fields'));
    if ($entity->getEntityTypeId() !== Page::ENTITY_TYPE_ID && !$articles_allowed_only_on_tests) {
      throw new \LogicException('For now Canvas only works if the entity is a canvas_page! Other entity types and bundles must use content templates for now, see https://drupal.org/i/3498525');
    }

    $map = $this->entityFieldManager->getFieldMapByFieldType(ComponentTreeItem::PLUGIN_ID);

    foreach ($map[$entity->getEntityTypeId()] ?? [] as $field_name => $info) {
      if (\in_array($entity->bundle(), $info['bundles'], TRUE)) {
        return $field_name;
      }
    }
    throw new \LogicException("This entity does not have a Canvas field!");
  }

  /**
   * Whether the bundle has an enabled template with exposed slots.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity whose bundle to check.
   *
   * @return bool
   *   TRUE if at least one enabled content template for the entity's type and
   *   bundle exposes at least one slot.
   */
  public function hasContentTemplateWithExposedSlots(FieldableEntityInterface $entity): bool {
    return \in_array(
      $entity->bundle(),
      $this->getBundlesWithExposedSlots($entity->getEntityTypeId()),
      TRUE,
    );
  }

  /**
   * Forgets the memoized exposed-slot bundles.
   *
   * Called when a content template is saved or deleted.
   *
   * @see \Drupal\canvas\Hook\ContentTemplateHooks::resetExposedSlotBundles()
   */
  public function resetExposedSlotBundles(): void {
    $this->exposedSlotBundles = [];
  }

  /**
   * Lists the bundles of an entity type with exposed slots.
   *
   * Only enabled `full` templates count: per-content editing uses the `full`
   * template.
   *
   * @param string $entity_type_id
   *   The content entity type ID.
   *
   * @return string[]
   *   The bundle IDs (values, deduplicated) with exposed slots. Empty if the
   *   entity type has no such bundle.
   */
  public function getBundlesWithExposedSlots(string $entity_type_id): array {
    if (\array_key_exists($entity_type_id, $this->exposedSlotBundles)) {
      return $this->exposedSlotBundles[$entity_type_id];
    }
    $storage = $this->entityTypeManager->getStorage(ContentTemplate::ENTITY_TYPE_ID);
    $enabled_templates = $storage->loadByProperties([
      'content_entity_type_id' => $entity_type_id,
      'content_entity_type_view_mode' => 'full',
      'status' => TRUE,
    ]);
    $bundles = [];
    foreach ($enabled_templates as $template) {
      \assert($template instanceof ContentTemplate);
      if (!empty($template->getExposedSlots())) {
        $bundles[$template->getTargetBundle()] = $template->getTargetBundle();
      }
    }
    return $this->exposedSlotBundles[$entity_type_id] = \array_values($bundles);
  }

}
