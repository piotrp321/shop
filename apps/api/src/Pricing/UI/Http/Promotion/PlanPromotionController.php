<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Pricing\Application\Command\PlanPromotion;
use App\Shared\Infrastructure\Http\Idempotency\AdminCreations;
use App\Shared\UI\Http\IdempotencyKeyHeader;
use App\Shared\UI\Http\RequiredKeysBody;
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
