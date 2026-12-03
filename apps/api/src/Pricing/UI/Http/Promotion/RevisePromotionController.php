<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Pricing\Application\Command\RevisePromotion;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class RevisePromotionController
{
    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        private PromotionResponder $responder,
    ) {
    }

    #[Route('/api/v1/admin/promotions/{id}', name: 'pricing_revise_promotion', methods: ['PUT'])]
    #[Security(name: 'backoffice')]
    #[OA\Put(
        operationId: 'revisePromotion',
        summary: 'Change a promotion',
        description: 'Sends the whole promotion as it should be, based on the `version` seen. Administrators and marketing only. '
            .'A planned promotion changes everything. An active one changes only its name and its end: any other value different '
            .'from the stored one is a 409 `promotion-not-editable`, and an end at or before the time of the server ends it at once '
            .'(the next whole second; "end now" sends the time of the browser). An ended promotion changes no more. A period '
            .'overlapping another promotion with a common variant is a 409 `promotion-overlap`; a variant the promotion gains must '
            .'exist in the catalog and have a current price.',
        tags: ['Pricing'],
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, description: 'Promotion id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: RevisePromotionRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The promotion as saved.', content: new OA\JsonContent(ref: new Model(type: PromotionResponse::class))),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member may not change promotions (problem details).'),
            new ProblemResponse(404, 'No such promotion, also an id that is not a UUID (problem details).'),
            new ProblemResponse(409, 'The promotion changed since the given version (`about:blank`), its status does not allow the change (`promotion-not-editable`), or variants are in another promotion of an overlapping period (`promotion-overlap`); see `PricingConflictProblem`. Nothing is changed.', 'PricingConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field is invalid, a key is missing or of a wrong type, or an added variant does not exist or has no current price (problem details with `violations`, a variant at `variantIds[<index>]`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PromotionAttributes::MANAGE_PROMOTIONS)]
    public function __invoke(
        string $id,
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        #[RequiredKeysBody]
        RevisePromotionRequest $promotion,
    ): JsonResponse {
        // Validated by the payload mapping.
        \assert(\is_string($promotion->name) && \is_int($promotion->percentOff) && \is_array($promotion->variantIds) && \is_int($promotion->version));
        /** @var list<string> $variantIds */
        $variantIds = $promotion->variantIds;

        try {
            $this->commandBus->dispatch(new RevisePromotion(
                $id,
                $promotion->version,
                $promotion->name,
                $promotion->percentOff,
                Rfc3339::parse($promotion->startsAt),
                Rfc3339::parse($promotion->endsAt) ?? throw new \LogicException('Validated by the payload mapping.'),
                $variantIds,
                $staffMember->id(),
                $staffMember->username(),
            ));
        } catch (\Throwable $cause) {
            throw PromotionWriteFailures::translate($cause, $promotion, $variantIds);
        }

        return $this->responder->respond($id);
    }
}
