<?php

declare(strict_types=1);

namespace App\Content\Domain;

use App\Shared\Domain\Text;

/**
 * The rules of the values of the editable content, each refused with a Polish message at its field: texts by the rule
 * of texts (Text), a position, an internal link of the store and the key of an image. A text is stored as normalized.
 */
final class ContentRules
{
    public const int MAX_POSITION = 999;
    public const int LINK_MAX_LENGTH = 200;

    /** The key of an original of the catalog images, `originals/<sha256>.<extension>` (the rule of Catalog's ImageKey). */
    private const string IMAGE_KEY = '#^originals/[a-f0-9]{64}\.(jpg|png|webp|avif|heic)$#D';
    private const string LINK_PATH = '#^/(?!/)[^\s\\\\]*$#Du';

    /**
     * A text that must have a visible character.
     *
     * @param string $allowed the control characters of T1 the field allows ("\n" in a text of paragraphs)
     *
     * @throws InvalidContent
     */
    public static function required(string $field, string $label, string $value, int $max, string $allowed = ''): string
    {
        $text = self::checked($field, $label, $value, $max, $allowed);
        if ('' === $text) {
            throw new InvalidContent($field, \sprintf('Pole „%s” jest wymagane.', $label));
        }

        return $text;
    }

    /**
     * A text that may be left out: null and a text without a visible character are no text.
     *
     * @throws InvalidContent
     */
    public static function optional(string $field, string $label, ?string $value, int $max, string $allowed = ''): ?string
    {
        if (null === $value) {
            return null;
        }
        $text = self::checked($field, $label, $value, $max, $allowed);

        return '' === $text ? null : $text;
    }

    /**
     * @throws InvalidContent
     */
    /**
     * The id of a category, the one rule of the featured categories and of the sections: a UUID in either case, kept in
     * lower case (the form of the ids of the catalog), so the same category is the same text everywhere.
     *
     * @throws InvalidContent
     */
    public static function categoryId(string $field, string $value): string
    {
        if (1 !== preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/D', $value)) {
            throw new InvalidContent($field, 'Identyfikator kategorii jest nieprawidłowy.');
        }

        return strtolower($value);
    }

    public static function position(int $value): int
    {
        if ($value < 0 || $value > self::MAX_POSITION) {
            throw new InvalidContent('position', \sprintf('Kolejność musi być liczbą całkowitą od 0 do %d.', self::MAX_POSITION));
        }

        return $value;
    }

    /**
     * A path inside the store: starts with one `/`, so neither `//host` nor a scheme, without white space, control
     * characters or backslashes.
     *
     * @throws InvalidContent
     */
    public static function linkPath(?string $value): ?string
    {
        $path = self::optional('linkPath', 'Link', $value, self::LINK_MAX_LENGTH);
        if (null !== $path && (1 !== preg_match(self::LINK_PATH, $path) || Text::hasForbiddenCharacters($path))) {
            throw new InvalidContent('linkPath', 'Link musi być ścieżką sklepu zaczynającą się od jednego „/”, bez spacji, np. /turystyka.');
        }

        return $path;
    }

    /**
     * @throws InvalidContent
     */
    public static function imageKey(string $value): string
    {
        if (1 !== preg_match(self::IMAGE_KEY, $value)) {
            throw new InvalidContent('imageKey', 'Klucz zdjęcia jest nieprawidłowy. Wgraj zdjęcie ponownie.');
        }

        return $value;
    }

    /**
     * @throws InvalidContent
     */
    private static function checked(string $field, string $label, string $value, int $max, string $allowed): string
    {
        if (Text::hasForbiddenCharacters($value, $allowed)) {
            throw new InvalidContent($field, \sprintf('Pole „%s” zawiera niedozwolone znaki.', $label));
        }
        $text = Text::normalize($value);
        if (mb_strlen($text, 'UTF-8') > $max) {
            throw new InvalidContent($field, \sprintf('Pole „%s” może mieć najwyżej %d znaków.', $label, $max));
        }

        return $text;
    }
}
