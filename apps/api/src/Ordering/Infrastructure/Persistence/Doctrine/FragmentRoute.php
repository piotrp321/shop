<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Persistence\Doctrine;

/**
 * Which GIN index gives the candidates of a fragment of the search of the order list and of the customer list.
 *
 * pg_trgm answers `%fragment%` with the trigrams of the words of the fragment (runs of letters and digits), each padded
 * with two spaces before it and one after it, except that the first word of the fragment, which follows the `%`, has no
 * padding before it and the last one, which precedes the `%`, none after it. A word gives a trigram when its characters
 * and its padding are three or more. A fragment none of whose words does (`#!#`, `---`, `a--`, `1..`) gives no trigram,
 * and the trigram index is then read whole, which is the whole table: the two-character substrings (bigrams) of such a
 * fragment are in few rows, so those come from the index of the bigrams. Any other fragment has a trigram, selective or
 * not (`a.b` has only the one of the padded end of `b`, `@wp.pl` ones that a fifth of the rows have), and stays on the
 * trigram index as before: its statement is the one that was there before the bigram index, so the planner has the
 * statistics of the exact condition and may walk the sort instead of reading the candidates.
 *
 * Both are candidates only: the exact condition is the `LIKE` on the lowered text, which is what the result is. The route
 * decides only the cost: the rows are the same on either, because a row that holds the fragment holds each of its
 * bigrams. The letters and digits are those of the database (letters, decimal digits and letter numbers: `Ⅷ` is one,
 * `²` is not); a wrong guess for an odd character costs a slower query, never another result.
 */
enum FragmentRoute
{
    case Trigrams;
    case Bigrams;

    public static function of(string $fragment): self
    {
        if (false === preg_match_all('/[\p{L}\p{Nd}\p{Nl}]+/u', $fragment, $words, \PREG_OFFSET_CAPTURE)) {
            // Not UTF-8: no text of the API, so keep the route that was there.
            return self::Trigrams;
        }
        $bytes = \strlen($fragment);
        foreach ($words[0] as [$word, $offset]) {
            $padding = ($offset > 0 ? 2 : 0) + ($offset + \strlen($word) < $bytes ? 1 : 0);
            if (mb_strlen($word) + $padding >= 3) {
                return self::Trigrams;
            }
        }

        return self::Bigrams;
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
