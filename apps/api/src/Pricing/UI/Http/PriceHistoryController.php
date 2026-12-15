<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Pricing\Application\Query\GetPriceHistory;
use App\Pricing\Application\Query\InvalidPriceHistoryCursor;
use App\Pricing\Application\Query\PriceHistoryPage;
use App\Shared\UI\Http\ProblemResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class PriceHistoryController
{
    use HandleTrait;

    /** A UUID in any letter case; anything else matches no route (404), like an unknown variant. */
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/variants/{variantId}/price-history', name: 'pricing_price_history', requirements: ['variantId' => self::UUID], methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getPriceHistory',
        summary: 'Price history of a product variant',
        description: 'Every recorded change of the price of a product variant, newest first, with the price as it was set, '
            .'what made the change and, for a change by staff, who. Requires the `pricing.prices.view` permission. A variant that exists '
            .'but never had a price has an empty history. Page with the opaque `next` cursor as `after`; the total is not counted.',
        tags: ['Pricing'],
        parameters: [
            new OA\Parameter(name: 'variantId', in: 'path', required: true, description: 'Variant id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'after', in: 'query', required: false, description: 'The `next` cursor of the previous page.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: PriceHistoryQuery::MAX_CURSOR_LENGTH)),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, description: 'Page size.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: GetPriceHistory::MAX_PER_PAGE, default: GetPriceHistory::DEFAULT_PER_PAGE)),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'A page of the history. Possibly an empty one.',
                content: new OA\JsonContent(ref: new Model(type: PriceHistoryResponse::class)),
            ),
            new ProblemResponse(400, ProblemResponse::INVALID_QUERY),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `pricing.prices.view` permission (problem details).'),
            new ProblemResponse(404, 'No such variant, or the id is not a UUID (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::PRICING_PRICES_VIEW)]
    public function __invoke(string $variantId, #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] PriceHistoryQuery $query = new PriceHistoryQuery()): JsonResponse
    {
        try {
            /** @var PriceHistoryPage $page */
            $page = $this->handle(new GetPriceHistory($variantId, $query->after, $query->perPage));
        } catch (InvalidPriceHistoryCursor) {
            // A cursor nobody issued is a bad parameter, a 400.
            throw new ValidationFailedException($query, new ConstraintViolationList([new ConstraintViolation(PriceHistoryQuery::BAD_CURSOR, null, [], $query, 'after', $query->after)]));
        }

        return new JsonResponse(PriceHistoryResponse::of($page));
    }
}
