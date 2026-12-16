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
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'listStockTransfers',
        summary: 'List the stock transfers',
        description: 'Newest first, optionally of one status and of one warehouse (the source or the destination). Requires the `inventory.stock.view` permission.',
        tags: ['Inventory'],
        parameters: [
            new OA\Parameter(name: 'status', in: 'query', required: false, schema: new OA\Schema(type: 'string', enum: StockTransferListQuery::STATUSES)),
            new OA\Parameter(name: 'warehouseId', in: 'query', required: false, description: 'A warehouse (UUID): the transfers from or to it.', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'after', in: 'query', required: false, description: 'The `next` of the previous page.', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'perPage', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: ListStockTransfers::DEFAULT_PER_PAGE, maximum: ListStockTransfers::MAX_PER_PAGE, minimum: 1)),
        ],
        responses: [
            new OA\Response(response: 200, description: 'A page of transfers.', content: new OA\JsonContent(ref: new Model(type: StockTransferListResponse::class))),
            new ProblemResponse(400, 'A query parameter is invalid (problem details with `violations`).'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `inventory.stock.view` permission (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::INVENTORY_STOCK_VIEW)]
    public function list(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] StockTransferListQuery $query = new StockTransferListQuery()): JsonResponse
    {
        $page = $this->queryBus->dispatch(new ListStockTransfers($query->status, null === $query->warehouseId ? null : strtolower($query->warehouseId), null === $query->after ? null : (int) $query->after, $query->perPage))->last(HandledStamp::class)?->getResult();
        \assert($page instanceof StockTransferPage);

        return new JsonResponse(StockTransferListResponse::of($page));
    }

    #[Route('/api/v1/admin/stock-transfers/{id}', name: 'inventory_get_stock_transfer', requirements: ['id' => self::UUID], methods: ['GET'])]
    #[Security(name: 'backoffice')]
    #[OA\Get(
        operationId: 'getStockTransfer',
        summary: 'Get a stock transfer',
        description: 'The transfer with its lines and steps. Requires the `inventory.stock.view` permission.',
        tags: ['Inventory'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        responses: [
            new OA\Response(response: 200, description: 'The transfer.', content: new OA\JsonContent(ref: new Model(type: StockTransferResponse::class))),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `inventory.stock.view` permission (problem details).'),
            new ProblemResponse(404, 'No such transfer (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::INVENTORY_STOCK_VIEW)]
    public function get(string $id): JsonResponse
    {
        return $this->respond($id, Response::HTTP_OK);
    }

    #[Route('/api/v1/admin/stock-transfers', name: 'inventory_create_stock_transfer', methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'createStockTransfer',
        summary: 'Create a stock transfer',
        description: 'Requires the `inventory.stock.change` permission. Nothing leaves a shelf until the dispatch. The `Idempotency-Key` '
            .'makes the request idempotent: the same key with the same body answers 200 with the transfer created first.',
        tags: ['Inventory'],
        parameters: [
            new OA\Parameter(name: 'Idempotency-Key', in: 'header', required: true, description: 'Key of the creation, chosen by the client (e.g. a UUID made when the form opens): 1 to 100 characters, letters, digits, ".", "_", ":" or "-".', schema: new OA\Schema(type: 'string', maxLength: ReceiptKey::MAX_LENGTH, minLength: 1, pattern: '^[A-Za-z0-9._:-]{1,100}$')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: CreateStockTransferRequest::class))),
        responses: [
            new OA\Response(response: 201, description: 'The created transfer (`Location` names it).', content: new OA\JsonContent(ref: new Model(type: StockTransferResponse::class))),
            new OA\Response(response: 200, description: 'The transfer created first with the key.', content: new OA\JsonContent(ref: new Model(type: StockTransferResponse::class))),
            new ProblemResponse(400, 'The `Idempotency-Key` header is missing or malformed (problem details with `violations`), or the body is not valid JSON (problem details).'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `inventory.stock.change` permission (problem details).'),
            new ProblemResponse(409, 'The key belongs to another transfer (problem details). Nothing is changed.'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field is invalid, a warehouse or variant does not exist, a key is missing or of a wrong type (problem details with `violations`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'changeStockTransferStatus',
        summary: 'Dispatch, receive or cancel a stock transfer',
        description: 'Requires the `inventory.stock.change` permission. The dispatch takes the units out of the source warehouse (each '
            .'line at most the units of the source and at most the available units), the receipt puts them into the destination, '
            .'the cancellation of a transfer in transit puts them back into the source; each with a stock movement.',
        tags: ['Inventory'],
        parameters: [new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string', format: 'uuid'))],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: ChangeStockTransferStatusRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The transfer as saved.', content: new OA\JsonContent(ref: new Model(type: StockTransferResponse::class))),
            new ProblemResponse(400, 'The body is not valid JSON (problem details).'),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `inventory.stock.change` permission (problem details).'),
            new ProblemResponse(404, 'No such transfer (problem details).'),
            new ProblemResponse(409, 'The transfer changed since the version, the transition is not allowed from its status, or the source warehouse cannot give every line (problem details of type `transfer-shortage` with `shortages`: `variantId`, `sku`, `requested`, `available`). Nothing is changed.'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'A field is invalid, a key is missing or of a wrong type (problem details with `violations`), or a warehouse would hold more than 1 000 000 units of a variant (problem details).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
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
