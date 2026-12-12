<?php

declare(strict_types=1);

namespace App\Content\Domain;

/**
 * The values of a banner as the staff member gives them, all checked: texts by the rule of texts with their limits, a
 * link of the store that has the label of its button (a label without a link is kept and not shown), and a window of display whose end is after its
 * start. The one place of these rules; the bodies of the requests apply the rules of the fields alone, so each field
 * gets its own violation.
 */
final readonly class BannerContent
{
    public const int EYEBROW_MAX = 60;
    public const int TITLE_MAX = 80;
    public const int TEXT_MAX = 200;
    public const int ALT_MAX = 200;
    public const int LINK_LABEL_MAX = 40;

    private function __construct(
        public int $position,
        public string $imageKey,
        public string $imageAlt,
        public ?string $eyebrow,
        public string $title,
        public ?string $text,
        public ?string $linkPath,
        public ?string $linkLabel,
        public bool $active,
        public ?\DateTimeImmutable $visibleFrom,
        public ?\DateTimeImmutable $visibleUntil,
    ) {
    }

    /**
     * @throws InvalidContent
     */
    public static function of(
        int $position,
        string $imageKey,
        string $imageAlt,
        ?string $eyebrow,
        string $title,
        ?string $text,
        ?string $linkPath,
        ?string $linkLabel,
        bool $active,
        ?\DateTimeImmutable $visibleFrom,
        ?\DateTimeImmutable $visibleUntil,
    ): self {
        $path = ContentRules::linkPath($linkPath);
        $label = ContentRules::optional('linkLabel', 'Etykieta przycisku', $linkLabel, self::LINK_LABEL_MAX);
        if (null !== $path && null === $label) {
            throw new InvalidContent('linkLabel', 'Podaj etykietę przycisku, gdy baner ma link.');
        }
        if (null !== $visibleFrom && null !== $visibleUntil && $visibleUntil <= $visibleFrom) {
            throw new InvalidContent('visibleUntil', 'Koniec wyświetlania musi być po jego początku.');
        }

        return new self(
            ContentRules::position($position),
            ContentRules::imageKey($imageKey),
            ContentRules::required('imageAlt', 'Tekst alternatywny zdjęcia', $imageAlt, self::ALT_MAX),
            ContentRules::optional('eyebrow', 'Etykieta', $eyebrow, self::EYEBROW_MAX),
            ContentRules::required('title', 'Tytuł', $title, self::TITLE_MAX),
            ContentRules::optional('text', 'Tekst', $text, self::TEXT_MAX),
            $path,
            $label,
            $active,
            $visibleFrom,
            $visibleUntil,
        );
    }

    /**
     * A banner as stored, without the rules: a banner stored before a stricter rule is still read; only a write goes
     * through of().
     */
    public static function stored(
        int $position,
        string $imageKey,
        string $imageAlt,
        ?string $eyebrow,
        string $title,
        ?string $text,
        ?string $linkPath,
        ?string $linkLabel,
        bool $active,
        ?\DateTimeImmutable $visibleFrom,
        ?\DateTimeImmutable $visibleUntil,
    ): self {
        return new self($position, $imageKey, $imageAlt, $eyebrow, $title, $text, $linkPath, $linkLabel, $active, $visibleFrom, $visibleUntil);
    }
}
