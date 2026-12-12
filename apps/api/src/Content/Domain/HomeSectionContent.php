<?php

declare(strict_types=1);

namespace App\Content\Domain;

/**
 * The values of a section of the home page, checked: a section of the kind `category` names its category, the others
 * name none.
 */
final readonly class HomeSectionContent
{
    public const int TITLE_MAX = 80;

    private function __construct(
        public HomeSectionKind $kind,
        public string $title,
        public ?string $categoryId,
        public int $position,
        public bool $active,
    ) {
    }

    /**
     * @throws InvalidContent
     */
    public static function of(HomeSectionKind $kind, string $title, ?string $categoryId, int $position, bool $active): self
    {
        if (HomeSectionKind::Category === $kind && null === $categoryId) {
            throw new InvalidContent('categoryId', 'Wskaż kategorię sekcji.');
        }
        if (HomeSectionKind::Category !== $kind && null !== $categoryId) {
            throw new InvalidContent('categoryId', 'Kategorię podaje się tylko dla sekcji kategorii.');
        }

        return new self(
            $kind,
            ContentRules::required('title', 'Tytuł', $title, self::TITLE_MAX),
            null === $categoryId ? null : ContentRules::categoryId('categoryId', $categoryId),
            ContentRules::position($position),
            $active,
        );
    }

    /**
     * A section as stored, without the rules.
     */
    public static function stored(HomeSectionKind $kind, string $title, ?string $categoryId, int $position, bool $active): self
    {
        return new self($kind, $title, $categoryId, $position, $active);
    }
}
