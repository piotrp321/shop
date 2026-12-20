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
