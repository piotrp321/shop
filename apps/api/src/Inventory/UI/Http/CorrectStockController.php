<?php

declare(strict_types=1);

namespace App\Inventory\UI\Http;

use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use App\Inventory\Application\Command\CorrectStock;
use App\Inventory\Application\Command\StockView;
use App\Inventory\Domain\Warehouse\UnknownWarehouse;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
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

    /** Attribute of StockVoter (Infrastructure): the controller only knows its name. */
    private const string MANAGE_STOCK = 'MANAGE_STOCK';

    /** A UUID in any letter case; anything else matches no route (404), like an unknown variant. */
    private const string UUID = '[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}';

    public function __construct(#[Autowire(service: 'command.bus')] MessageBusInterface $commandBus)
    {
        $this->messageBus = $commandBus;
    }

    #[Route('/api/v1/admin/variants/{variantId}/stock/corrections', name: 'inventory_correct_stock', requirements: ['variantId' => self::UUID], methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'correctStock',
        summary: 'Correct the stock of a product variant',
        description: 'Sets the physical stock to the counted units, with a reason (a note is required for `other`). '
            .'Administrators and the warehouse only. Send the `version` of the stock you saw (null for a variant without a stock '
            .'record): a stock changed since then is a 409 and nothing is overwritten, so repeating a correction that succeeded '
            .'is a 409 too. Counting what the stock has changes nothing: the version stays and no history entry is recorded. '
            .'The history entry names the staff member of the token.',
        tags: ['Inventory'],
        parameters: [
            new OA\Parameter(name: 'variantId', in: 'path', required: true, description: 'Variant id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'The stock as saved, or as it was when nothing changed.',
                content: new OA\JsonContent(ref: new Model(type: StockStateResponse::class)),
            ),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member is neither an administrator nor in the warehouse (problem details).'),
            new ProblemResponse(404, 'No such variant, or the id is not a UUID (problem details).'),
            new ProblemResponse(409, 'The stock was changed since the given version, or created since the null version (`stock-modified`); or less was counted than is reserved, `detail` names the reserved units (`correction-below-reserved`); see `StockCorrectionConflictProblem`. Nothing is changed.', 'StockCorrectionConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'The count is out of range, the warehouses would hold more than 1 000 000 units together, the warehouse does not exist, the reason unknown, the note too long or missing for `other`, or a key is missing or of a wrong type (problem details with `violations`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(self::MANAGE_STOCK)]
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
