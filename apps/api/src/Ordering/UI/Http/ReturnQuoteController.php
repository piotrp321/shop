<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Query\QuoteReturn;
use App\Ordering\Application\Query\ReturnQuote;
use App\Ordering\Domain\InvalidReturnQuantities;
use App\Ordering\Domain\StaffTransition;
use App\Shared\UI\Http\ProblemResponse;
use App\Shared\UI\Http\RequiredKeysBody;
use Nelmio\ApiDocBundle\Attribute\Model;
use Nelmio\ApiDocBundle\Attribute\Security;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The refund a return of the given pieces would make, for the window of the return in the panel: the API counts it,
 * the panel shows it. The checks run like those of a return: the token (401), seeing orders (403, before the body),
 * the body (400, 415, 422), registering returns (403), the order (404), its status (409). A POST, since the body
 * holds the pieces; nothing is changed. Every response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class ReturnQuoteController
{
    use HandleTrait;

    public function __construct(
        #[Autowire(service: 'query.bus')] MessageBusInterface $queryBus,
        private readonly AuthorizationCheckerInterface $authorization,
    ) {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/orders/{orderId}/return-quote', name: 'ordering_backoffice_return_quote', requirements: ['orderId' => BackofficeOrderController::UUID], methods: ['POST'])]
    #[Security(name: 'backoffice')]
    #[OA\Post(
        operationId: 'quoteOrderReturn',
        summary: 'Quote the refund of a return',
        description: 'The refund a return of the given pieces (`lines`, null for the whole order) would make, counted as the return '
            .'counts it: the value of the returned pieces after the discounts, half up per line, and the cost of the delivery only '
            .'when every piece comes back. Nothing is changed; the return counts it again. Requires the `orders.view` '
            .'and the `orders.return` permission.',
        tags: ['Ordering'],
        parameters: [
            new OA\Parameter(name: 'orderId', in: 'path', required: true, description: 'Order id (UUID).', schema: new OA\Schema(type: 'string', format: 'uuid')),
        ],
        requestBody: new OA\RequestBody(required: true, content: new OA\JsonContent(ref: new Model(type: ReturnQuoteRequest::class))),
        responses: [
            new OA\Response(response: 200, description: 'The refund of the return.', content: new OA\JsonContent(ref: '#/components/schemas/ReturnQuote')),
            new ProblemResponse(400, ProblemResponse::INVALID_JSON),
            new ProblemResponse(401, ProblemResponse::INVALID_TOKEN),
            new ProblemResponse(403, 'The staff member lacks the `orders.view` or the `orders.return` permission (problem details).'),
            new ProblemResponse(404, 'No such order, or the id is not a UUID (problem details).'),
            new ProblemResponse(409, 'The status of the order allows no return (problem details with a stable `type`, see `BackofficeOrderConflictProblem`).', 'BackofficeOrderConflictProblem'),
            new ProblemResponse(415, ProblemResponse::NOT_JSON),
            new ProblemResponse(422, 'The key is missing, or the pieces are of a wrong shape, not of the order, over its quantities or none at all (problem details with Polish `violations` at `lines`, `lines[i].variantId` or `lines[i].quantity`).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    #[IsGranted(PermissionCatalog::ORDERS_VIEW)]
    public function __invoke(
        string $orderId,
        #[RequiredKeysBody]
        ReturnQuoteRequest $quote,
    ): JsonResponse {
        if (!$this->authorization->isGranted(BackofficeOrderAttributes::CHANGE_ORDER_STATUS, StaffTransition::Return)) {
            throw new AccessDeniedException();
        }

        try {
            $refund = $this->handle(new QuoteReturn($orderId, $quote->lines()));
        } catch (InvalidReturnQuantities $refused) {
            throw ReturnLinesInput::unprocessable($quote, $refused);
        }
        \assert($refund instanceof ReturnQuote);

        return new JsonResponse([
            'amount' => $refund->amount,
            'currency' => $refund->currency,
            'dueAt' => $refund->dueAt->setTimezone(new \DateTimeZone('UTC'))->format(\DATE_ATOM),
            'customerNotified' => $refund->customerNotified,
        ]);
    }
}
