<?php

declare(strict_types=1);

namespace Drupal\Tests\canvas_override\Unit\Stub;

use Drupal\Core\Validation\Plugin\Validation\Constraint\NotNullConstraintValidator;
use Symfony\Component\Validator\Constraint;

/**
 * Validator of the swapped NotNull constraint; counts its calls.
 */
class SwappedNotNullConstraintValidator extends NotNullConstraintValidator {

  /**
   * How many times validate() ran.
   */
  public static int $calls = 0;

  /**
   * {@inheritdoc}
   */
  public function validate($value, Constraint $constraint): void {
    static::$calls++;
    parent::validate($value, $constraint);
  }

}
