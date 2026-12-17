<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Pricing\Application\Command\PlanPromotion;
use App\Shared\Infrastructure\Http\Idempotency\AdminCreations;
use App\Shared\UI\Http\IdempotencyKeyHeader;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class PlanPromotionController
{
    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        private PromotionResponder $responder,
        private AdminCreations $creations,
    ) {
    }

    #[Route('/api/v1/admin/promotions', name: 'pricing_plan_promotion', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'planPromotion',
        summary: 'Plan a promotion',
        description: 'Plans a promotion for a period. Requires the `marketing.promotions.manage` permission. A catalog promotion lowers by a percent or '
            .'an amount the prices of a list of variants or of a category with its subcategories; promotions may overlap and of '
            .'those of a variant the lowest price wins. A cart promotion gives an automatic discount or the free delivery to an '
            .'order from its minimum value. Every variant must exist in the catalog and have a current price, the category must '
            .'exist. The promotion names the staff member of the token.'.IdempotencyKeyHeader::REPLAY,
        tags: ['Pricing'],
        parameters: [
            new OA\Parameter(name: IdempotencyKeyHeader::NAME, in: 'header', required: true, description: IdempotencyKeyHeader::DESCRIPTION, schema: new OA\Schema(type: 'string', maxLength: 100, minLength: 1, pattern: IdempotencyKeyHeader::PATTERN)),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: PromotionRequest::class))),
        responses: [
            new OA\Response(response: 201, description: 'The planned promotion (`Location` names it).', content: new OA\JsonContent(ref: new Model(type: PromotionResponse::class))),
            new OA\Response(response: 200, description: 'The promotion planned earlier by a request with the same key and body.', content: new OA\JsonContent(ref: new Model(type: PromotionResponse::class))),
            new ProblemResponse(400, 'The body is not valid JSON, or the `Idempotency-Key` header is missing or malformed (problem details, the header with `violations`).'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `marketing.promotions.manage` permission (problem details).'),
            new ProblemResponse(404, 'A request repeated with the key of a promotion deleted since (problem details). Nothing is changed.'),
            new ProblemResponse(409, 'The key was used for another body (`creation-key-reused`, see `PricingConflictProblem`). Nothing is changed.', 'PricingConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field is invalid, a key is missing or of a wrong type, a variant does not exist or has no current price, or the category does not exist (problem details with `violations`, each at the path of its field, a variant at `variantIds[<index>]`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::MARKETING_PROMOTIONS_MANAGE)]
    public function __invoke(
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        Request $request,
        #[RequiredKeysBody]
        PromotionRequest $promotion,
    ): JsonResponse {
        // Validated by the payload mapping.
        \assert(\is_string($promotion->name) && \is_array($promotion->variantIds));
        /** @var list<string> $variantIds */
        $variantIds = $promotion->variantIds;
        $key = IdempotencyKeyHeader::of($request);

        try {
            $creation = $this->creations->create($staffMember->id(), $key, 'planPromotion', $promotion, fn (string $id) => $this->commandBus->dispatch(PlanPromotion::byStaff(
                $id,
                $promotion->name,
                $promotion->terms(),
                Rfc3339::parse($promotion->startsAt),
                Rfc3339::parse($promotion->endsAt) ?? throw new \LogicException('Validated by the payload mapping.'),
                $staffMember->id(),
                $staffMember->username(),
            )));
        } catch (\Throwable $cause) {
            throw PromotionWriteFailures::translate($cause, $promotion, $variantIds);
        }

        if (!$creation->created) {
            return $this->responder->respond($creation->id, Response::HTTP_OK);
        }
        $response = $this->responder->respond($creation->id, Response::HTTP_CREATED);
        $response->headers->set('Location', '/api/v1/admin/promotions/'.$creation->id);

        return $response;
    }
}
