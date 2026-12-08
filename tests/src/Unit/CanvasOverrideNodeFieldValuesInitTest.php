<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_override\Unit;

use Drupal\canvas_override\Hook\CanvasOverrideHooks;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Entity\ContentEntityStorageInterface;
use Drupal\Core\Entity\ContentEntityTypeInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\Language;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\node\NodeInterface;
use Drupal\node\NodeTypeInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests that restoring field values never re-enters itself.
 *
 * @coversDefaultClass \Drupal\canvas_override\Hook\CanvasOverrideHooks
 * @group canvas_override
 */
#[Group('canvas_override')]
class CanvasOverrideNodeFieldValuesInitTest extends UnitTestCase {

  /**
   * A load that initializes the node again loads the original only once.
   *
   * @covers ::nodeFieldValuesInit
   */
  public function testReentrantLoadIsGuarded(): void {
    require_once dirname(__DIR__, 3) . '/canvas_override.module';

    $route_match = $this->createMock(RouteMatchInterface::class);
    $route_match->method('getRouteName')->willReturn('canvas.api.layout.get');

    $node_type = $this->createMock(NodeTypeInterface::class);
    $node_type->method('getThirdPartySetting')->willReturn(TRUE);
    $node_type_storage = $this->createMock(EntityStorageInterface::class);
    $node_type_storage->method('load')->willReturn($node_type);

    $entity_type = $this->createMock(ContentEntityTypeInterface::class);
    $entity_type->method('getKeys')->willReturn([]);
    $entity_type->method('getRevisionMetadataKeys')->willReturn([]);
    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn(42);
    $node->method('bundle')->willReturn('event_recap');
    $node->method('getEntityType')->willReturn($entity_type);
    $node->method('getFieldDefinitions')->willReturn([]);
    $node->method('language')->willReturn(new Language(['id' => 'en']));

    $node_storage = $this->createMock(ContentEntityStorageInterface::class);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturnMap([
      ['node_type', $node_type_storage],
      ['node', $node_storage],
    ]);

    $hooks = new CanvasOverrideHooks(
      $entity_type_manager,
      $route_match,
      $this->createMock(MessengerInterface::class),
      NULL,
      new RequestStack(),
      $this->createMock(CsrfTokenGenerator::class),
    );

    // Simulate a module that initializes the node again while it loads (for
    // example, by rebuilding it from a Canvas auto-save). Stop at three levels
    // so an unguarded hook fails the assertion instead of exhausting memory.
    $loads = 0;
    $node_storage->method('loadUnchanged')->willReturnCallback(
      function () use (&$loads, $hooks, $node) {
        if (++$loads < 3) {
          $hooks->nodeFieldValuesInit($node);
        }
        return $node;
      }
    );

    $hooks->nodeFieldValuesInit($node);
    $this->assertSame(1, $loads);
  }

}
