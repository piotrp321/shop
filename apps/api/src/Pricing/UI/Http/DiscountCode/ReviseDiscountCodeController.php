<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\DiscountCode;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Pricing\Application\Command\ReviseDiscountCode;
use App\Pricing\Domain\DiscountCode\DiscountKind;
use App\Pricing\UI\Http\Promotion\Rfc3339;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class ReviseDiscountCodeController
{
    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        private DiscountCodeResponder $responder,
        private DiscountCodeBodyReader $reader,
    ) {
    }

    #[Route('/api/v1/admin/discount-codes/{id}', name: 'pricing_revise_discount_code', methods: ['PUT'])]
    #[IsGranted(PermissionCatalog::MARKETING_DISCOUNT_CODES_MANAGE)]
    public function __invoke(
        string $id,
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        Request $request,
    ): JsonResponse {
        // An unknown code is a 404 whatever the body; the command looks it up again under its lock.
        $this->responder->find($id);
        $body = $this->reader->read($request, ReviseDiscountCodeRequest::class);
        // Validated by the reader.
        \assert(\is_string($body->kind) && \is_int($body->value) && \is_bool($body->enabled) && \is_bool($body->combinesWithCatalog) && \is_bool($body->combinesWithCart) && \is_bool($body->combinesWithFreeDelivery) && \is_int($body->version));
        \assert((null === $body->minimumOrderGross || \is_int($body->minimumOrderGross)) && (null === $body->usageLimit || \is_int($body->usageLimit)));

        try {
            $this->commandBus->dispatch(new ReviseDiscountCode(
                $id,
                $body->version,
                DiscountKind::from($body->kind),
                $body->value,
                $body->minimumOrderGross,
                Rfc3339::parse($body->startsAt) ?? throw new \LogicException('Validated by the reader.'),
                Rfc3339::parse($body->endsAt),
                $body->usageLimit,
                $body->enabled,
                $body->combinesWithCatalog,
                $body->combinesWithCart,
                $body->combinesWithFreeDelivery,
                $staffMember->id(),
                $staffMember->username(),
            ));
        } catch (\Throwable $cause) {
            throw DiscountCodeWriteFailures::translate($cause, $body);
        }

        return $this->responder->respond($id);
    }
}
