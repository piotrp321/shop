<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\OrderAccess;
use App\Ordering\Application\Query\GetCustomerOrder;
use App\Ordering\Application\View\CustomerOrderView;
use App\Ordering\Domain\OrderNotFound;
use App\Shared\UI\Http\ProblemResponse;
use OpenApi\Attributes as OA;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A guest reads the order by its access token (header `Order-Access-Token`), without a token of a session: the page of
 * the order status that the link of the confirmation page and of the e-mails opens. The body is the one of the order of
 * a customer (CustomerOrder). Without the header, with another token or for an order of a customer the order is not
 * found. Every response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class GuestOrderStatusController
{
    use HandleTrait;

    private const string ACCESS_TOKEN = 'Order-Access-Token';

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/orders/{orderId}', name: 'ordering_guest_get', methods: ['GET'])]
    #[OA\Get(
        operationId: 'getGuestOrder',
        summary: 'An order of a guest',
        description: 'The order with its lines, totals, address, shipment and the moments of its statuses, as `getCustomerOrder` gives the '
            .'order of a customer. The access token of the order is the only key: it stays valid as long as the order exists, also once its '
            .'personal data were removed (the address is then empty), until staff correct the e-mail address of the paid order, which '
            .'replaces it (the new link goes to the corrected address). No history of changes, notes, data of staff or refunds.',
        tags: ['Ordering'],
        parameters: [
            new OA\Parameter(name: 'orderId', in: 'path', required: true, description: 'Id of the order.', schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'Order-Access-Token', in: 'header', required: true, description: 'The `accessToken` of the placed order.', schema: new OA\Schema(type: 'string')),
        ],
        responses: [
            new OA\Response(response: 200, description: 'The order.', content: new OA\JsonContent(ref: '#/components/schemas/CustomerOrder')),
            new ProblemResponse(401, 'An access token of a session was sent and is invalid (problem details, `WWW-Authenticate: Bearer`). None is needed.'),
            new ProblemResponse(404, 'No such order for this token: unknown, an id that is no UUID, a missing or wrong `Order-Access-Token`, or an order of a customer (problem details, one text for all).'),
            new ProblemResponse(503, ProblemResponse::ISSUER_UNAVAILABLE),
        ],
    )]
    public function __invoke(Request $request, string $orderId): JsonResponse
    {
        $token = (string) $request->headers->get(self::ACCESS_TOKEN);
        if ('' === $token) {
            throw new OrderNotFound();
        }
        /** @var CustomerOrderView|null $order */
        $order = $this->handle(new GetCustomerOrder($orderId, OrderAccess::guest($token)));
        if (null === $order) {
            throw new OrderNotFound();
        }

        return new JsonResponse(CustomerOrderJson::order($order));
    }
}
