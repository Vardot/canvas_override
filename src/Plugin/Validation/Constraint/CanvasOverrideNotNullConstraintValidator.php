<?php

declare(strict_types=1);

namespace Drupal\canvas_override\Plugin\Validation\Constraint;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\TypedData\TypedDataInterface;
use Drupal\Core\Validation\Plugin\Validation\Constraint\NotNullConstraintValidator;
use Drupal\node\NodeInterface;
use Drupal\node\NodeTypeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;

/**
 * NotNull validator that Canvas API requests may relax.
 *
 * Replaces the core NotNull constraint validator (registered in
 * canvas_override.services.yml under the core validator's class name, the
 * same ClassResolver override pattern used for
 * ComponentTreeMeetsRequirementsConstraintValidator). Behaves exactly like
 * core everywhere, except during canvas.api.* requests validating a node of
 * a canvas_override-enabled bundle, where the NotNull check is skipped for
 * fields Canvas does not expose — so publishing a per-content layout is not
 * blocked by required fields the editor cannot edit there.
 *
 * The relaxation MUST happen here, at validation time. The previous approach
 * — removing NotNull from bundle field definitions in
 * hook_entity_bundle_field_info_alter() during canvas.api.* requests — could
 * never work: the NotNull constraint of a required field is re-derived from
 * TypedDataManager::getDefaultConstraints() on every getConstraints() call,
 * and bundle field definitions are cached persistently, so a
 * route-conditional alter is decided by whichever request builds the cache.
 *
 * @see https://www.drupal.org/project/canvas_override/issues/3621474
 */
final class CanvasOverrideNotNullConstraintValidator extends NotNullConstraintValidator implements ContainerInjectionInterface {

  /**
   * Fields whose NotNull check always applies (edited in Canvas itself).
   */
  private const PRESERVED_FIELDS = ['title', 'field_canvas_layout'];

  public function __construct(
    private readonly RouteMatchInterface $routeMatch,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('current_route_match'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function validate($value, Constraint $constraint): void {
    if ($this->isRelaxedContext()) {
      return;
    }
    parent::validate($value, $constraint);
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
