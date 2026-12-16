<?php

declare(strict_types=1);

namespace App\Ordering\Application\Port;

/**
 * The emails an order gets, each at most once (NotificationSender). The values are those of
 * ordering_order_notification.kind; ReturnReceived is sent once per return, in ordering_order_return_notification, and
 * AccessLink once per correction of the address of a guest order, in ordering_order_access_link_notification.
 */
enum NotificationKind: string
{
    case Confirmation = 'confirmation';
    case PaymentReceived = 'payment_received';
    case Cancelled = 'cancelled';
    case Shipped = 'shipped';
    case ReturnReceived = 'return_received';
    case RequestReceived = 'request_received';
    case RequestRejected = 'request_rejected';
    case AccessLink = 'access_link';
}
