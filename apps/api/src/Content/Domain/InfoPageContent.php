<?php

declare(strict_types=1);

namespace App\Content\Domain;

/**
 * The values of an information page, checked: a title, a lead of plain text and up to MAX_SECTIONS headed sections.
 */
final readonly class InfoPageContent
{
    public const int TITLE_MAX = 120;
    public const int LEAD_MAX = 400;
    public const int MAX_SECTIONS = 20;

    /**
     * @param list<PageSection> $sections
     */
    private function __construct(public string $title, public string $lead, public array $sections)
    {
    }

    /**
     * @param list<array{heading: string, body: string}> $sections
     *
     * @throws InvalidContent
     */
    public static function of(string $title, string $lead, array $sections): self
    {
        $title = ContentRules::required('title', 'Tytuł', $title, self::TITLE_MAX);
        $lead = ContentRules::optional('lead', 'Zapowiedź', $lead, self::LEAD_MAX, PageSection::BODY_ALLOWED) ?? '';
        if (\count($sections) > self::MAX_SECTIONS) {
            throw new InvalidContent('sections', \sprintf('Stron może mieć najwyżej %d sekcji.', self::MAX_SECTIONS));
        }

        $checked = [];
        foreach ($sections as $index => $section) {
            $checked[] = PageSection::of($index, $section['heading'], $section['body']);
        }

        return new self($title, $lead, $checked);
    }

    /**
     * @param list<PageSection> $sections
     */
    public static function stored(string $title, string $lead, array $sections): self
    {
        return new self($title, $lead, $sections);
    }
}
