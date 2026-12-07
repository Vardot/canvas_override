<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_override\Unit;

use Drupal\canvas_override\Hook\CanvasOverrideHooks;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityDisplayRepositoryInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\field\FieldConfigInterface;
use Drupal\field\FieldStorageConfigInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that the layout field is shared by all translations.
 *
 * @coversDefaultClass \Drupal\canvas_override\Hook\CanvasOverrideHooks
 * @group canvas_override
 */
#[Group('canvas_override')]
class CanvasOverrideLayoutFieldTranslationTest extends UnitTestCase {

  /**
   * The layout field is created as not translatable.
   *
   * @covers ::ensureCanvasField
   */
  public function testLayoutFieldIsNotTranslatable(): void {
    require_once dirname(__DIR__, 3) . '/canvas_override.module';

    $field_storage = $this->createMock(FieldStorageConfigInterface::class);
    $field_storage->method('isLocked')->willReturn(TRUE);
    $field_storage_storage = $this->createMock(EntityStorageInterface::class);
    $field_storage_storage->method('load')->willReturn($field_storage);

    $created = [];
    $field = $this->createMock(FieldConfigInterface::class);
    $field_config_storage = $this->createMock(EntityStorageInterface::class);
    $field_config_storage->method('load')->willReturn(NULL);
    $field_config_storage->method('create')->willReturnCallback(
      function (array $values) use (&$created, $field) {
        $created = $values;
        return $field;
      }
    );
    $field->expects($this->once())->method('save');

    // The displays already hold the field. Both ways ensureCanvasField() may
    // read them are mocked: the display repository, and the display storage.
    $display = $this->createMock(EntityViewDisplayInterface::class);
    $display->method('getComponent')->willReturn(['type' => 'canvas_naive_render_sdc_tree']);
    $display_repository = $this->createMock(EntityDisplayRepositoryInterface::class);
    $display_repository->method('getViewDisplay')->willReturn($display);
    $display_storage = $this->createMock(EntityStorageInterface::class);
    $display_storage->method('load')->willReturn($display);

    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturnMap([
      ['field_storage_config', $field_storage_storage],
      ['field_config', $field_config_storage],
      ['entity_view_display', $display_storage],
    ]);
    $entity_type_repository = $this->createMock(EntityTypeRepositoryInterface::class);
    $entity_type_repository->method('getEntityTypeFromClass')->willReturn('field_config');

    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $entity_type_manager);
    $container->set('entity_type.repository', $entity_type_repository);
    $container->set('entity_display.repository', $display_repository);
    $container->set('messenger', $this->createMock(MessengerInterface::class));
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);

    CanvasOverrideHooks::ensureCanvasField('event_recap');

    $this->assertSame('event_recap', $created['bundle']);
    $this->assertArrayHasKey('translatable', $created);
    $this->assertFalse($created['translatable']);
  }

}
