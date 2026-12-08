<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_override\Unit;

use Drupal\canvas\Entity\ContentTemplate;
use Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItemList;
use Drupal\canvas_override\Storage\CanvasOverrideComponentTreeLoader;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\node\NodeInterface;
use Drupal\node\NodeTypeInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests which component tree field the Canvas editor edits.
 *
 * @coversDefaultClass \Drupal\canvas_override\Storage\CanvasOverrideComponentTreeLoader
 * @group canvas_override
 */
#[Group('canvas_override')]
class CanvasOverrideComponentTreeLoaderTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once dirname(__DIR__, 3) . '/canvas_override.module';
  }

  /**
   * Builds the loader for a bundle with the given component tree fields.
   *
   * @param string[] $field_map_order
   *   The component tree fields of the bundle, in field map order.
   */
  protected function createLoader(array $field_map_order): CanvasOverrideComponentTreeLoader {
    $node_type = $this->createMock(NodeTypeInterface::class);
    $node_type->method('getThirdPartySetting')
      ->with('canvas_override', 'enabled', FALSE)
      ->willReturn(TRUE);

    $node_type_storage = $this->createMock(EntityStorageInterface::class);
    $node_type_storage->method('load')->with('press_release')->willReturn($node_type);

    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->with('node_type')->willReturn($node_type_storage);

    $map = [];
    foreach ($field_map_order as $field_name) {
      $map['node'][$field_name] = [
        'type' => 'component_tree',
        'bundles' => ['press_release' => 'press_release'],
      ];
    }
    $entity_field_manager = $this->createMock(EntityFieldManagerInterface::class);
    $entity_field_manager->method('getFieldMapByFieldType')->willReturn($map);

    return new CanvasOverrideComponentTreeLoader(
      $entity_field_manager,
      $this->createMock(ModuleHandlerInterface::class),
      $entity_type_manager,
    );
  }

  /**
   * Builds a press release node that has the given fields.
   *
   * @param string[] $fields
   *   The field names the node has.
   */
  protected function createNode(array $fields): NodeInterface {
    $node = $this->createMock(NodeInterface::class);
    $node->method('bundle')->willReturn('press_release');
    $node->method('getEntityTypeId')->willReturn('node');
    $node->method('hasField')->willReturnCallback(
      static fn (string $field_name): bool => \in_array($field_name, $fields, TRUE)
    );
    return $node;
  }

  /**
   * The editor edits field_canvas_layout even when another field comes first.
   *
   * @covers ::getCanvasFieldName
   */
  public function testPrefersCanvasOverrideField(): void {
    $fields = ['field_canvas_components', 'field_canvas_layout'];
    $loader = $this->createLoader($fields);

    $this->assertSame('field_canvas_layout', $loader->getCanvasFieldName($this->createNode($fields)));
  }

  /**
   * A bundle without field_canvas_layout keeps the field map fallback.
   *
   * @covers ::getCanvasFieldName
   */
  public function testFallsBackToFieldMap(): void {
    $loader = $this->createLoader(['field_canvas_components']);

    $this->assertSame('field_canvas_components', $loader->getCanvasFieldName($this->createNode(['field_canvas_components'])));
  }

  /**
   * A seeded copy gets UUIDs of its own, the same on every load.
   */
  public function testSeedTree(): void {
    $node_a = '11111111-1111-4111-8111-111111111111';
    $node_b = '22222222-2222-4222-8222-222222222222';
    $template = [
      self::item('c0de0000-0000-4000-8000-000000000001'),
      self::item('c0de0000-0000-4000-8000-000000000002', 'c0de0000-0000-4000-8000-000000000001', 'content'),
      self::item('c0de0000-0000-4000-8000-000000000003', 'outside-the-template', 'content'),
    ];

    $a = CanvasOverrideComponentTreeLoader::seedTree($template, $node_a);
    $b = CanvasOverrideComponentTreeLoader::seedTree($template, $node_b);

    $this->assertSame($a, CanvasOverrideComponentTreeLoader::seedTree($template, $node_a));
    $this->assertSame([], \array_intersect(\array_column($a, 'uuid'), \array_column($template, 'uuid')));
    $this->assertSame([], \array_intersect(\array_column($a, 'uuid'), \array_column($b, 'uuid')));
    foreach ($a as $item) {
      $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $item['uuid']);
    }
    // Parents inside the template follow the copy; others are kept.
    $this->assertSame($a[0]['uuid'], $a[1]['parent_uuid']);
    $this->assertSame('outside-the-template', $a[2]['parent_uuid']);
    // Everything else is the template's.
    $this->assertSame(\array_column($template, 'inputs'), \array_column($a, 'inputs'));

    $this->assertSame($template, CanvasOverrideComponentTreeLoader::seedTree($template, NULL));
  }

  /**
   * A seeded copy is recognized in a duplicate of the entity it was for.
   *
   * Duplicating a node copies its component UUIDs unchanged.
   */
  public function testSeededCopyUuids(): void {
    $template = ['c0de0000-0000-4000-8000-000000000001', 'c0de0000-0000-4000-8000-000000000002'];
    $copy = \array_column(CanvasOverrideComponentTreeLoader::seedTree([
      self::item($template[0]),
      self::item($template[1], $template[0], 'content'),
    ], '11111111-1111-4111-8111-111111111111'), 'uuid');
    $own = 'f00d0000-0000-4000-8000-000000000001';

    $this->assertSame($copy, CanvasOverrideComponentTreeLoader::seededCopyUuids($template, [...$copy, $own, NULL]));
    $this->assertSame([], CanvasOverrideComponentTreeLoader::seededCopyUuids($template, [$own]));
    $this->assertSame([], CanvasOverrideComponentTreeLoader::seededCopyUuids(['c0de0000-0000-4000-8000-000000000009'], $copy));
  }

  /**
   * Builds a component tree item.
   *
   * @param string $uuid
   *   The component instance UUID.
   * @param string|null $parent_uuid
   *   The parent component UUID, NULL at the root.
   * @param string|null $slot
   *   The parent slot, NULL at the root.
   * @param string $content
   *   A text input, to tell stored copies apart.
   *
   * @return array<string, mixed>
   *   The item, as stored in a component tree field.
   */
  protected static function item(string $uuid, ?string $parent_uuid = NULL, ?string $slot = NULL, string $content = ''): array {
    return [
      'parent_uuid' => $parent_uuid,
      'slot' => $slot,
      'uuid' => $uuid,
      'component_id' => 'sdc.example.message',
      'component_version' => 'abc',
      'inputs' => json_encode(['content' => $content]),
      'label' => NULL,
    ];
  }

  /**
   * A per-content tree holds only its own slot content.
   *
   * Stored copies of template components are dropped (with any edit made to
   * them), their per-content children move to the root, deeper descendants
   * keep their parent, and the stored order is kept.
   */
  public function testPerContentSlotItems(): void {
    $template_uuids = ['t-branding', 't-message', 't-slot'];
    $stored = [
      self::item('t-branding'),
      self::item('t-message', content: 'edited copy of the shared message'),
      self::item('t-slot'),
      self::item('own-in-slot', 't-slot', 'content', 'in the exposed slot'),
      self::item('own-nested', 'own-in-slot', 'content', 'nested'),
      self::item('own-root', content: 'at the root'),
    ];

    $this->assertSame([
      self::item('own-in-slot', content: 'in the exposed slot'),
      self::item('own-nested', 'own-in-slot', 'content', 'nested'),
      self::item('own-root', content: 'at the root'),
    ], CanvasOverrideComponentTreeLoader::perContentSlotItems($stored, $template_uuids));
  }

  /**
   * A tree with no template copies is returned unchanged.
   */
  public function testPerContentSlotItemsKeepsOwnTree(): void {
    $stored = [
      self::item('own-root'),
      self::item('own-child', 'own-root', 'content'),
    ];

    $this->assertSame($stored, CanvasOverrideComponentTreeLoader::perContentSlotItems($stored, ['t-slot']));
    $this->assertSame([], CanvasOverrideComponentTreeLoader::perContentSlotItems([], ['t-slot']));
  }

  /**
   * Tests recognising an unchanged copy of the template tree.
   *
   * @covers ::isTemplateCopy
   */
  public function testIsTemplateCopy(): void {
    $template = [
      [
        'uuid' => 't-1',
        'component_id' => 'sdc.theme.heading',
        'component_version' => 'abc',
        'inputs' => ['text' => 'Hello', 'level' => ['value' => 2, 'tag' => 'h2']],
      ],
      [
        'uuid' => 't-2',
        'component_id' => 'sdc.theme.text',
        'component_version' => 'def',
        'parent_uuid' => 't-1',
        'slot' => 'content',
        'inputs' => ['body' => 'World'],
      ],
    ];
    // The same tree as Canvas stores it on the content item: inputs as JSON
    // with another key order, and an empty parent, slot and label.
    $stored = [
      [
        'parent_uuid' => NULL,
        'slot' => NULL,
        'uuid' => 't-1',
        'component_id' => 'sdc.theme.heading',
        'component_version' => 'abc',
        'inputs' => '{"level":{"tag":"h2","value":2},"text":"Hello"}',
        'label' => NULL,
      ],
      [
        'parent_uuid' => 't-1',
        'slot' => 'content',
        'uuid' => 't-2',
        'component_id' => 'sdc.theme.text',
        'component_version' => 'def',
        'inputs' => '{"body":"World"}',
        'label' => '',
      ],
    ];
    $this->assertTrue(CanvasOverrideComponentTreeLoader::isTemplateCopy($stored, $template));

    $changed = $stored;
    $changed[1]['inputs'] = '{"body":"Per-content text"}';
    $this->assertFalse(CanvasOverrideComponentTreeLoader::isTemplateCopy($changed, $template));

    $reordered = [$stored[1], $stored[0]];
    $this->assertFalse(CanvasOverrideComponentTreeLoader::isTemplateCopy($reordered, $template));

    $labelled = $stored;
    $labelled[0]['label'] = 'Main heading';
    $this->assertFalse(CanvasOverrideComponentTreeLoader::isTemplateCopy($labelled, $template));

    $this->assertFalse(CanvasOverrideComponentTreeLoader::isTemplateCopy([$stored[0]], $template));
    $this->assertFalse(CanvasOverrideComponentTreeLoader::isTemplateCopy([], []));

    // A copy seeded for one content item carries UUIDs of its own, and its
    // child still points at its own parent.
    $seeded = $stored;
    $seeded[0]['uuid'] = 'n-1';
    $seeded[1]['uuid'] = 'n-2';
    $seeded[1]['parent_uuid'] = 'n-1';
    $this->assertTrue(CanvasOverrideComponentTreeLoader::isTemplateCopy($seeded, $template));

    // The same components under another parent are a change.
    $moved = $seeded;
    $moved[1]['parent_uuid'] = 'n-2';
    $this->assertFalse(CanvasOverrideComponentTreeLoader::isTemplateCopy($moved, $template));
  }

  /**
   * A disabled content template is not copied into a new layout.
   *
   * @covers ::load
   */
  public function testLoadDoesNotSeedFromDisabledTemplate(): void {
    $template = new ContentTemplate([
      'id' => 'node.press_release.full',
      'content_entity_type_id' => 'node',
      'content_entity_type_bundle' => 'press_release',
      'content_entity_type_view_mode' => 'full',
      'status' => FALSE,
    ], 'content_template');

    $node_type = $this->createMock(NodeTypeInterface::class);
    $node_type->method('getThirdPartySetting')->willReturn(TRUE);
    $node_type_storage = $this->createMock(EntityStorageInterface::class);
    $node_type_storage->method('load')->willReturn($node_type);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturn($node_type_storage);

    $loader = new class(
      $this->createMock(EntityFieldManagerInterface::class),
      $this->createMock(ModuleHandlerInterface::class),
      $entity_type_manager,
      $template,
    ) extends CanvasOverrideComponentTreeLoader {

      public function __construct(
        EntityFieldManagerInterface $entity_field_manager,
        ModuleHandlerInterface $module_handler,
        EntityTypeManagerInterface $entity_type_manager,
        private readonly ContentTemplate $template,
      ) {
        parent::__construct($entity_field_manager, $module_handler, $entity_type_manager);
      }

      /**
       * {@inheritdoc}
       */
      protected function loadContentTemplate(NodeInterface $entity): ?ContentTemplate {
        return $this->template;
      }

    };

    // An empty field. Seeding would read the template's tree, which this
    // template cannot build without a container, so the test also fails if
    // the loader tries to.
    $item_list = new ComponentTreeItemList($this->createMock(FieldDefinitionInterface::class));

    $node = $this->createNode([CANVAS_OVERRIDE_FIELD_NAME]);
    $node->method('get')->with(CANVAS_OVERRIDE_FIELD_NAME)->willReturn($item_list);

    $this->assertSame($item_list, $loader->load($node));
    $this->assertTrue($item_list->isEmpty());
  }

  /**
   * Slot content holds no template component; a copied layout does.
   *
   * @covers ::isSlotContent
   */
  public function testIsSlotContent(): void {
    $template_uuids = ['t-branding', 't-slot'];
    $this->assertTrue(CanvasOverrideComponentTreeLoader::isSlotContent([
      self::item('own-root'),
      self::item('own-nested', 'own-root', 'content'),
    ], $template_uuids));
    $this->assertFalse(CanvasOverrideComponentTreeLoader::isSlotContent([
      self::item('t-branding'),
      self::item('own-root'),
    ], $template_uuids));
    $this->assertFalse(CanvasOverrideComponentTreeLoader::isSlotContent([], $template_uuids));
  }

  /**
   * Slot content goes into the slot, or after the template without it.
   *
   * @covers ::mergeSlotContent
   */
  public function testMergeSlotContent(): void {
    $template = [self::item('t-branding'), self::item('t-slot')];
    $stored = [
      self::item('t-branding', content: 'stale copy'),
      self::item('own-root', content: 'own'),
      self::item('own-nested', 'own-root', 'content', 'nested'),
    ];

    $this->assertSame([
      self::item('t-branding'),
      self::item('t-slot'),
      self::item('own-root', 't-slot', 'content', 'own'),
      self::item('own-nested', 'own-root', 'content', 'nested'),
    ], CanvasOverrideComponentTreeLoader::mergeSlotContent($template, $stored, 't-slot', 'content'));

    // The component that held the slot was removed with the slot: the content
    // goes after the template's own components instead of being lost.
    $this->assertSame([
      self::item('t-branding'),
      self::item('own-root', content: 'own'),
      self::item('own-nested', 'own-root', 'content', 'nested'),
    ], CanvasOverrideComponentTreeLoader::mergeSlotContent([self::item('t-branding')], $stored, 't-slot', 'content'));
  }

}
