<?php

declare(strict_types=1);

namespace Drupal\canvas_override\Plugin\Validation\Constraint;

use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\TypedData\TypedDataInterface;
use Drupal\Core\Validation\ConstraintManager;
use Drupal\Core\Validation\Plugin\Validation\Constraint\NotNullConstraint;
use Drupal\node\NodeInterface;
use Drupal\node\NodeTypeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Constraints\NotNull;

/**
 * NotNull validator that Canvas API requests may relax.
 *
 * Validates CanvasOverrideNotNullConstraint, which
 * hook_validation_constraint_alter() puts on the NotNull plugin definition.
 * Everywhere except Canvas API requests on a canvas_override-enabled node, it
 * hands the value to the validator of the constraint class it replaced: core's
 * NotNull, or the one another module swapped in (Auto Entity Label does). On
 * those requests it skips the check for fields Canvas does not expose, so
 * publishing a per-content layout is not blocked by required fields the editor
 * cannot edit there.
 *
 * Registering a service under the core validator's class name did not work
 * once another module swapped the constraint: core's validator was then never
 * asked, so the override was never reached.
 *
 * The relaxation MUST happen at validation time. Removing NotNull from bundle
 * field definitions in hook_entity_bundle_field_info_alter() during
 * canvas.api.* requests could never work: the NotNull constraint of a required
 * field is re-derived from TypedDataManager::getDefaultConstraints() on every
 * getConstraints() call, and bundle field definitions are cached persistently,
 * so a route-conditional alter is decided by whichever request builds the
 * cache.
 *
 * @see https://www.drupal.org/project/canvas_override/issues/3621474
 */
final class CanvasOverrideNotNullConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  /**
   * Fields whose NotNull check always applies (edited in Canvas itself).
   */
  private const PRESERVED_FIELDS = ['title', 'field_canvas_layout'];

  public function __construct(
    private readonly RouteMatchInterface $routeMatch,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConstraintManager $constraintManager,
    private readonly ClassResolverInterface $classResolver,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('current_route_match'),
      $container->get('entity_type.manager'),
      $container->get('validation.constraint'),
      $container->get('class_resolver'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function validate($value, Constraint $constraint): void {
    if ($this->isRelaxedContext()) {
      return;
    }

    $inner = $this->innerConstraint($constraint);
    $validator = $this->classResolver->getInstanceFromDefinition($inner->validatedBy());
    $validator->initialize($this->context);
    $validator->validate($value, $inner);
  }

  /**
   * Builds the NotNull constraint this one replaced, with the same message.
   */
  private function innerConstraint(Constraint $constraint): NotNull {
    $definition = $this->constraintManager->getDefinition('NotNull', FALSE);
    $class = \is_array($definition) ? ($definition[CanvasOverrideNotNullConstraint::INNER_CLASS_KEY] ?? NULL) : NULL;
    if (!\is_string($class)
      || !\is_a($class, NotNull::class, TRUE)
      || \is_a($class, CanvasOverrideNotNullConstraint::class, TRUE)) {
      $class = NotNullConstraint::class;
    }
    $message = $constraint instanceof NotNull ? $constraint->message : NULL;
    return new $class(message: $message);
  }

  /**
   * Whether the NotNull check should be skipped for this validation.
   */
  private function isRelaxedContext(): bool {
    if (!\str_starts_with((string) $this->routeMatch->getRouteName(), 'canvas.api.')) {
      return FALSE;
    }

    $root = $this->context->getRoot();
    $node = $root instanceof TypedDataInterface ? $root->getValue() : NULL;
    if (!$node instanceof NodeInterface) {
      return FALSE;
    }

    $field_name = \explode('.', $this->context->getPropertyPath(), 2)[0];
    if ($field_name === '' || \in_array($field_name, self::PRESERVED_FIELDS, TRUE)) {
      return FALSE;
    }

    // Only configurable fields: base fields (owner, status, ...) always carry
    // a value on a saved node and keep their check.
    $definition = $node->getFieldDefinition($field_name);
    if ($definition === NULL || $definition->getFieldStorageDefinition()->isBaseField()) {
      return FALSE;
    }

    $node_type = $this->entityTypeManager->getStorage('node_type')->load($node->bundle());
    return $node_type instanceof NodeTypeInterface
      && (bool) $node_type->getThirdPartySetting('canvas_override', 'enabled', FALSE);
  }

}
