<?php

declare(strict_types=1);

namespace App\Invoicing\Domain;

/**
 * Why KSeF rejected a document: its code and description, stored as one text ("450 Błąd weryfikacji…").
 */
final readonly class KsefRejection
{
    private const int MAX_LENGTH = 500;

    private function __construct(public int $code, public string $description)
    {
    }

    /**
     * @throws \InvalidArgumentException a code that is not positive or an empty description
     */
    public static function of(int $code, string $description): self
    {
        if ($code < 1 || '' === trim($description)) {
            throw new \InvalidArgumentException('A rejection of KSeF has a code and a description.');
        }

        return new self($code, $description);
    }

    /**
     * A rejection as stored; a text that is not a code and a description keeps the whole text with the code 0.
     */
    public static function stored(string $value): self
    {
        return 1 === preg_match('#^([1-9][0-9]*) (.+)$#Ds', $value, $parts)
            ? new self((int) $parts[1], $parts[2])
            : new self(0, $value);
    }

    public function toString(): string
    {
        return mb_substr($this->code.' '.$this->description, 0, self::MAX_LENGTH);
    }
}
