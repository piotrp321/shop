<?php

declare(strict_types=1);

namespace App\Pricing\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Pricing\Application\Command\SetVariantPrice;
use App\Pricing\Application\Query\ListedPrice;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

final class ChangePriceController
{
    use HandleTrait;

    /** A UUID in any letter case; anything else matches no route (404), like an unknown variant. */
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(#[Autowire(service: 'command.bus')] MessageBusInterface $commandBus)
    {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/v1/admin/variants/{variantId}/price', name: 'pricing_change_price', requirements: ['variantId' => self::UUID], methods: ['PUT'])]
    #[IsGranted(PermissionCatalog::PRICING_PRICES_CHANGE)]
    public function __invoke(
        string $variantId,
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        #[RequiredKeysBody]
        ChangePriceRequest $change,
    ): JsonResponse {
        // Validated by the payload mapping: an integer, and an integer or null.
        \assert(\is_int($change->gross) && (null === $change->version || \is_int($change->version)));

        /** @var ListedPrice $price */
        $price = $this->handle(SetVariantPrice::byStaff($variantId, $change->gross, $change->version, $staffMember->id(), $staffMember->username()));

        return new JsonResponse(ListedPriceResponse::of($price));
    }
}
