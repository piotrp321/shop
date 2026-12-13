<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\GetSearchSuggestions;
use App\Catalog\Application\Query\ProductListUnavailable;
use App\Catalog\Application\Query\SearchSuggestions;
use App\Catalog\Application\Search\SearchUnavailable;
use App\Shared\Infrastructure\Http\Cache\CacheTagger;
use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Shared\Infrastructure\Http\Cache\PublicReadErrorCacheSubscriber;
use App\Shared\UI\Http\ProblemResponse;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

final class SearchSuggestionsController
{
    use HandleTrait;

    public function __construct(MessageBusInterface $queryBus, private readonly CacheTagger $cacheTagger)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/search-suggestions', name: 'catalog_search_suggestions', methods: ['GET'], defaults: [PublicReadErrorCacheSubscriber::ROUTE_DEFAULT => true])]
    #[OA\Get(
        operationId: 'getSearchSuggestions',
        summary: 'Search suggestions',
        description: 'Suggestions while typing in the search box: at most 8 published products whose name or brand has every '
            .'word of the phrase, the last one as the beginning of a word (missing Polish characters are tolerated, typos are '
            .'not), and at most 5 categories whose name has every word of the phrase as the beginning of a word, in the order '
            .'of the category tree. The response is public, kept for 60 s and tagged for purging.',
        tags: ['Catalog'],
        parameters: [
            new OA\Parameter(name: 'q', in: 'query', required: true, description: 'The phrase typed, 2 to 100 characters once trimmed, by the rules of `q` of `GET /api/v1/products`.', schema: new OA\Schema(type: 'string', minLength: 2, maxLength: 100)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The suggestions.', content: new OA\JsonContent(ref: '#/components/schemas/SearchSuggestions')),
            new ProblemResponse(400, 'The phrase is missing or invalid (problem details with `violations`).'),
            new ProblemResponse(401, ProblemResponse::INVALID_OPTIONAL_TOKEN),
            new OA\Response(
                response: 503,
                description: 'The search service is unavailable or busy (problem details with a `detail` for the client and '
                    .'`Retry-After`), or a token was sent and the keys of its issuer cannot be fetched (problem details without detail).',
                headers: [new OA\Header(header: 'Retry-After', description: 'Seconds to wait before the next attempt (only when the search is unavailable or busy).', schema: new OA\Schema(type: 'integer', minimum: 1))],
                content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem')),
            ),
        ],
    )]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] SearchSuggestionsQuery $query): JsonResponse
    {
        try {
            /** @var SearchSuggestions $suggestions */
            $suggestions = $this->handle(new GetSearchSuggestions($query->phrase()));
        } catch (SearchUnavailable $cause) {
            throw new ProductListUnavailable($cause);
        }

        $response = new JsonResponse($suggestions);
        $response->setPublic();
        $response->setMaxAge(60);
        $this->cacheTagger->tag($response, [CacheTags::CATALOG]);

        return $response;
    }
}
