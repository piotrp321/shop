<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\OrderAccess;
use App\Ordering\Application\Query\GetCustomerOrder;
use App\Ordering\Application\View\CustomerOrderView;
use App\Ordering\Domain\OrderNotFound;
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
