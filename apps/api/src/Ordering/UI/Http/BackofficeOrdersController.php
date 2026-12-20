<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Query\BackofficeOrderList;
use App\Ordering\Application\Query\BackofficeOrderSort;
use App\Ordering\Application\Query\InvalidBackofficeOrderCursor;
use App\Ordering\Application\Query\ListBackofficeOrders;
use App\Ordering\Domain\OrderStatus;
use App\Ordering\Domain\PaymentState;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Validator\ConstraintViolation;
use Symfony\Component\Validator\ConstraintViolationList;
use Symfony\Component\Validator\Exception\ValidationFailedException;

/**
 * The order list of the panel. Every response is `private, no-store` (PrivateResponseCacheSubscriber).
 */
final class BackofficeOrdersController
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    #[Route('/api/v1/admin/orders', name: 'ordering_backoffice_orders', methods: ['GET'])]
    #[IsGranted(PermissionCatalog::ORDERS_VIEW)]
    public function __invoke(#[MapQueryString(validationFailedStatusCode: Response::HTTP_BAD_REQUEST)] BackofficeOrderListQuery $query = new BackofficeOrderListQuery()): JsonResponse
    {
        $status = null === $query->status ? null : OrderStatus::from($query->status);
        // The validation has accepted only texts here.
        $q = \is_string($query->q) ? $query->q : null;
        $placedFrom = \is_string($query->placedFrom) ? $query->placedFrom : null;
        $placedTo = \is_string($query->placedTo) ? $query->placedTo : null;
        $customerId = \is_string($query->customerId) ? $query->customerId : null;
        $sort = \is_string($query->sort) ? BackofficeOrderSort::from($query->sort) : null;
        $payment = \is_string($query->payment) ? PaymentState::from($query->payment) : null;
        // The ids are stored lowercase; an uppercase one is the same method.
        $deliveryMethodId = null === $query->deliveryMethodId ? null : strtolower($query->deliveryMethodId);

        try {
            /** @var BackofficeOrderList $list */
            $list = $this->handle(new ListBackofficeOrders($status, null !== $query->refund, $q, $query->after, $query->perPage, $sort, $placedFrom, $placedTo, 'overdue' === $query->refund, $customerId, $payment, $deliveryMethodId));
        } catch (InvalidBackofficeOrderCursor) {
            // A cursor nobody issued (for this sort) is a bad parameter, a 400.
            throw new ValidationFailedException($query, new ConstraintViolationList([new ConstraintViolation(BackofficeOrderListQuery::BAD_CURSOR, null, [], $query, 'after', $query->after)]));
        }

        return new JsonResponse(BackofficeOrderJson::list($list));
    }
}
