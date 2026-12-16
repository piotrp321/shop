<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Shared\Domain\Text;

/**
 * What the search term of the request list asks for, once trimmed by the rule of texts (Text): the requests of an
 * order by its number (`R-` and digits, any letter case) or one request by its number (the number of the order, `/`
 * and the number of the request). Anything else is refused: a search by name or email would need an index of its own.
 */
final readonly class ReturnRequestSearch
{
    public const int MAX_LENGTH = 30;
    private const string NUMBER = '/^[Rr]-([1-9][0-9]{5,17})(?:\/([1-9][0-9]{0,3}))?$/D';

    private function __construct(
        /** `R-` and digits, as stored. */
        public string $orderNumber,
        /** The number of the request within the order, null for all the requests of the order. */
        public ?int $sequence,
    ) {
    }

    /**
     * @throws \InvalidArgumentException the term is no number of an order or a request
     */
    public static function parse(string $q): self
    {
        if (Text::hasForbiddenCharacters($q) || mb_strlen($q) > self::MAX_LENGTH
            || 1 !== preg_match(self::NUMBER, Text::normalize($q), $matches)) {
            throw new \InvalidArgumentException('The term is no number of an order or a request.');
        }

        return new self('R-'.$matches[1], isset($matches[2]) ? (int) $matches[2] : null);
    }
}
