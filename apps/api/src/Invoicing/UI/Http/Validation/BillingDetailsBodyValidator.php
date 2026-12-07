<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http\Validation;

use App\Invoicing\Domain\BillingProfile;
use App\Invoicing\Domain\InvalidBillingProfile;
use App\Invoicing\UI\Http\BillingDetailsRequest;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * A missing key or `null` gets the message of a missing value (for `nip`: no NIP), a value of another type than a
 * string the message of a missing value, except the postal code and the NIP, whose wrong type is a wrong format, as
 * in the billing details of an order. The type is checked first; the NIP only once the type is known.
 */
final class BillingDetailsBodyValidator extends ConstraintValidator
{
    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof BillingDetailsBody) {
            throw new UnexpectedTypeException($constraint, BillingDetailsBody::class);
        }
        if (!$value instanceof BillingDetailsRequest) {
            throw new UnexpectedValueException($value, BillingDetailsRequest::class);
        }

        $type = $value->type;
        $knownType = $this->check('type', static fn (): string => BillingProfile::typeOf(\is_string($type) ? $type : ''));
        $this->check('name', static fn (): string => BillingProfile::nameOf(self::text($value->name, '')));
        $this->check('street', static fn (): string => BillingProfile::streetOf(self::text($value->street, '')));
        $this->check('postalCode', static fn (): string => BillingProfile::postalCodeOf(self::text($value->postalCode, '?')));
        $this->check('city', static fn (): string => BillingProfile::cityOf(self::text($value->city, '')));
        $nip = $value->nip;
        if ($knownType && \is_string($type)) {
            $this->check('nip', static fn (): ?string => null === $nip || \is_string($nip) ? BillingProfile::nipOf($type, $nip) : throw InvalidBillingProfile::nipFormat());
        }
    }

    /**
     * @param string $wrongType what a value of another type than a string is checked as
     */
    private static function text(mixed $value, string $wrongType): string
    {
        return match (true) {
            \is_string($value) => $value,
            null === $value => '',
            default => $wrongType,
        };
    }

    /**
     * @param \Closure(): mixed $rule
     */
    private function check(string $field, \Closure $rule): bool
    {
        try {
            $rule();

            return true;
        } catch (InvalidBillingProfile $refused) {
            $this->context->buildViolation($refused->getMessage())->atPath($field)->addViolation();

            return false;
        }
    }
}
