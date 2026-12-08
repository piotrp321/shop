<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * The number KSeF gives an accepted document (docs/features/invoicing/spec.md, D9): 35 characters, the NIP of the
 * seller, the day of the acceptance, 12 hexadecimal characters and the CRC-8 (polynomial 0x07, initial value 0x00) of
 * everything before it, e.g. `5265877635-20250826-0100001AF629-AF`.
 */
final readonly class KsefNumber
{
    private const string FORMAT = '#^[0-9]{10}-[0-9]{8}-[0-9A-F]{12}-[0-9A-F]{2}$#D';
    private const string TIME_ZONE = 'Europe/Warsaw';

    private function __construct(private string $value)
    {
    }

    /**
     * @throws \InvalidArgumentException a NIP that is not 10 digits or a technical part that is not 12 hexadecimal
     *                                   characters
     */
    public static function of(string $nip, \DateTimeImmutable $acceptedAt, string $technicalPart): self
    {
        $body = \sprintf('%s-%s-%s', $nip, $acceptedAt->setTimezone(new \DateTimeZone(self::TIME_ZONE))->format('Ymd'), $technicalPart);

        return self::fromString($body.'-'.\sprintf('%02X', self::crc8($body)));
    }

    /**
     * @throws \InvalidArgumentException a value out of the format or with a wrong CRC-8
     */
    public static function fromString(string $value): self
    {
        if (!self::isValid($value)) {
            throw new \InvalidArgumentException('A KSeF number is a NIP, a day, 12 hexadecimal characters and their CRC-8.');
        }

        return new self($value);
    }

    /**
     * A number as stored, without the check of its format (apps/api/CLAUDE.md, "Architektura").
     */
    public static function stored(string $value): self
    {
        return new self($value);
    }

    public static function isValid(string $value): bool
    {
        return 1 === preg_match(self::FORMAT, $value)
            && \sprintf('%02X', self::crc8(substr($value, 0, 32))) === substr($value, 33);
    }

    public function toString(): string
    {
        return $this->value;
    }

    private static function crc8(string $data): int
    {
        $crc = 0;
        foreach (str_split($data) as $byte) {
            $crc ^= \ord($byte);
            for ($bit = 0; $bit < 8; ++$bit) {
                $crc = 0 !== ($crc & 0x80) ? (($crc << 1) ^ 0x07) & 0xFF : ($crc << 1) & 0xFF;
            }
        }

        return $crc;
    }
}
