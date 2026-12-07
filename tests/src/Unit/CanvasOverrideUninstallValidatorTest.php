<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_override\Unit;

use Drupal\canvas_override\CanvasOverrideUninstallValidator;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that templates with an exposed slot keep Canvas Override in place.
 *
 * @coversDefaultClass \Drupal\canvas_override\CanvasOverrideUninstallValidator
 * @group canvas_override
 */
#[Group('canvas_override')]
class CanvasOverrideUninstallValidatorTest extends UnitTestCase {

  /**
   * Content template config, keyed by config name.
   *
   * @var array<string, array<string, mixed>>
   */
  protected array $templates = [
    'canvas.content_template.node.product_page.full' => [
      'id' => 'node.product_page.full',
      'status' => TRUE,
      'content_entity_type_bundle' => 'product_page',
      'exposed_slots' => [
        'product_body' => [
          'component_uuid' => 'c0de0000-0000-4000-8000-000000000003',
          'slot_name' => 'content',
          'label' => 'Product body',
        ],
      ],
    ],
    'canvas.content_template.node.product_page.teaser' => [
      'id' => 'node.product_page.teaser',
      'status' => TRUE,
      'content_entity_type_bundle' => 'product_page',
      'exposed_slots' => [],
    ],
    // A disabled template still counts: enabling it later must not be what
    // breaks the pages.
    'canvas.content_template.node.landing.full' => [
      'id' => 'node.landing.full',
      'status' => FALSE,
      'content_entity_type_bundle' => 'landing',
      'exposed_slots' => [
        'body' => [
          'component_uuid' => 'c0de0000-0000-4000-8000-000000000004',
          'slot_name' => 'content',
          'label' => 'Body',
        ],
      ],
    ],
    // "product" is a prefix of "product_page" in the config name, so the
    // bundle is checked on the config itself.
    'canvas.content_template.node.product.full' => [
      'id' => 'node.product.full',
      'status' => TRUE,
      'content_entity_type_bundle' => 'product',
      'exposed_slots' => [],
    ],
  ];

  /**
   * Builds a config factory holding the given content template config.
   *
   * @param array<string, array<string, mixed>> $templates
   *   Content template config, keyed by config name.
   */
  protected function createConfigFactory(array $templates): ConfigFactoryInterface {
    $config_factory = $this->createMock(ConfigFactoryInterface::class);
    $config_factory->method('listAll')->willReturnCallback(
      static fn (string $prefix): array => \array_values(\array_filter(
        \array_keys($templates),
        static fn (string $name): bool => \str_starts_with($name, $prefix),
      )),
    );
    $config_factory->method('loadMultiple')->willReturnCallback(
      function (array $names) use ($templates): array {
        $configs = [];
        foreach ($names as $name) {
          $config = $this->createMock(ImmutableConfig::class);
          $config->method('get')->willReturnCallback(
            static fn (string $key): mixed => $templates[$name][$key] ?? NULL,
          );
          $configs[$name] = $config;
        }
        return $configs;
      },
    );
    return $config_factory;
  }

  /**
   * Tests the lookup of templates with an exposed slot.
   *
   * @covers ::exposedSlotTemplateIds
   */
  public function testExposedSlotTemplateIds(): void {
    $config_factory = $this->createConfigFactory($this->templates);

    $this->assertSame(
      ['node.landing.full', 'node.product_page.full'],
      CanvasOverrideUninstallValidator::exposedSlotTemplateIds($config_factory),
    );
    $this->assertSame(
      ['node.product_page.full'],
      CanvasOverrideUninstallValidator::exposedSlotTemplateIds($config_factory, 'product_page'),
    );
    $this->assertSame([], CanvasOverrideUninstallValidator::exposedSlotTemplateIds($config_factory, 'product'));
    $this->assertSame([], CanvasOverrideUninstallValidator::exposedSlotTemplateIds($config_factory, 'article'));
  }

  /**
   * Tests that uninstalling is refused only while a slot is exposed.
   *
   * @covers ::validate
   */
  public function testValidate(): void {
    $validator = new CanvasOverrideUninstallValidator(
      $this->createConfigFactory($this->templates),
      $this->getStringTranslationStub(),
    );
    $reasons = $validator->validate('canvas_override');
    $this->assertCount(1, $reasons);
    $this->assertStringContainsString('node.landing.full, node.product_page.full', (string) $reasons[0]);

    $this->assertSame([], $validator->validate('node'));

    $without_slots = $this->templates;
    unset($without_slots['canvas.content_template.node.product_page.full'], $without_slots['canvas.content_template.node.landing.full']);
    $validator = new CanvasOverrideUninstallValidator(
      $this->createConfigFactory($without_slots),
      $this->getStringTranslationStub(),
    );
    $this->assertSame([], $validator->validate('canvas_override'));
  }

}
