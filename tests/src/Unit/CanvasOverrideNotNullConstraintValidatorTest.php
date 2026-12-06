<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_override\Unit;

use Drupal\canvas_override\Plugin\Validation\Constraint\CanvasOverrideNotNullConstraintValidator;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\TypedData\ListInterface;
use Drupal\Core\TypedData\TypedDataInterface;
use Drupal\Core\Validation\Plugin\Validation\Constraint\NotNullConstraint;
use Drupal\node\NodeInterface;
use Drupal\node\NodeTypeInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Validator\Context\ExecutionContextInterface;
use Symfony\Component\Validator\Violation\ConstraintViolationBuilderInterface;

/**
 * Tests when a required field may stay empty on a Canvas publish.
 *
 * @coversDefaultClass \Drupal\canvas_override\Plugin\Validation\Constraint\CanvasOverrideNotNullConstraintValidator
 * @group canvas_override
 */
#[Group('canvas_override')]
class CanvasOverrideNotNullConstraintValidatorTest extends UnitTestCase {

  /**
   * Cases: route, field, base field, enabled, expected violations.
   */
  public static function providerValidate(): array {
    return [
      'Canvas publish, empty required field' => ['canvas.api.auto-save.publish', 'field_subtitle', FALSE, TRUE, 0],
      'Node edit form keeps the check' => ['entity.node.edit_form', 'field_subtitle', FALSE, TRUE, 1],
      'Title keeps the check' => ['canvas.api.auto-save.publish', 'title', TRUE, TRUE, 1],
      'Layout field keeps the check' => ['canvas.api.auto-save.publish', 'field_canvas_layout', FALSE, TRUE, 1],
      'Base field keeps the check' => ['canvas.api.auto-save.publish', 'uid', TRUE, TRUE, 1],
      'Bundle without Canvas Override' => ['canvas.api.auto-save.publish', 'field_subtitle', FALSE, FALSE, 1],
    ];
  }

  /**
   * @covers ::validate
   */
  #[DataProvider('providerValidate')]
  public function testValidate(string $route, string $field_name, bool $base_field, bool $enabled, int $violations): void {
    $route_match = $this->createMock(RouteMatchInterface::class);
    $route_match->method('getRouteName')->willReturn($route);

    $node_type = $this->createMock(NodeTypeInterface::class);
    $node_type->method('getThirdPartySetting')->willReturn($enabled);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturn($node_type);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->willReturn($storage);

    $field_storage = $this->createMock(FieldStorageDefinitionInterface::class);
    $field_storage->method('isBaseField')->willReturn($base_field);
    $definition = $this->createMock(FieldDefinitionInterface::class);
    $definition->method('getFieldStorageDefinition')->willReturn($field_storage);
    $node = $this->createMock(NodeInterface::class);
    $node->method('bundle')->willReturn('press_release');
    $node->method('getFieldDefinition')->willReturn($definition);
    $root = $this->createMock(TypedDataInterface::class);
    $root->method('getValue')->willReturn($node);

    $builder = $this->createMock(ConstraintViolationBuilderInterface::class);
    $builder->method('setParameter')->willReturnSelf();
    $builder->method('setCode')->willReturnSelf();
    $builder->expects($this->exactly($violations))->method('addViolation');
    $context = $this->createMock(ExecutionContextInterface::class);
    $empty_field = $this->createMock(ListInterface::class);
    $empty_field->method('isEmpty')->willReturn(TRUE);
    $context->method('getObject')->willReturn($empty_field);
    $context->method('getRoot')->willReturn($root);
    $context->method('getPropertyPath')->willReturn($field_name);
    $context->method('buildViolation')->willReturn($builder);

    $validator = new CanvasOverrideNotNullConstraintValidator($route_match, $entity_type_manager);
    $validator->initialize($context);
    $validator->validate(NULL, new NotNullConstraint());
  }

}
