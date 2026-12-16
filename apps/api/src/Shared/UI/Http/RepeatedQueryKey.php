<?php

declare(strict_types=1);

namespace App\Shared\UI\Http;

/**
 * The values of a key repeated in a raw query string (`?id=a&id=b`). PHP's own query parsing keeps only the last value
 * of a repeated key without `[]`, so the raw query string is read instead. Collecting stops one value past the limit, so
 * a long query string is neither decoded nor handed on in full; the caller reports "too many" when it gets more than
 * the limit.
 */
final readonly class RepeatedQueryKey
{
    /**
     * @param list<string> $values      the decoded values in the order sent, at most the limit + 1
     * @param bool         $bracketForm whether a key of the `<key>[]` (or `<key>[n]`) form was sent
     */
    private function __construct(public array $values, public bool $bracketForm)
    {
    }

    /**
     * Values that came another way than a query string (e.g. the lines of an export filter).
     *
     * @param list<string> $values
     */
    public static function of(array $values): self
    {
        return new self($values, false);
    }

    public static function read(string $queryString, string $key, int $limit): self
    {
        $values = [];
        $bracketForm = false;
        foreach (explode('&', $queryString) as $pair) {
            [$name, $value] = [...explode('=', $pair, 2), ''];
            $name = urldecode($name);
            if (str_starts_with($name, $key.'[')) {
                $bracketForm = true;
            } elseif ($key === $name && \count($values) <= $limit) {
                $values[] = urldecode($value);
            }
        }

        return new self($values, $bracketForm);
    }
}
