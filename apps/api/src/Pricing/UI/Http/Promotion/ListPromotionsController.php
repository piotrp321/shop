<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Pricing\Application\Query\InvalidPromotionCursor;
use App\Pricing\Application\Query\ListPromotions;
use App\Pricing\Application\Query\PromotionList;
use App\Pricing\Domain\Promotion\Promotion;
use App\Pricing\Domain\Promotion\PromotionStatus;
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

final class ListPromotionsController
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/promotions', name: 'pricing_promotions', methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listPromotions',
        summary: 'Promotion list',
        description: 'A page of promotions, newest start first (then by id), with the status at the time of the server. Requires the '
            .'`marketing.promotions.manage` permission. Page with the opaque `next` cursor as `after`, with the same filter; the first page (without `after`) also has the `total` of the matching promotions, counted up to 10 000.',
        tags: ['Pricing'],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', required: false, description: 'Only the promotions in this status now.', schema: new OA\Schema(type: 'string', enum: PromotionListQuery::STATUSES)),
            new OA\Parameter(name: 'type', in: 'query', required: false, description: 'Only the promotions of this type.', schema: new OA\Schema(type: 'string', enum: PromotionListQuery::TYPES)),
            new OA\Parameter(name: 'q', in: 'query', required: false, description: 'Only the promotions with this part in the name, in any position and without regard to case (1 to 100 characters).', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: Promotion::MAX_NAME_LENGTH)),
            new OA\Parameter(name: 'after', in: 'query', required: false, description: 'The `next` cursor of the previous page.', schema: new OA\Schema(type: 'string', minLength: 1, maxLength: PromotionListQuery::MAX_CURSOR_LENGTH)),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, description: 'Page size.', schema: new OA\Schema(type: 'integer', minimum: 1, maximum: ListPromotions::MAX_PER_PAGE, default: ListPromotions::DEFAULT_PER_PAGE)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'A page of the list. Possibly an empty one.', content: new OA\JsonContent(ref: new Model(type: PromotionListResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_QUERY),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `marketing.promotions.manage` permission (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::MARKETING_PROMOTIONS_MANAGE)]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] PromotionListQuery $query = new PromotionListQuery()): JsonResponse
    {
        $status = null === $query->status ? null : PromotionStatus::from($query->status);

        try {
            /** @var PromotionList $list */
            $list = $this->handle(new ListPromotions($status, $query->after, $query->perPage, $query->type, $query->namePart()));
        } catch (InvalidPromotionCursor) {
            // A cursor nobody issued is a bad parameter, a 400.
            throw new ValidationFailedException($query, new ConstraintViolationList([new ConstraintViolation(PromotionListQuery::CURSOR_MESSAGE, null, [], $query, 'after', null)]));
        }

        return new JsonResponse(PromotionListResponse::of($list));
    }
}
