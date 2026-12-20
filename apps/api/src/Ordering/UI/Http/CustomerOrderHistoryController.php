<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Customer\Application\Security\AuthenticatedCustomer;
use App\Ordering\Application\OrderAccess;
use App\Ordering\Application\Query\CustomerOrderList;
use App\Ordering\Application\Query\GetCustomerOrder;
use App\Ordering\Application\Query\InvalidBackofficeOrderCursor;
use App\Ordering\Application\Query\ListCustomerOrders;
use App\Ordering\Application\View\CustomerOrderView;
use App\Ordering\Domain\OrderNotFound;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The order history of the customer of the token (`sub` of the `shop` realm): the list and the detail of their own
 * orders. Every response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class CustomerOrderHistoryController
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/me/orders', name: 'ordering_customer_list', methods: ['GET'])]
    public function list(
        #[CurrentUser] AuthenticatedCustomer $customer,
        #[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] CustomerOrderListQuery $query = new CustomerOrderListQuery(),
    ): JsonResponse {
        try {
            /** @var CustomerOrderList $list */
            $list = $this->handle(new ListCustomerOrders($customer->id(), $query->after, $query->perPage));
        } catch (InvalidBackofficeOrderCursor) {
            // A cursor nobody issued is a bad parameter, a 400.
            throw new ValidationFailedException($query, new ConstraintViolationList([new ConstraintViolation(BackofficeOrderListQuery::BAD_CURSOR, null, [], $query, 'after', $query->after)]));
        }

        return new JsonResponse(CustomerOrderJson::list($list));
    }

    #[Route('/api/v1/me/orders/{orderId}', name: 'ordering_customer_get', methods: ['GET'])]
    public function detail(string $orderId, #[CurrentUser] AuthenticatedCustomer $customer): JsonResponse
    {
        /** @var CustomerOrderView|null $order */
        $order = $this->handle(new GetCustomerOrder($orderId, OrderAccess::customer($customer->id())));
        if (null === $order) {
            throw new OrderNotFound();
        }

        return new JsonResponse(CustomerOrderJson::order($order));
    }
}
