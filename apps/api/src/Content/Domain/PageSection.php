<?php

declare(strict_types=1);

namespace App\Content\Domain;

/**
 * A headed part of an information page: a heading and a body of plain text whose paragraphs a blank line separates.
 */
final readonly class PageSection
{
    public const int HEADING_MAX = 120;
    public const int BODY_MAX = 4000;
    /** The body keeps its line breaks: they separate the paragraphs. */
    public const string BODY_ALLOWED = "\n";

    private function __construct(public string $heading, public string $body)
    {
    }

    /**
     * @throws InvalidContent the field is the one of the section, `sections[<index>].heading` or `.body`
     */
    public static function of(int $index, string $heading, string $body): self
    {
        return new self(
            ContentRules::required(\sprintf('sections[%d].heading', $index), 'Nagłówek', $heading, self::HEADING_MAX),
            ContentRules::required(\sprintf('sections[%d].body', $index), 'Treść', $body, self::BODY_MAX, self::BODY_ALLOWED),
        );
    }

    /**
     * A section as stored, without the rules.
     */
    public static function stored(string $heading, string $body): self
    {
        return new self($heading, $body);
    }
}
