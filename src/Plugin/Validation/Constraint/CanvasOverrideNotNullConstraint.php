<?php

declare(strict_types=1);

namespace Drupal\canvas_override\Plugin\Validation\Constraint;

use Drupal\Core\Validation\Plugin\Validation\Constraint\NotNullConstraint;

/**
 * NotNull constraint that Canvas API requests may relax.
 *
 * Not a plugin of its own: hook_validation_constraint_alter() puts this class
 * on the NotNull plugin definition, after every other module, and keeps the
 * class it replaced. Its validator delegates to that class's validator, so a
 * module that swaps the NotNull constraint (Auto Entity Label does) keeps its
 * behaviour, and the Canvas relaxation applies on top of whichever one runs.
 *
 * @see \Drupal\canvas_override\Hook\CanvasOverrideHooks::validationConstraintAlter()
 * @see \Drupal\canvas_override\Plugin\Validation\Constraint\CanvasOverrideNotNullConstraintValidator
 */
class CanvasOverrideNotNullConstraint extends NotNullConstraint {

  /**
   * The plugin definition key holding the replaced constraint class.
   */
  public const INNER_CLASS_KEY = 'canvas_override_inner_class';

  /**
   * {@inheritdoc}
   */
  public function validatedBy(): string {
    return CanvasOverrideNotNullConstraintValidator::class;
  }

}
