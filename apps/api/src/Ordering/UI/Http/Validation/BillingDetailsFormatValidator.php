<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http\Validation;

use App\Ordering\Domain\BillingDetails;
use App\Ordering\Domain\InvalidBillingDetails;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Checks the object BillingDetailsFormat describes. A missing key or `null` gets the message of a missing value
 * (for `nip`: no NIP), a value of another type the message of a missing value of a text and the message of a wrong
 * format of the postal code and the NIP. The type is checked
 * first; the NIP only once the type is known.
 */
final class BillingDetailsFormatValidator extends ConstraintValidator
{
    /** The rules of the text fields, by field. */
    private const array TEXT_RULES = [
        'name' => [BillingDetails::class, 'nameOf'],
        'street' => [BillingDetails::class, 'streetOf'],
        'postalCode' => [BillingDetails::class, 'postalCodeOf'],
        'city' => [BillingDetails::class, 'cityOf'],
    ];

    /**
     * What a field of another type than a string is checked as: no value, except the postal code, whose wrong type is
     * a wrong format, as the postal code of the address of the order.
     */
    private const array WRONG_TYPE = ['postalCode' => '?'];

    public function validate(mixed $value, Constraint $constraint): void
    {
        if (!$constraint instanceof BillingDetailsFormat) {
            throw new UnexpectedTypeException($constraint, BillingDetailsFormat::class);
        }
        if (null === $value) {
            return;
        }
        if (!\is_array($value) || ([] !== $value && array_is_list($value))) {
            $this->context->buildViolation($constraint->message)->addViolation();

            return;
        }

        $type = $value['type'] ?? null;
        $knownType = $this->check('type', static fn (): string => BillingDetails::typeOf(\is_string($type) ? $type : ''));
        foreach (self::TEXT_RULES as $field => $rule) {
            $text = $value[$field] ?? null;
            $checked = match (true) {
                \is_string($text) => $text,
                null === $text => '',
                default => self::WRONG_TYPE[$field] ?? '',
            };
            $this->check($field, static fn (): string => $rule($checked));
        }
        $nip = $value['nip'] ?? null;
        if ($knownType && \is_string($type)) {
            $this->check('nip', static fn (): ?string => null === $nip || \is_string($nip) ? BillingDetails::nipOf($type, $nip) : throw InvalidBillingDetails::nipFormat());
        }
    }

    /**
     * @param \Closure(): mixed $rule
     */
    private function check(string $field, \Closure $rule): bool
    {
        try {
            $rule();

            return true;
        } catch (InvalidBillingDetails $refused) {
            $this->context->buildViolation($refused->getMessage())->atPath($field)->addViolation();

            return false;
        }
    }
}
