<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http\DiscountCode;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Pricing\Application\Command\CreateDiscountCode;
use App\Pricing\Domain\DiscountCode\DiscountKind;
use App\Pricing\UI\Http\Promotion\Rfc3339;
use App\Shared\Infrastructure\Http\Idempotency\AdminCreations;
use App\Shared\UI\Http\IdempotencyKeyHeader;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final readonly class CreateDiscountCodeController
{
    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        private DiscountCodeResponder $responder,
        private DiscountCodeBodyReader $reader,
        private AdminCreations $creations,
    ) {
    }

    #[Route('/api/v1/admin/discount-codes', name: 'pricing_create_discount_code', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::MARKETING_DISCOUNT_CODES_MANAGE)]
    public function __invoke(
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        Request $request,
    ): JsonResponse {
        $body = $this->reader->read($request, CreateDiscountCodeRequest::class);
        // Validated by the reader.
        \assert(\is_string($body->code) && \is_string($body->kind) && \is_int($body->value) && \is_bool($body->enabled) && \is_bool($body->combinesWithCatalog) && \is_bool($body->combinesWithCart) && \is_bool($body->combinesWithFreeDelivery));
        \assert((null === $body->minimumOrderGross || \is_int($body->minimumOrderGross)) && (null === $body->usageLimit || \is_int($body->usageLimit)));
        $key = IdempotencyKeyHeader::of($request);

        try {
            $creation = $this->creations->create($staffMember->id(), $key, 'createDiscountCode', $body, fn (string $id) => $this->commandBus->dispatch(new CreateDiscountCode(
                $id,
                $body->code,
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
            )));
        } catch (\Throwable $cause) {
            throw DiscountCodeWriteFailures::translate($cause, $body);
        }

        if (!$creation->created) {
            return $this->responder->respond($creation->id, Response::HTTP_OK);
        }
        $response = $this->responder->respond($creation->id, Response::HTTP_CREATED);
        $response->headers->set('Location', '/api/v1/admin/discount-codes/'.$creation->id);

        return $response;
    }
}
