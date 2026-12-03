<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Application\Port\ListedCustomer;
use App\Ordering\Domain\ControlCharacters;
use App\Ordering\Domain\OrderOwner;
use App\Shared\Domain\CursorText;

/**
 * The position after a customer in a sort of the customer list of the panel: the value of the sorted column (the
 * moment of the last order, the name as the sort compares it, the number of orders or the paid value) and the customer
 * id. Handed out as opaque text (CursorText) of a JSON object `{"s": the key of the sort, "v": the value (a moment in
 * microseconds), "i": the customer id}`; a cursor of one sort is no cursor of another.
 */
final readonly class BackofficeCustomerCursor
{
    /** Longer than any lower(full_name) of a name of 100 characters. */
    private const int MAX_NAME_LENGTH = 400;

    /**
     * @param \DateTimeImmutable|int|string $value the moment of the last order, the number of orders, the paid value in
     *                                             grosze or the name in lower case
     */
    private function __construct(
        public BackofficeCustomerSort $sort,
        public \DateTimeImmutable|int|string $value,
        public string $customerId,
    ) {
    }

    public static function after(ListedCustomer $customer, BackofficeCustomerSort $sort): self
    {
        $value = match ($sort) {
            BackofficeCustomerSort::LastOrderDescending => $customer->lastOrderAt,
            BackofficeCustomerSort::Name => $customer->sortName,
            BackofficeCustomerSort::OrderCountDescending => $customer->orderCount,
            BackofficeCustomerSort::PaidGrossDescending => $customer->paidGross,
        };

        return new self($sort, $value, $customer->customerId);
    }

    /**
     * @throws InvalidBackofficeCustomerCursor also for a cursor of another sort
     */
    public static function decode(string $text, BackofficeCustomerSort $sort): self
    {
        $data = CursorText::decode($text, ['s', 'v', 'i']) ?? throw new InvalidBackofficeCustomerCursor();
        if ($sort->value !== $data['s'] || !self::isText($data['i'], OrderOwner::MAX_CUSTOMER_ID_LENGTH)) {
            throw new InvalidBackofficeCustomerCursor();
        }

        $value = match ($sort) {
            BackofficeCustomerSort::LastOrderDescending => CursorText::decodeMoment($data['v'], CursorText::MICROSECONDS) ?? throw new InvalidBackofficeCustomerCursor(),
            BackofficeCustomerSort::Name => self::isName($data['v']) ? $data['v'] : throw new InvalidBackofficeCustomerCursor(),
            BackofficeCustomerSort::OrderCountDescending, BackofficeCustomerSort::PaidGrossDescending => \is_int($data['v']) && $data['v'] >= 0 ? $data['v'] : throw new InvalidBackofficeCustomerCursor(),
        };

        return new self($sort, $value, $data['i']);
    }

    public function encode(): string
    {
        $data = [
            's' => $this->sort->value,
            'v' => $this->value instanceof \DateTimeImmutable ? CursorText::moment($this->value, CursorText::MICROSECONDS) : $this->value,
            'i' => $this->customerId,
        ];

        return CursorText::encode($data);
    }

    /**
     * The name of a cursor is the stored name of a customer in lower case, as the sort compares it: any text but one
     * with a NUL (PostgreSQL has none in a text), also a name stored before the rule of texts (spec
     * api-input-contract, E7), so the list pages over it.
     *
     * @phpstan-assert-if-true string $value
     */
    private static function isName(mixed $value): bool
    {
        return \is_string($value) && '' !== $value && mb_strlen($value) <= self::MAX_NAME_LENGTH && !str_contains($value, "\0");
    }

    /**
     * @phpstan-assert-if-true string $value
     */
    private static function isText(mixed $value, int $maxLength): bool
    {
        return \is_string($value) && '' !== $value && mb_strlen($value) <= $maxLength && !ControlCharacters::in($value);
    }
}
