<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\Promotion;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Pricing\Application\Command\RevisePromotion;
use App\Shared\UI\Http\RequiredKeysBody;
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
    #[IsGranted(PermissionCatalog::MARKETING_PROMOTIONS_MANAGE)]
    public function __invoke(
        string $id,
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        #[RequiredKeysBody]
        RevisePromotionRequest $promotion,
    ): JsonResponse {
        // Validated by the payload mapping.
        \assert(\is_string($promotion->name) && \is_array($promotion->variantIds) && \is_int($promotion->version));
        /** @var list<string> $variantIds */
        $variantIds = $promotion->variantIds;

        try {
            $this->commandBus->dispatch(new RevisePromotion(
                $id,
                $promotion->version,
                $promotion->name,
                $promotion->terms(),
                Rfc3339::parse($promotion->startsAt),
                Rfc3339::parse($promotion->endsAt) ?? throw new \LogicException('Validated by the payload mapping.'),
                $staffMember->id(),
                $staffMember->username(),
            ));
        } catch (\Throwable $cause) {
            throw PromotionWriteFailures::translate($cause, $promotion, $variantIds);
        }

        return $this->responder->respond($id);
    }
}
