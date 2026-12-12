<?php

declare(strict_types=1);

namespace App\Content\UI\Http;

use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The shape rules of the bodies of the content writes: the types, each key with at most one Polish violation. The
 * rules of the values (lengths, characters, links, the window) are the domain's: the write applies them and its refusal
 * is shown at the field (ContentGateway).
 */
final class ContentBodyRules
{
    public const string TITLE = 'Tytuł jest wymagany.';
    public const string EYEBROW_TYPE = 'Etykieta musi być tekstem.';
    public const string TEXT_TYPE = 'Tekst musi być tekstem.';
    public const string LINK_PATH_TYPE = 'Adres odnośnika musi być tekstem.';
    public const string LINK_LABEL_TYPE = 'Etykieta przycisku musi być tekstem.';
    public const string IMAGE_KEY = 'Klucz zdjęcia jest wymagany.';
    public const string IMAGE_ALT = 'Tekst alternatywny zdjęcia jest wymagany.';
    public const string POSITION = 'Pozycja musi być liczbą całkowitą od 0 do 999.';
    public const string ACTIVE = 'Wskaż, czy element jest aktywny.';
    public const string VERSION = 'Wersja jest wymagana.';
    public const string VERSION_VALUE = 'Wersja musi być liczbą całkowitą od 0.';
    public const string KIND = 'Rodzaj sekcji jest wymagany.';
    public const string CATEGORY_TYPE = 'Kategoria musi być tekstem.';
    public const string CATEGORY_IDS = 'Podaj listę identyfikatorów kategorii.';
    public const string LEAD = 'Wstęp jest wymagany.';
    public const string HEADING_TYPE = 'Nagłówek musi być tekstem.';
    public const string BODY_TYPE = 'Treść musi być tekstem.';
    public const string SECTIONS = 'Podaj listę sekcji, każda z nagłówkiem i treścią.';

    public const array MOMENT_VALUE = [self::class, 'moment'];
    public const array VERSION_RANGE = [self::class, 'version'];
    public const array CATEGORY_LIST = [self::class, 'categoryIds'];
    public const array SECTION_LIST = [self::class, 'pageSections'];

    public static function moment(mixed $value, ExecutionContextInterface $context): void
    {
        if (null !== $value && null === Moment::parse($value)) {
            $context->buildViolation(Moment::MESSAGE)->addViolation();
        }
    }

    public static function version(mixed $value, ExecutionContextInterface $context): void
    {
        if (\is_int($value) && $value < 0) {
            $context->buildViolation(self::VERSION_VALUE)->addViolation();
        }
    }

    /**
     * Only the shape: a list of texts. The count, the format and the existence are the domain's (at `categoryIds[i]`).
     */
    public static function categoryIds(mixed $value, ExecutionContextInterface $context): void
    {
        if (!\is_array($value) || !array_is_list($value) || \count(array_filter($value, \is_string(...))) !== \count($value)) {
            $context->buildViolation(self::CATEGORY_IDS)->addViolation();
        }
    }

    /**
     * Only the shape: a list of mappings of the text keys `heading` and `body`, each wrong value at its own path.
     */
    public static function pageSections(mixed $value, ExecutionContextInterface $context): void
    {
        if (!\is_array($value) || !array_is_list($value)) {
            $context->buildViolation(self::SECTIONS)->addViolation();

            return;
        }
        foreach ($value as $index => $section) {
            if (!\is_array($section) || [] !== array_diff(array_keys($section), ['heading', 'body'])) {
                $context->buildViolation(self::SECTIONS)->atPath(\sprintf('[%d]', $index))->addViolation();

                continue;
            }
            foreach (['heading' => self::HEADING_TYPE, 'body' => self::BODY_TYPE] as $key => $message) {
                if (!isset($section[$key]) || !\is_string($section[$key])) {
                    $context->buildViolation($message)->atPath(\sprintf('[%d].%s', $index, $key))->addViolation();
                }
            }
        }
    }
}
