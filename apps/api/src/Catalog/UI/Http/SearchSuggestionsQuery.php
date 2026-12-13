<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Query string of GET /api/v1/search-suggestions: the phrase by the rules of the phrase of the list.
 */
final class SearchSuggestionsQuery
{
    public function __construct(
        #[Assert\NotNull(message: 'Podaj szukaną frazę.')]
        #[Assert\Sequentially([
            new TextCharacters(message: ListProductsQuery::BAD_PHRASE),
            new Assert\Length(min: 2, max: 100, normalizer: [Text::class, 'normalize']),
        ])]
        public readonly ?string $q = null,
    ) {
    }

    public function phrase(): string
    {
        return Text::normalize((string) $this->q);
    }
}
