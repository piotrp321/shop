<?php

declare(strict_types=1);

namespace App\Inventory\Domain\Stock;

/**
 * The idempotency key of a receipt, chosen by its sender (the `Idempotency-Key` of the panel, `seed:<variantId>` of
 * the demo data, `opening:<variantId>[:<code>]` of the demo data generator, `return:<returnId>:<variantId>` of the restock of a return of an order). A key belongs to one receipt
 * forever, whatever the variant, so the prefixes of the keys the server makes are refused from a client: a client
 * key taken first would block the receipt of the server for good.
 */
final readonly class ReceiptKey
{
    public const int MAX_LENGTH = 100;
    private const string PATTERN = '/^[A-Za-z0-9._:-]{1,100}$/D';
    /** The prefixes of the keys the server makes; keys differing in letter case are different keys. */
    private const array SERVER_PREFIXES = ['seed:', 'opening:', 'return:'];

    private function __construct(private string $value)
    {
    }

    /**
     * @throws InvalidReceiptKey
     */
    public static function fromString(string $value): self
    {
        if (1 !== preg_match(self::PATTERN, $value)) {
            throw new InvalidReceiptKey();
        }

        return new self($value);
    }

    /**
     * A key sent by a client: also refused with a prefix of the keys the server makes.
     *
     * @throws InvalidReceiptKey
     */
    public static function fromClient(string $value): self
    {
        $key = self::fromString($value);
        foreach (self::SERVER_PREFIXES as $prefix) {
            if (str_starts_with($value, $prefix)) {
                throw new InvalidReceiptKey();
            }
        }

        return $key;
    }

    public function toString(): string
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
