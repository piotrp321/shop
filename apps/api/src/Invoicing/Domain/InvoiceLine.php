<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * A line of a document (docs/features/invoicing/spec.md, D6): the name, the quantity, the unit gross after the
 * promotion, the VAT rate in basis points, the discount of the code on the line and the gross of the line after it
 * (unit gross × quantity − discount). The delivery is a line per share of a rate, one unit of its gross.
 */
final readonly class InvoiceLine
{
    private const string DELIVERY = 'Dostawa: %s';

    private function __construct(
        public string $name,
        public int $quantity,
        public int $unitGross,
        public int $rateBp,
        public int $discount,
        public int $gross,
    ) {
    }

    /**
     * @throws InvalidInvoice a gross that is not the units less the discount, or a value out of range
     */
    public static function of(string $name, int $quantity, int $unitGross, int $rateBp, int $discount, int $gross): self
    {
        if ($quantity < 1 || $unitGross < 0 || $discount < 0 || $gross < 0 || $rateBp < 0 || $rateBp > 10_000) {
            throw new InvalidInvoice('A line has at least one unit, a rate of 0 to 10000 basis points and no negative amount.');
        }
        if ($unitGross * $quantity - $discount !== $gross) {
            throw new InvalidInvoice('The gross of a line is its units less its discount.');
        }

        return new self($name, $quantity, $unitGross, $rateBp, $discount, $gross);
    }

    /**
     * The share of the delivery at one rate.
     *
     * @throws InvalidInvoice
     */
    public static function delivery(string $methodName, int $rateBp, int $gross): self
    {
        return self::of(\sprintf(self::DELIVERY, $methodName), 1, $gross, $rateBp, 0, $gross);
    }

    /**
     * A line as stored.
     */
    public static function stored(string $name, int $quantity, int $unitGross, int $rateBp, int $discount, int $gross): self
    {
        return new self($name, $quantity, $unitGross, $rateBp, $discount, $gross);
    }

    /**
     * The line with the opposite sign, for a correction: negative quantity, discount and gross at the same unit gross.
     */
    public function negated(): self
    {
        return new self($this->name, -$this->quantity, $this->unitGross, $this->rateBp, -$this->discount, -$this->gross);
    }

    /**
     * The gross of the lines by rate, in the order the rates first appear.
     *
     * @param list<self> $lines
     *
     * @return array<int, int>
     */
    public static function grossByRate(array $lines): array
    {
        $sums = [];
        foreach ($lines as $line) {
            $sums[$line->rateBp] = ($sums[$line->rateBp] ?? 0) + $line->gross;
        }

        return $sums;
    }
}
