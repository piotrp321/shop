<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * The number of a document (docs/features/invoicing/spec.md, D4): its series, the prefix of its kind and the year and
 * month of its issue in Warsaw (`FV/2026/11`, `KOR/2026/11`), and its place in the series, 1 to 999999, written with
 * six digits.
 */
final readonly class InvoiceNumber
{
    public const int MAX_SEQUENCE = 999_999;
    private const string TIME_ZONE = 'Europe/Warsaw';
    private const string SERIES = '#^(FV|KOR)/[0-9]{4}/(0[1-9]|1[0-2])$#D';

    private function __construct(private string $series, private int $sequence)
    {
    }

    public static function seriesOf(InvoiceKind $kind, \DateTimeImmutable $issuedAt): string
    {
        return $kind->prefix().'/'.$issuedAt->setTimezone(new \DateTimeZone(self::TIME_ZONE))->format('Y/m');
    }

    /**
     * @throws \InvalidArgumentException a series or a sequence out of its rule
     */
    public static function of(string $series, int $sequence): self
    {
        if (1 !== preg_match(self::SERIES, $series) || $sequence < 1 || $sequence > self::MAX_SEQUENCE) {
            throw new \InvalidArgumentException('A number is a series FV/YYYY/MM or KOR/YYYY/MM and a sequence of 1 to 999999.');
        }

        return new self($series, $sequence);
    }

    public function series(): string
    {
        return $this->series;
    }

    public function sequence(): int
    {
        return $this->sequence;
    }

    public function toString(): string
    {
        return \sprintf('%s/%06d', $this->series, $this->sequence);
    }
}
