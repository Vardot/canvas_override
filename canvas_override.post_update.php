<?php

/**
 * @file
 * Post update functions for Canvas Override.
 */

declare(strict_types=1);

use Drupal\canvas\Entity\ContentTemplate;
use Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItem;
use Drupal\canvas_override\CanvasOverrideServiceProvider;
use Drupal\canvas_override\Storage\CanvasOverrideComponentTreeLoader;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\NodeInterface;

/**
 * Removes the stored "off" setting from content types.
 *
 * Turning Canvas Override off on a content type stored "enabled: false", which
 * kept the content type depending on this module and blocked uninstalling it.
 */
function canvas_override_post_update_remove_disabled_setting(): void {
  $node_types = \Drupal::entityTypeManager()->getStorage('node_type')->loadMultiple();
  foreach ($node_types as $node_type) {
    $settings = $node_type->getThirdPartySettings('canvas_override');
    if (\array_key_exists('enabled', $settings) && !$settings['enabled']) {
      $node_type->unsetThirdPartySetting('canvas_override', 'enabled');
      $node_type->save();
    }
  }
}

/**
 * Moves exposed slot content into Canvas's own slot fields.
 *
 * Earlier versions rendered a content template's exposed slot from each
 * content item's field_canvas_layout. Canvas 1.14 stores, edits and renders
 * exposed slots itself, one `canvas_slot_` component tree field per slot, and
 * rejects a template whose exposed slot is stored under any other key.
 *
 * For each content template for content that exposes a slot under another
 * key, this creates the `canvas_slot_` field (or reuses it), stores the slot
 * under that field, moves each content item's slot content from
 * field_canvas_layout into it, and empties field_canvas_layout. Content stored
 * for a slot that a template has since stopped exposing becomes a full
 * per-content layout: the template's components with that content in the
 * slot, which is how earlier versions rendered it.
 */
function canvas_override_post_update_move_exposed_slot_content(array &$sandbox): string {
  $state_key = 'canvas_override.former_exposed_slots';

  if (!isset($sandbox['queue'])) {
    if (!CanvasOverrideServiceProvider::isComponentTreeLoaderExtendable()) {
      throw new \RuntimeException('Canvas Override cannot read per-content layouts on this Canvas release. Update drupal/canvas and drupal/canvas_override to matching releases, then run the database updates again.');
    }
    $sandbox['templates'] = [];
    $sandbox['queue'] = [];
    $templates = \Drupal::entityTypeManager()->getStorage(ContentTemplate::ENTITY_TYPE_ID)->loadByProperties([
      'content_entity_type_id' => 'node',
      'content_entity_type_view_mode' => 'full',
    ]);
    $former = \Drupal::state()->get($state_key, []);
    foreach ($templates as $template) {
      \assert($template instanceof ContentTemplate);
      $bundle = $template->getTargetBundle();
      $slots = $template->getExposedSlots();
      $legacy = \array_filter($slots, static fn (string|int $key): bool => !\str_starts_with((string) $key, 'canvas_slot_'), \ARRAY_FILTER_USE_KEY);
      $mode = NULL;
      $slot = NULL;
      if ($legacy !== []) {
        // Earlier versions supported one exposed slot.
        $key = (string) \array_key_first($legacy);
        $slot = $legacy[$key];
        $field_name = \substr('canvas_slot_' . \preg_replace('/^field_/', '', $key), 0, FieldStorageConfig::NAME_MAX_LENGTH);
        $storage = FieldStorageConfig::loadByName('node', $field_name);
        if ($storage === NULL) {
          FieldStorageConfig::create([
            'field_name' => $field_name,
            'entity_type' => 'node',
            'type' => ComponentTreeItem::PLUGIN_ID,
          ])->save();
        }
        elseif ($storage->getType() !== ComponentTreeItem::PLUGIN_ID) {
          throw new \RuntimeException(\sprintf('The field %s exists and is not a component tree field, so the exposed slot of %s cannot be moved to it.', $field_name, $template->id()));
        }
        if (FieldConfig::loadByName('node', $bundle, $field_name) === NULL) {
          FieldConfig::create([
            'field_name' => $field_name,
            'entity_type' => 'node',
            'bundle' => $bundle,
            'label' => (string) ($slot['label'] ?? $field_name),
          ])->save();
        }
        $mode = $field_name;
      }
      elseif ($slots === [] && isset($former[$template->id()])) {
        $slot = $former[$template->id()];
        $mode = '';
      }
      if ($mode === NULL) {
        continue;
      }
      $sandbox['templates'][$template->id()] = [
        'bundle' => $bundle,
        'field' => $mode,
        'legacy_key' => $mode === '' ? NULL : $key,
        'component_uuid' => (string) ($slot['component_uuid'] ?? ''),
        'slot_name' => (string) ($slot['slot_name'] ?? ''),
      ];
      $nids = \Drupal::entityQuery('node')
        ->accessCheck(FALSE)
        ->condition('type', $bundle)
        ->execute();
      foreach ($nids as $nid) {
        $sandbox['queue'][] = [(int) $nid, $template->id()];
      }
    }
    $sandbox['total'] = \count($sandbox['queue']);
    $sandbox['moved'] = 0;
  }

  $node_storage = \Drupal::entityTypeManager()->getStorage('node');
  foreach (\array_splice($sandbox['queue'], 0, 25) as [$nid, $template_id]) {
    $node = $node_storage->load($nid);
    $info = $sandbox['templates'][$template_id];
    if (!$node instanceof NodeInterface || !$node->hasField(\CANVAS_OVERRIDE_FIELD_NAME) || $node->get(\CANVAS_OVERRIDE_FIELD_NAME)->isEmpty()) {
      continue;
    }
    $template = ContentTemplate::load($template_id);
    \assert($template instanceof ContentTemplate);
    $template_uuids = CanvasOverrideComponentTreeLoader::templateUuids($template, $node);
    $own = CanvasOverrideComponentTreeLoader::perContentSlotItems($node->get(\CANVAS_OVERRIDE_FIELD_NAME)->getValue(), $template_uuids);
    if ($info['field'] !== '') {
      // A slot field holds its tree with empty parents at the root.
      $node->set($info['field'], $own);
      foreach (\array_keys($node->getTranslationLanguages()) as $langcode) {
        $node->getTranslation($langcode)->set(\CANVAS_OVERRIDE_FIELD_NAME, []);
      }
    }
    elseif (\array_intersect(\array_column($node->get(\CANVAS_OVERRIDE_FIELD_NAME)->getValue(), 'uuid'), $template_uuids) === []) {
      // Slot content only, for a slot the template no longer exposes: make it
      // a full layout of the template with the content in that slot.
      $template_items = $template->getComponentTree($node)->getValue();
      $has_parent = \in_array($info['component_uuid'], \array_column($template_items, 'uuid'), TRUE);
      foreach ($own as $item) {
        if (($item['parent_uuid'] ?? NULL) === NULL || $item['parent_uuid'] === '') {
          $item['parent_uuid'] = $has_parent ? $info['component_uuid'] : NULL;
          $item['slot'] = $has_parent ? $info['slot_name'] : NULL;
        }
        $template_items[] = $item;
      }
      $node->set(\CANVAS_OVERRIDE_FIELD_NAME, CanvasOverrideComponentTreeLoader::seedTree($template_items, $node->uuid()));
    }
    else {
      continue;
    }
    $node->setNewRevision(FALSE);
    $node->setSyncing(TRUE);
    $node->save();
    $sandbox['moved']++;
  }

  $sandbox['#finished'] = $sandbox['total'] === 0 ? 1 : 1 - \count($sandbox['queue']) / $sandbox['total'];
  if ($sandbox['#finished'] >= 1) {
    // Store each slot under its field last, so a run that stops halfway
    // finds the slot under its earlier key and finishes the move.
    foreach ($sandbox['templates'] as $template_id => $info) {
      $template = ContentTemplate::load($template_id);
      if ($info['legacy_key'] === NULL || !$template instanceof ContentTemplate) {
        continue;
      }
      $rekeyed = [];
      foreach ($template->getExposedSlots() as $slot_key => $definition) {
        $rekeyed[$slot_key === $info['legacy_key'] ? $info['field'] : $slot_key] = $definition;
      }
      $template->set('exposed_slots', $rekeyed)->save();
    }
    \Drupal::state()->delete($state_key);
    return (string) \t('Moved the exposed slot content of @count content items into Canvas slot fields.', ['@count' => $sandbox['moved']]);
  }
  return '';
}
