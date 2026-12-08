<?php

declare(strict_types=1);

namespace App\Invoicing\Application\Query;

use App\Shared\Domain\Text;

/**
 * What the search of the invoice list finds (docs/features/invoicing/spec.md, F14): the exact number of a document
 * (`FV/1/12/2026`, `KOR/…`), the number of an order (`R-100001`) or a NIP (ten digits, spaces and dashes
 * between them allowed). Any letter case of the prefixes. Anything else is no term: the list does not search by a
 * fragment.
 */
final readonly class InvoiceSearchTerm
{
    public const string DOCUMENT = 'document';
    public const string ORDER = 'order';
    public const string NIP = 'nip';

    private const string DOCUMENT_PATTERN = '/^(FV|KOR)\/[1-9][0-9]{0,18}\/(0[1-9]|1[0-2])\/[0-9]{4}$/Di';
    private const string ORDER_PATTERN = '/^R-[1-9][0-9]{5,17}$/Di';
    private const string NIP_PATTERN = '/^[0-9]{10}$/D';
    /** Longer than any term this class accepts. */
    public const int MAX_LENGTH = 64;

    /**
     * @param self::DOCUMENT|self::ORDER|self::NIP $field
     */
    private function __construct(public string $field, public string $value)
    {
    }

    /**
     * The term of the text with its edges trimmed by the rule of texts (T2, so a NIP pasted between no-break spaces is
     * found); null for a text with a forbidden character (T1) or one that is none of the three.
     */
    public static function parse(string $text): ?self
    {
        if (Text::hasForbiddenCharacters($text)) {
            return null;
        }
        $term = Text::normalize($text);
        if (\strlen($term) > self::MAX_LENGTH) {
            return null;
        }
        if (1 === preg_match(self::DOCUMENT_PATTERN, $term)) {
            return new self(self::DOCUMENT, strtoupper($term));
        }
        if (1 === preg_match(self::ORDER_PATTERN, $term)) {
            return new self(self::ORDER, strtoupper($term));
        }
        $digits = str_replace([' ', '-'], '', $term);
        if (1 === preg_match(self::NIP_PATTERN, $digits)) {
            return new self(self::NIP, $digits);
        }

        return null;
    }
}
