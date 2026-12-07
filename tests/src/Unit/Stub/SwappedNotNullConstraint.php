<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_override\Unit\Stub;

use Drupal\Core\Validation\Plugin\Validation\Constraint\NotNullConstraint;

/**
 * Stands in for a NotNull constraint another module swaps in.
 *
 * Auto Entity Label replaces the NotNull plugin class the same way, with a
 * constraint whose validator is not core's.
 */
class SwappedNotNullConstraint extends NotNullConstraint {

  /**
   * {@inheritdoc}
   */
  public function validatedBy(): string {
    return SwappedNotNullConstraintValidator::class;
  }

}
