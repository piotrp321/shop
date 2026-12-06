<?php

declare(strict_types=1);

namespace App\Shared\UI\Http\Validation;

use App\Shared\Domain\Text;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

final class TextCharactersValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof TextCharacters) {
            throw new UnexpectedTypeException($constraint, TextCharacters::class);
        }
        if (\is_string($value) && mb_check_encoding($value, 'UTF-8') && Text::hasForbiddenCharacters($value, $constraint->allowed)) {
            $this->context->buildViolation($constraint->message)->addViolation();
        }
    }
}
