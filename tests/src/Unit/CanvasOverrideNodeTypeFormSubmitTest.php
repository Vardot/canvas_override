<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_override\Unit;

use Drupal\canvas_override\Hook\CanvasOverrideHooks;
use Drupal\Core\Entity\EntityFormInterface;
use Drupal\Core\Form\FormState;
use Drupal\node\NodeTypeInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests what the content type form stores when Canvas Override is turned off.
 *
 * @coversDefaultClass \Drupal\canvas_override\Hook\CanvasOverrideHooks
 * @group canvas_override
 */
#[Group('canvas_override')]
class CanvasOverrideNodeTypeFormSubmitTest extends UnitTestCase {

  /**
   * Turning it off removes the setting instead of storing FALSE.
   *
   * A stored setting keeps the content type depending on the module.
   *
   * @covers ::nodeTypeFormSubmit
   */
  public function testTurningOffRemovesSetting(): void {
    $node_type = $this->createMock(NodeTypeInterface::class);
    $node_type->expects($this->never())->method('setThirdPartySetting');
    $node_type->expects($this->once())->method('unsetThirdPartySetting')->with('canvas_override', 'enabled');
    $node_type->expects($this->once())->method('save');

    $form_object = $this->createMock(EntityFormInterface::class);
    $form_object->method('getEntity')->willReturn($node_type);
    $form_state = (new FormState())->setFormObject($form_object)->setValues([
      'canvas_override_enabled' => 0,
      'canvas_override_was_enabled' => TRUE,
    ]);

    $form = [];
    CanvasOverrideHooks::nodeTypeFormSubmit($form, $form_state);
  }

}
