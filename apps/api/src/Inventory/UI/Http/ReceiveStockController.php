<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Inventory\Application\Command\ReceiveStock;
use App\Inventory\Application\Command\ReceiveStockResult;
use App\Inventory\Domain\Stock\InvalidReceiptKey;
use App\Inventory\Domain\Stock\ReceiptKey;
use App\Inventory\Domain\Warehouse\UnknownWarehouse;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class ReceiveStockController
{
    use HandleTrait;

    /** A UUID in any letter case; anything else matches no route (404), like an unknown variant. */
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    private const string IDEMPOTENCY_KEY = 'Idempotency-Key';

    public function __construct(#[Autowire(service: 'command.bus')] MessageBusInterface $commandBus)
    {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/v1/admin/variants/{variantId}/stock/receipts', name: 'inventory_receive_stock', requirements: ['variantId' => self::UUID], methods: ['POST'])]
    #[IsGranted(PermissionCatalog::INVENTORY_STOCK_CHANGE)]
    public function __invoke(
        string $variantId,
        Request $request,
        #[CurrentUser] AuthenticatedStaffMember $staffMember,
        #[RequiredKeysBody]
        ReceiveStockRequest $receipt,
    ): JsonResponse {
        // Validated by the payload mapping: an integer, and a string or null.
        \assert(\is_string($receipt->warehouseId) && \is_int($receipt->quantity) && (null === $receipt->note || \is_string($receipt->note)));
        $key = self::idempotencyKey($request);

        try {
            $result = $this->handle(ReceiveStock::byStaff($variantId, $receipt->warehouseId, $receipt->quantity, $key, $receipt->note, $staffMember->id(), $staffMember->username()));
        } catch (UnknownWarehouse $unknown) {
            throw self::unknownWarehouse($receipt, $unknown);
        }
        \assert($result instanceof ReceiveStockResult);

        return new JsonResponse(StockStateResponse::of($result->stock), $result->repeated ? Response::HTTP_OK : Response::HTTP_CREATED);
    }

    /**
     * A missing or malformed key is a 400 with a violation of the header, like a bad query parameter.
     */
    private static function idempotencyKey(Request $request): string
    {
        $key = $request->headers->get(self::IDEMPOTENCY_KEY);
        if (null === $key) {
            throw self::badKey($key, 'Nagłówek Idempotency-Key jest wymagany.');
        }
        try {
            return ReceiptKey::fromClient($key)->toString();
        } catch (InvalidReceiptKey $invalid) {
            throw self::badKey($key, $invalid->getMessage());
        }
    }

    /**
     * The warehouse is a field of the body, so its absence is a violation there, not a 404 of the route.
     */
    private static function unknownWarehouse(ReceiveStockRequest $receipt, UnknownWarehouse $unknown): UnprocessableEntityHttpException
    {
        return new UnprocessableEntityHttpException(previous: new ValidationFailedException($receipt, new ConstraintViolationList([new ConstraintViolation($unknown->getMessage(), null, [], $receipt, 'warehouseId', $receipt->warehouseId)])));
    }

    private static function badKey(?string $key, string $message): BadRequestHttpException
    {
        $violations = new ConstraintViolationList([new ConstraintViolation($message, $message, [], $key, self::IDEMPOTENCY_KEY, $key)]);

        return new BadRequestHttpException($message, new ValidationFailedException($key, $violations));
    }
}
