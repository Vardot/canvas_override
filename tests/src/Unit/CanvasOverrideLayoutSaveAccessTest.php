<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_override\Unit;

use Drupal\canvas\Plugin\Field\FieldType\ComponentTreeItem;
use Drupal\canvas\Plugin\Validation\Constraint\ValidComponentTreeItemConstraintValidator;
use Drupal\canvas_override\Hook\CanvasOverrideHooks;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;
use Drupal\node\NodeTypeInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Tests the view access given while a node's own layout is validated on save.
 *
 * @coversDefaultClass \Drupal\canvas_override\Hook\CanvasOverrideHooks
 * @group canvas_override
 */
#[Group('canvas_override')]
class CanvasOverrideLayoutSaveAccessTest extends UnitTestCase {

  /**
   * Only the component tree item's validator and save methods count.
   *
   * @covers ::isLayoutValidation
   */
  public function testIsLayoutPreSave(): void {
    $this->assertTrue(CanvasOverrideHooks::isLayoutValidation([
      ['class' => 'Drupal\node\Entity\Node', 'function' => 'access'],
      ['class' => ComponentTreeItem::class, 'function' => 'preSave'],
    ]));
    $this->assertTrue(CanvasOverrideHooks::isLayoutValidation([
      ['class' => ComponentTreeItem::class, 'function' => 'postSave'],
    ]));
    $this->assertTrue(CanvasOverrideHooks::isLayoutValidation([
      ['class' => ValidComponentTreeItemConstraintValidator::class, 'function' => 'validate'],
    ]));
    $this->assertFalse(CanvasOverrideHooks::isLayoutValidation([
      ['class' => ComponentTreeItem::class, 'function' => 'getValue'],
      ['class' => 'Drupal\Core\Field\FieldItemList', 'function' => 'preSave'],
      ['function' => 'preSave'],
    ]));
  }

  /**
   * Outside a node save, an unpublished node gets no extra access.
   *
   * @covers ::nodeAccess
   */
  public function testNodeAccessOutsideSave(): void {
    $hooks = $this->hooks(TRUE);

    $not_saving = $this->node(FALSE, FALSE);
    $this->assertTrue($hooks->nodeAccess($not_saving, 'view', $this->createMock(AccountInterface::class))->isNeutral());

    // Being saved, but this test's call stack is not a layout preSave().
    $saving = $this->node(FALSE, TRUE);
    $this->assertTrue($hooks->nodeAccess($saving, 'view', $this->createMock(AccountInterface::class))->isNeutral());
    $this->assertTrue($hooks->nodeAccess($saving, 'update', $this->createMock(AccountInterface::class))->isNeutral());
  }

  /**
   * Builds the hooks service with a node type that has the override or not.
   */
  private function hooks(bool $enabled): CanvasOverrideHooks {
    $node_type = $this->createMock(NodeTypeInterface::class);
    $node_type->method('getThirdPartySetting')->willReturn($enabled);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturn($node_type);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturn($storage);
    return new CanvasOverrideHooks(
      $entity_type_manager,
      $this->createMock(RouteMatchInterface::class),
      $this->createMock(MessengerInterface::class),
      NULL,
      $this->createMock(RequestStack::class),
      $this->createMock(CsrfTokenGenerator::class),
    );
  }

  /**
   * Builds an unpublished or published node, being saved or not.
   */
  private function node(bool $published, bool $saving): NodeInterface {
    $node = $this->createMock(NodeInterface::class);
    $node->method('isPublished')->willReturn($published);
    $node->method('bundle')->willReturn('news');
    $node->method('getOriginal')->willReturn($saving ? $this->createMock(NodeInterface::class) : NULL);
    return $node;
  }

}
