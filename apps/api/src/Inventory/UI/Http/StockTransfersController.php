<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Inventory\Application\Command\ChangeStockTransferStatus;
use App\Inventory\Application\Command\CreateStockTransfer;
use App\Inventory\Application\Command\CreateStockTransferResult;
use App\Inventory\Application\Command\InvalidStockTransfer;
use App\Inventory\Application\Query\GetStockTransfer;
use App\Inventory\Application\Query\ListStockTransfers;
use App\Inventory\Application\Query\StockTransferDetail;
use App\Inventory\Application\Query\StockTransferPage;
use App\Inventory\Domain\Stock\InvalidReceiptKey;
use App\Inventory\Domain\Stock\ReceiptKey;
use App\Inventory\Domain\Transfer\TransferTransition;
use App\Shared\UI\Http\RequiredKeysBody;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * Stock transfers between warehouses (docs/features/stock-transfers/spec.md, A1–A4). Reading them takes
 * `inventory.stock.view`, creating and moving them `inventory.stock.change`.
 */
final readonly class StockTransfersController
{
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';
    private const string IDEMPOTENCY_KEY = 'Idempotency-Key';

    public function __construct(
        #[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus,
        #[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus,
    ) {
    }

    #[Route('/api/v1/admin/stock-transfers', name: 'inventory_list_stock_transfers', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::INVENTORY_STOCK_VIEW)]
    public function list(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] StockTransferListQuery $query = new StockTransferListQuery()): JsonResponse
    {
        $page = $this->queryBus->dispatch(new ListStockTransfers($query->status, null === $query->warehouseId ? null : strtolower($query->warehouseId), null === $query->after ? null : (int) $query->after, $query->perPage))->last(HandledStamp::class)?->getResult();
        \assert($page instanceof StockTransferPage);

        return new JsonResponse(StockTransferListResponse::of($page));
    }

    #[Route('/api/v1/admin/stock-transfers/{id}', name: 'inventory_get_stock_transfer', requirements: ['id' => self::UUID], methods: ['GET'])]
    #[IsGranted(PermissionCatalog::INVENTORY_STOCK_VIEW)]
    public function get(string $id): JsonResponse
    {
        return $this->respond($id, Response::HTTP_OK);
    }

    #[Route('/api/v1/admin/stock-transfers', name: 'inventory_create_stock_transfer', methods: ['POST'])]
    #[IsGranted(PermissionCatalog::INVENTORY_STOCK_CHANGE)]
    public function create(Request $request, #[CurrentUser] AuthenticatedStaffMember $staffMember, #[RequiredKeysBody] CreateStockTransferRequest $transfer): JsonResponse
    {
        // Validated by the payload mapping.
        \assert(\is_string($transfer->sourceWarehouseId) && \is_string($transfer->destinationWarehouseId) && (null === $transfer->note || \is_string($transfer->note)));
        $key = self::idempotencyKey($request);

        try {
            $result = $this->commandBus->dispatch(new CreateStockTransfer(Uuid::v7()->toRfc4122(), $key, strtolower($transfer->sourceWarehouseId), strtolower($transfer->destinationWarehouseId), $transfer->lines(), $transfer->note, $staffMember->username()))->last(HandledStamp::class)?->getResult();
        } catch (InvalidStockTransfer $invalid) {
            throw new UnprocessableEntityHttpException(previous: new ValidationFailedException($transfer, new ConstraintViolationList([new ConstraintViolation($invalid->getMessage(), null, [], $transfer, $invalid->field, null)])));
        }
        \assert($result instanceof CreateStockTransferResult);

        $response = $this->respond($result->transferId, $result->repeated ? Response::HTTP_OK : Response::HTTP_CREATED);
        $response->headers->set('Location', '/api/v1/admin/stock-transfers/'.$result->transferId);

        return $response;
    }

    #[Route('/api/v1/admin/stock-transfers/{id}/status-changes', name: 'inventory_change_stock_transfer_status', requirements: ['id' => self::UUID], methods: ['POST'])]
    #[IsGranted(PermissionCatalog::INVENTORY_STOCK_CHANGE)]
    public function changeStatus(string $id, #[CurrentUser] AuthenticatedStaffMember $staffMember, #[RequiredKeysBody] ChangeStockTransferStatusRequest $change): JsonResponse
    {
        \assert(\is_string($change->transition) && \is_int($change->version));

        $this->commandBus->dispatch(new ChangeStockTransferStatus(strtolower($id), TransferTransition::from($change->transition), $change->version, $staffMember->id(), $staffMember->username()));

        return $this->respond($id, Response::HTTP_OK);
    }

    private function respond(string $id, int $status): JsonResponse
    {
        $transfer = $this->queryBus->dispatch(new GetStockTransfer(strtolower($id)))->last(HandledStamp::class)?->getResult();
        \assert($transfer instanceof StockTransferDetail);

        return new JsonResponse(StockTransferResponse::of($transfer), $status);
    }

    /**
     * A missing or malformed key is a 400 with a violation of the header, like a bad query parameter.
     */
    private static function idempotencyKey(Request $request): string
    {
        $key = $request->headers->get(self::IDEMPOTENCY_KEY);
        try {
            return ReceiptKey::fromString($key ?? '')->toString();
        } catch (InvalidReceiptKey $invalid) {
            $message = null === $key ? 'Nagłówek Idempotency-Key jest wymagany.' : $invalid->getMessage();

            throw new BadRequestHttpException($message, new ValidationFailedException($key, new ConstraintViolationList([new ConstraintViolation($message, $message, [], $key, self::IDEMPOTENCY_KEY, $key)])));
        }
    }
}
