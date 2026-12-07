<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_override\Unit;

use Drupal\canvas_override\Hook\CanvasOverrideHooks;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\field\FieldConfigInterface;
use Drupal\field\FieldStorageConfigInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that turning Canvas Override on creates no view display.
 *
 * @coversDefaultClass \Drupal\canvas_override\Hook\CanvasOverrideHooks
 * @group canvas_override
 */
#[Group('canvas_override')]
class CanvasOverrideEnsureCanvasFieldTest extends UnitTestCase {

  /**
   * Only the existing "default" display gets the field; "full" is not made.
   *
   * A new "full" display would stop the full view falling back to "default"
   * and hide every field it does not list.
   *
   * @covers ::ensureCanvasField
   */
  public function testNoFullDisplayIsCreated(): void {
    require_once dirname(__DIR__, 3) . '/canvas_override.module';

    $field_storage = $this->createMock(FieldStorageConfigInterface::class);
    $field_storage->method('isLocked')->willReturn(TRUE);
    $field_storage_storage = $this->createMock(EntityStorageInterface::class);
    $field_storage_storage->method('load')->with('node.field_canvas_layout')->willReturn($field_storage);

    // The content type does not have the field yet: ensureCanvasField() only
    // sets up the displays when it adds the field.
    $field_config = $this->createMock(FieldConfigInterface::class);
    $field_config->expects($this->once())->method('save');
    $field_config_storage = $this->createMock(EntityStorageInterface::class);
    $field_config_storage->method('load')->with('node.department.field_canvas_layout')
      ->willReturn(NULL);
    $field_config_storage->method('create')->willReturn($field_config);

    $default_display = $this->createMock(EntityViewDisplayInterface::class);
    $default_display->method('getComponent')->willReturn(NULL);
    $default_display->expects($this->once())->method('setComponent')
      ->with('field_canvas_layout', $this->anything())
      ->willReturnSelf();
    $default_display->expects($this->once())->method('save');

    $display_storage = $this->createMock(EntityStorageInterface::class);
    $display_storage->method('load')->willReturnMap([
      ['node.department.full', NULL],
      ['node.department.default', $default_display],
    ]);
    $display_storage->expects($this->never())->method('create');

    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturnMap([
      ['field_storage_config', $field_storage_storage],
      ['field_config', $field_config_storage],
      ['entity_view_display', $display_storage],
    ]);

    // No entity_display.repository service: its getViewDisplay() creates a
    // missing display, so the container throws if the code reaches for it.
    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $entity_type_manager);
    $entity_type_repository = $this->createMock(EntityTypeRepositoryInterface::class);
    $entity_type_repository->method('getEntityTypeFromClass')->willReturn('field_config');
    $container->set('entity_type.repository', $entity_type_repository);
    $container->set('messenger', $this->createMock(MessengerInterface::class));
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);

    CanvasOverrideHooks::ensureCanvasField('department');
  }

}
