<?php

declare(strict_types=1);

namespace App\Catalog\UI\Http;

use App\Catalog\Application\Query\ListSitemapProductChunks;
use App\Catalog\Application\Query\SitemapChunkList;
use App\Catalog\Application\Query\SitemapCutNotPublished;
use App\Shared\Infrastructure\Http\Cache\CacheTagger;
use App\Shared\Infrastructure\Http\Cache\CacheTags;
use App\Shared\Infrastructure\Http\Cache\PublicReadErrorCacheSubscriber;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

final class SitemapProductChunksController
{
    use HandleTrait;

    /** About the time the worker needs for the first cut (10 s on 10 million products) and to take the message. */
    private const int RETRY_AFTER_SECONDS = 30;

    public function __construct(MessageBusInterface $queryBus, private readonly CacheTagger $cacheTagger)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/sitemap/product-chunks', name: 'catalog_sitemap_product_chunks', methods: ['GET'], defaults: [PublicReadErrorCacheSubscriber::ROUTE_DEFAULT => true])]
    #[OA\Get(
        operationId: 'listSitemapProductChunks',
        summary: 'Chunks of the product sitemap',
        description: 'The chunks that the product sitemap is cut into, in the order of the product id. Every product, published or '
            .'not, belongs to exactly one chunk; the first chunk reaches back to the lowest id and the last to the highest, so a '
            .'product created after the chunks were cut is in one of them. The key of a chunk is opaque: pass it unchanged to '
            .'`getSitemapProducts`. An empty catalogue has one chunk. The chunks are read from the published cut of the ids of all the '
            .'products (the command `catalog:sitemap:cut`, at every deployment and every hour, and the worker when a chunk grows past the '
            .'row limit), so a new product reaches the cut only with the next one. Until the first cut is published the endpoint answers 503. '
            .'The response is public, kept for 60 s by a browser and for an hour by a shared cache, and tagged for purging.',
        tags: ['Catalog'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The chunks, at least one.',
                content: new OA\JsonContent(ref: new Model(type: SitemapChunkList::class)),
            ),
            new OA\Response(
                response: 401,
                description: 'An access token was sent and is invalid (problem details, `WWW-Authenticate: Bearer`). No token is needed.',
                content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem')),
            ),
            new OA\Response(
                response: 503,
                description: 'No cut of the chunks is published yet (the worker has been asked to cut them; `Retry-After` tells the seconds to wait), or a token was sent and the keys of its issuer cannot be fetched (problem details without detail), or a query of the database ran longer than its time limit and was cancelled (problem details with a Polish `detail`; `Retry-After` tells the seconds to wait).',
                headers: [new OA\Header(header: 'Retry-After', description: 'Seconds to wait before the next attempt (set when no cut is published yet and with a cancelled query).', schema: new OA\Schema(type: 'integer', minimum: 1))],
                content: new OA\MediaType(mediaType: 'application/problem+json', schema: new OA\Schema(ref: '#/components/schemas/Problem')),
            ),
        ],
    )]
    public function __invoke(): JsonResponse
    {
        try {
            /** @var SitemapChunkList $chunks */
            $chunks = $this->handle(new ListSitemapProductChunks());
        } catch (HandlerFailedException $failure) {
            // The sync bus wraps the handler's exception; without a published cut the worker has been asked for one.
            $wrapped = $failure->getWrappedExceptions();
            if (1 === \count($wrapped) && reset($wrapped) instanceof SitemapCutNotPublished) {
                throw new ServiceUnavailableHttpException(self::RETRY_AFTER_SECONDS, previous: $failure);
            }

            throw $failure;
        }

        $response = new JsonResponse($chunks);
        $response->setPublic();
        $response->setMaxAge(60);
        $response->setSharedMaxAge(3600);
        $this->cacheTagger->tag($response, [CacheTags::CATALOG]);

        return $response;
    }
}
