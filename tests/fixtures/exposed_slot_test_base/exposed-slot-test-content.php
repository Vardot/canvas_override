<?php

/**
 * @file
 * Creates the Product page content template and the exposed slot test content.
 *
 * Run after the exposed_slot_test_base recipe:
 *
 * @code
 * drush php:script tests/fixtures/exposed_slot_test_base/exposed-slot-test-content.php
 * @endcode
 *
 * The content template shows a site branding block, a shared message and a
 * title component whose "content" slot is exposed for per-content components.
 * Three published products are created, or re-created on a re-run:
 *
 * - "Exposed slot new content": no per-content layout yet.
 * - "Exposed slot existing content": a per-content layout stored the way
 *   earlier versions seeded it: copies of the template components (with the
 *   shared message changed in the copy), one per-content message inside the
 *   exposed slot and one per-content block at the root.
 * - "Exposed slot editor content": no per-content layout yet, for the
 *   scenario that adds a component in the Canvas editor.
 */

declare(strict_types=1);

use Drupal\canvas\Entity\Component;
use Drupal\canvas\Entity\ContentTemplate;
use Drupal\node\Entity\Node;

$bundle = 'product_page';

$version = static function (string $id): string {
  $component = Component::load($id);
  if (!$component instanceof Component) {
    throw new \RuntimeException("The $id Canvas component does not exist on this site.");
  }
  return $component->getActiveVersion();
};

$branding = [
  'uuid' => 'c0de0000-0000-4000-8000-000000000001',
  'component_id' => 'block.system_branding_block',
  'component_version' => $version('block.system_branding_block'),
  'inputs' => [
    'label' => 'Site branding',
    'label_display' => '0',
    'use_site_logo' => TRUE,
    'use_site_name' => TRUE,
    'use_site_slogan' => FALSE,
  ],
];
$message = [
  'uuid' => 'c0de0000-0000-4000-8000-000000000002',
  'component_id' => 'sdc.navigation.message',
  'component_version' => $version('sdc.navigation.message'),
  'inputs' => ['type' => 'status', 'content' => 'SHARED TEMPLATE MESSAGE'],
];
$slot_parent = [
  'uuid' => 'c0de0000-0000-4000-8000-000000000003',
  'component_id' => 'sdc.navigation.title',
  'component_version' => $version('sdc.navigation.title'),
  'inputs' => [],
];

$template = ContentTemplate::load("node.$bundle.full") ?? ContentTemplate::create([
  'id' => "node.$bundle.full",
  'content_entity_type_id' => 'node',
  'content_entity_type_bundle' => $bundle,
  'content_entity_type_view_mode' => 'full',
]);
$template->set('component_tree', [$branding, $message, $slot_parent]);
$template->set('exposed_slots', [
  'product_body' => [
    'label' => 'Product body',
    'component_uuid' => $slot_parent['uuid'],
    'slot_name' => 'content',
  ],
]);
$template->setStatus(TRUE);
foreach ($template->getTypedData()->validate() as $violation) {
  throw new \RuntimeException('Invalid content template: ' . $violation->getPropertyPath() . ': ' . $violation->getMessage());
}
$template->save();

$stale_copy = $message;
$stale_copy['inputs']['content'] = 'STALE COPY OF THE SHARED MESSAGE';
$layouts = [
  'Exposed slot new content' => [],
  'Exposed slot existing content' => [
    $branding,
    $stale_copy,
    $slot_parent,
    [
      'uuid' => 'c0de0000-0000-4000-8000-000000000011',
      'component_id' => 'sdc.navigation.message',
      'component_version' => $message['component_version'],
      'parent_uuid' => $slot_parent['uuid'],
      'slot' => 'content',
      'inputs' => ['type' => 'status', 'content' => 'PER-CONTENT SLOT MESSAGE'],
    ],
    [
      'uuid' => 'c0de0000-0000-4000-8000-000000000012',
      'component_id' => 'block.system_powered_by_block',
      'component_version' => $version('block.system_powered_by_block'),
      'inputs' => ['label' => 'Powered by Drupal', 'label_display' => '0'],
    ],
  ],
  'Exposed slot editor content' => [],
];

$storage = \Drupal::entityTypeManager()->getStorage('node');
foreach ($layouts as $title => $layout) {
  $storage->delete($storage->loadByProperties(['type' => $bundle, 'title' => $title]));
  $node = Node::create(['type' => $bundle, 'title' => $title, 'status' => 1, 'uid' => 1]);
  if ($node->hasField('moderation_state')) {
    $node->set('moderation_state', 'published');
  }
  $node->set(CANVAS_OVERRIDE_FIELD_NAME, $layout);
  $node->save();
  echo "$title: node/{$node->id()}\n";
}
