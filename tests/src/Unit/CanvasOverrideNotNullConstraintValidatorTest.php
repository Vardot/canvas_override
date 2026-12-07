<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_override\Unit;

use Drupal\canvas_override\Hook\CanvasOverrideHooks;
use Drupal\canvas_override\Plugin\Validation\Constraint\CanvasOverrideNotNullConstraint;
use Drupal\canvas_override\Plugin\Validation\Constraint\CanvasOverrideNotNullConstraintValidator;
use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\TypedData\ListInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\TypedData\TypedDataInterface;
use Drupal\Core\Validation\ConstraintManager;
use Drupal\Core\Validation\Plugin\Validation\Constraint\NotNullConstraint;
use Drupal\node\NodeInterface;
use Drupal\node\NodeTypeInterface;
use Drupal\Tests\canvas_override\Unit\Stub\SwappedNotNullConstraint;
use Drupal\Tests\canvas_override\Unit\Stub\SwappedNotNullConstraintValidator;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\RequestStack;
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
    $validator = $this->buildValidator($route, $field_name, $base_field, $enabled, $violations, NotNullConstraint::class);
    $validator->validate(NULL, new CanvasOverrideNotNullConstraint());
  }

  /**
   * A NotNull constraint swapped in by another module is still relaxed.
   *
   * Auto Entity Label replaces the NotNull plugin class. Outside a Canvas
   * publish its validator runs; on one, the empty required field is allowed.
   *
   * @covers ::validate
   */
  public function testSwappedConstraintIsRelaxedAndDelegatedTo(): void {
    SwappedNotNullConstraintValidator::$calls = 0;
    $validator = $this->buildValidator('canvas.api.auto-save.publish', 'field_salary_range', FALSE, TRUE, 0, SwappedNotNullConstraint::class);
    $validator->validate(NULL, new CanvasOverrideNotNullConstraint());
    $this->assertSame(0, SwappedNotNullConstraintValidator::$calls);

    $validator = $this->buildValidator('entity.node.edit_form', 'field_salary_range', FALSE, TRUE, 1, SwappedNotNullConstraint::class);
    $validator->validate(NULL, new CanvasOverrideNotNullConstraint());
    $this->assertSame(1, SwappedNotNullConstraintValidator::$calls);
  }

  /**
   * The alter wraps whichever NotNull class is set, once.
   *
   * @covers \Drupal\canvas_override\Hook\CanvasOverrideHooks::validationConstraintAlter
   */
  public function testValidationConstraintAlterWrapsTheCurrentClass(): void {
    $hooks = new CanvasOverrideHooks(
      $this->createMock(EntityTypeManagerInterface::class),
      $this->createMock(RouteMatchInterface::class),
      $this->createMock(MessengerInterface::class),
      NULL,
      $this->createMock(RequestStack::class),
      $this->createMock(CsrfTokenGenerator::class),
    );
    $definitions = ['NotNull' => ['id' => 'NotNull', 'class' => SwappedNotNullConstraint::class]];

    $hooks->validationConstraintAlter($definitions);
    $hooks->validationConstraintAlter($definitions);

    $this->assertSame(CanvasOverrideNotNullConstraint::class, $definitions['NotNull']['class']);
    $this->assertSame(SwappedNotNullConstraint::class, $definitions['NotNull'][CanvasOverrideNotNullConstraint::INNER_CLASS_KEY]);
  }

  /**
   * Builds the validator for one field on one route.
   */
  private function buildValidator(string $route, string $field_name, bool $base_field, bool $enabled, int $violations, string $inner_class): CanvasOverrideNotNullConstraintValidator {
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

    $constraint_manager = $this->createMock(ConstraintManager::class);
    $constraint_manager->method('getDefinition')->willReturn([
      'class' => CanvasOverrideNotNullConstraint::class,
      CanvasOverrideNotNullConstraint::INNER_CLASS_KEY => $inner_class,
    ]);
    $class_resolver = $this->createMock(ClassResolverInterface::class);
    $class_resolver->method('getInstanceFromDefinition')->willReturnCallback(
      fn (string $class) => new $class(),
    );

    $validator = new CanvasOverrideNotNullConstraintValidator($route_match, $entity_type_manager, $constraint_manager, $class_resolver);
    $validator->initialize($context);
    return $validator;
  }

}
