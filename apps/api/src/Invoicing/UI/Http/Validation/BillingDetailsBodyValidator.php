<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http\Validation;

use App\Invoicing\Application\Port\BillingRules;
use App\Invoicing\Domain\InvalidBillingProfile;
use App\Invoicing\UI\Http\BillingDetailsRequest;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

/**
 * The body by the rules of the checkout (BillingRules, Ordering's): the first field that breaks its rule is one
 * violation at its key. A missing key or `null` is a missing value (for `nip`: no NIP), a value of another type than
 * a string a missing value, except the postal code and the NIP, whose wrong type is a wrong format.
 */
final class BillingDetailsBodyValidator extends ConstraintValidator
{
    public function __construct(private readonly BillingRules $rules)
    {
    }

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof BillingDetailsBody) {
            throw new UnexpectedTypeException($constraint, BillingDetailsBody::class);
        }
        if (!$value instanceof BillingDetailsRequest) {
            throw new UnexpectedValueException($value, BillingDetailsRequest::class);
        }

        try {
            $this->rules->profileOf(
                self::text($value->type, ''),
                self::text($value->name, ''),
                null === $value->nip ? null : self::text($value->nip, '?'),
                self::text($value->street, ''),
                self::text($value->postalCode, '?'),
                self::text($value->city, ''),
            );
        } catch (InvalidBillingProfile $refused) {
            $this->context->buildViolation($refused->getMessage())->atPath($refused->field)->addViolation();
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
}
