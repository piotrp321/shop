<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Inventory\Application\Command\CorrectStock;
use App\Inventory\Application\Command\StockView;
use App\Inventory\Domain\Warehouse\UnknownWarehouse;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class CorrectStockController
{
    use HandleTrait;

    /** A UUID in any letter case; anything else matches no route (404), like an unknown variant. */
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(#[Autowire(service: 'command.bus')] MessageBusInterface $commandBus)
    {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/v1/admin/variants/{variantId}/stock/corrections', name: 'inventory_correct_stock', requirements: ['variantId' => self::UUID], methods: ['POST'])]
    #[IsGranted(PermissionCatalog::INVENTORY_STOCK_CHANGE)]
    public function __invoke(
        string $variantId,
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        #[RequiredKeysBody]
        CorrectStockRequest $correction,
    ): JsonResponse {
        // Validated by the payload mapping: integers (the version may be null) and strings (the note may be null).
        \assert(\is_int($correction->physical) && (null === $correction->version || \is_int($correction->version)));
        \assert(\is_string($correction->reason) && (null === $correction->note || \is_string($correction->note)));

        \assert(\is_string($correction->warehouseId));

        try {
            $stock = $this->handle(CorrectStock::byStaff(
                $variantId,
                $correction->warehouseId,
                $correction->physical,
                $correction->version,
                $correction->reason,
                $correction->note,
                $staffMember->id(),
                $staffMember->username(),
            ));
        } catch (UnknownWarehouse $unknown) {
            // The warehouse is a field of the body, so its absence is a violation there, not a 404 of the route.
            throw new UnprocessableEntityHttpException(previous: new ValidationFailedException($correction, new ConstraintViolationList([new ConstraintViolation($unknown->getMessage(), null, [], $correction, 'warehouseId', $correction->warehouseId)])));
        }
        \assert($stock instanceof StockView);

        return new JsonResponse(StockStateResponse::of($stock));
    }
}
