<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_override\Unit;

use Drupal\canvas\AutoSave\AutoSaveManager;
use Drupal\canvas_override\Controller\CanvasResetController;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Routing\UrlGeneratorInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\node\NodeInterface;
use Drupal\node\NodeTypeInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that resetting a node without a per-content layout saves nothing.
 *
 * @coversDefaultClass \Drupal\canvas_override\Controller\CanvasResetController
 * @group canvas_override
 */
#[Group('canvas_override')]
class CanvasResetEmptyLayoutTest extends UnitTestCase {

  /**
   * A reset saves a revision only when a layout is stored.
   *
   * @covers ::reset
   */
  public function testResetSavesOnlyAStoredLayout(): void {
    require_once dirname(__DIR__, 3) . '/canvas_override.module';

    foreach ([TRUE => 0, FALSE => 1] as $empty => $saves) {
      $node_type = $this->createMock(NodeTypeInterface::class);
      $node_type->method('getThirdPartySetting')->willReturn(TRUE);
      $node_type_storage = $this->createMock(EntityStorageInterface::class);
      $node_type_storage->method('load')->willReturn($node_type);
      $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
      $entity_type_manager->method('getStorage')->willReturn($node_type_storage);

      $auto_save = $this->createMock(AutoSaveManager::class);
      $auto_save->expects($this->once())->method('delete');

      $url_generator = $this->createMock(UrlGeneratorInterface::class);
      $url_generator->method('generateFromRoute')->willReturn('/node/5');

      $container = new ContainerBuilder();
      $container->set('entity_type.manager', $entity_type_manager);
      $container->set(AutoSaveManager::class, $auto_save);
      $container->set('url_generator', $url_generator);
      $container->set('current_user', $this->createMock(AccountProxyInterface::class));
      $container->set('messenger', $this->createMock(MessengerInterface::class));
      $container->set('datetime.time', $this->createMock(TimeInterface::class));
      $container->set('string_translation', $this->getStringTranslationStub());
      \Drupal::setContainer($container);

      $field = $this->createMock(FieldItemListInterface::class);
      $field->method('isEmpty')->willReturn((bool) $empty);
      $node = $this->createMock(NodeInterface::class);
      $node->method('bundle')->willReturn('article');
      $node->method('id')->willReturn(5);
      $node->method('hasField')->willReturn(TRUE);
      $node->method('get')->willReturn($field);
      $node->expects($this->exactly($saves))->method('save');
      $node->expects($this->exactly($saves))->method('setNewRevision');

      $response = (new CanvasResetController())->reset($node);
      $this->assertSame('/node/5', $response->headers->get('HX-Redirect'));
    }
  }

}
