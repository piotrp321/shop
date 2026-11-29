<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

/**
 * Which GIN index gives the candidates of a fragment of the search of the order list and of the customer list.
 *
 * pg_trgm extracts a trigram from a `%fragment%` pattern out of its words (runs of letters and digits): a word of three
 * characters or more has trigrams of its own, so the trigram index returns the rows that have them. A fragment without
 * such a word (`#!#`, `---`, `a.b`, `ab-cd`) gives it no trigram, or only the padded edge of a short word that most rows
 * have, so the trigram index returns a large part of the table, or the whole of it. The two-character substrings
 * (bigrams) of such a fragment are in few rows, and those come from the index of the bigrams. Both are candidates only:
 * the exact condition is the `LIKE` on the lowered text, which is what the result is.
 *
 * The route decides only the cost: the rows are the same on either, because a row that holds the fragment holds each of
 * its bigrams. The rule is the one of pg_trgm as far as it matters (a word of letters and digits, the locale of the
 * database may count a few more or fewer characters as letters): a wrong guess for an odd character costs a slower
 * query, never another result.
 */
enum FragmentRoute
{
    case Trigrams;
    case Bigrams;

    public static function of(string $fragment): self
    {
        return 1 === preg_match('/[\p{L}\p{N}]{3}/u', $fragment) ? self::Trigrams : self::Bigrams;
    }

    /**
     * The condition that the lowered text, an SQL expression that is the one of the index, holds the fragment. The
     * bigram route puts the exact condition on `(text || '')`, which no trigram index matches, so the planner reads the
     * candidates from the bigram index, not from a trigram index that would return most of the table for this fragment.
     * The values go in as the parameters of parameters().
     */
    public function contains(string $lowered): string
    {
        if (self::Trigrams === $this) {
            return $lowered." LIKE '%' || lower(:fragment) || '%'";
        }

        return \sprintf(
            "(ordering_text_bigrams(%1\$s) @> ordering_text_bigrams(lower(CAST(:fragment_text AS text))) AND (%1\$s || '') LIKE '%%' || lower(:fragment) || '%%')",
            $lowered,
        );
    }

    /**
     * @return array<string, string> the values of the parameters of contains(): the pattern, in which the characters of
     *                               LIKE mean themselves (the escape character is the backslash), and for the bigrams the fragment as typed
     */
    public function parameters(string $fragment): array
    {
        $parameters = ['fragment' => strtr($fragment, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_'])];
        if (self::Bigrams === $this) {
            $parameters['fragment_text'] = $fragment;
        }

        return $parameters;
    }
}
