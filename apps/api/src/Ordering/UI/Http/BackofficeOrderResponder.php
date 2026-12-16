<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\Application\Port\CatalogImage;
use App\Ordering\Application\Query\GetOrderLineImages;
use App\Ordering\Application\Query\ListOrderNotes;
use App\Ordering\Application\Query\ListOrderReturnRequests;
use App\Ordering\Application\View\BackofficeOrderTimeline;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Ordering\Application\View\OrderLineView;
use App\Ordering\Application\View\OrderNoteView;
use App\Ordering\Application\View\ReturnRequestView;
use App\Ordering\Domain\StaffTransition;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * The answer of the detail, the status change and the refund completion: the order with what the staff member of the
 * token may do with it now. The transitions are the ones the status allows (statusTransitions) that OrderVoter grants,
 * the refund may be completed when it is to do and the staff member has finance.refunds.manage, the tracking number may
 * be changed while the order is shipped or delivered and the staff member has orders.fulfil, the goods of a return may
 * be put back on the stock while they wait for it and the staff member has orders.restock, the details may be
 * corrected when OrderVoter grants it (orders.edit and an order before the shipment with its personal data). The timeline merges the history
 * with the internal notes of the order, read after the order (docs/features/admin-tools/spec.md, N5), as are
 * the return and complaint requests of the customer (docs/features/post-sale/spec.md), and the images of the lines
 * as Catalog has them now (none when Catalog fails, GetOrderLineImagesHandler).
 */
final readonly class BackofficeOrderResponder
{
    public function __construct(
        private AuthorizationCheckerInterface $authorization,
        #[Autowire(service: 'query.bus')] private MessageBusInterface $queryBus,
    ) {
    }

    public function respond(BackofficeOrderView $order, int $status = JsonResponse::HTTP_OK): JsonResponse
    {
        /** @var list<OrderNoteView> $notes */
        $notes = $this->queryBus->dispatch(new ListOrderNotes($order->orderId))->last(HandledStamp::class)?->getResult()
            ?? throw new \LogicException('ListOrderNotes was not handled.');
        /** @var list<ReturnRequestView> $requests */
        $requests = $this->queryBus->dispatch(new ListOrderReturnRequests($order->orderId, $order->number))->last(HandledStamp::class)?->getResult()
            ?? throw new \LogicException('ListOrderReturnRequests was not handled.');
        /** @var array<string, CatalogImage> $images */
        $images = $this->queryBus->dispatch(new GetOrderLineImages(array_map(static fn (OrderLineView $line): string => $line->variantId, $order->lines)))->last(HandledStamp::class)?->getResult()
            ?? throw new \LogicException('GetOrderLineImages was not handled.');
        $allowed = array_values(array_filter(
            $order->statusTransitions,
            fn (string $transition): bool => $this->authorization->isGranted(BackofficeOrderAttributes::CHANGE_ORDER_STATUS, StaffTransition::from($transition)),
        ));
        $canCompleteRefund = $order->hasPendingRefund()
            && $this->authorization->isGranted(PermissionCatalog::FINANCE_REFUNDS_MANAGE);

        $canChangeTrackingNumber = $order->trackingNumberChangeable
            && $this->authorization->isGranted(PermissionCatalog::ORDERS_FULFIL);

        $canRestockReturn = $order->hasPendingRestock()
            && $this->authorization->isGranted(PermissionCatalog::ORDERS_RESTOCK);

        $canEditDetails = $this->authorization->isGranted(BackofficeOrderAttributes::EDIT_ORDER_DETAILS, $order);

        return new JsonResponse(BackofficeOrderJson::order($order, BackofficeOrderTimeline::of($order->history, $notes, $order->returns, $order->detailsHistory), $allowed, $canCompleteRefund, $canChangeTrackingNumber, $canRestockReturn, $canEditDetails, $requests, $images), $status);
    }
}
