<?php

declare(strict_types=1);

namespace App\Ordering\Application\Command;

use App\Ordering\Application\Audit\OrderingAudit;
use App\Ordering\Application\Event\IntegrationEvents;
use App\Ordering\Application\Port\Clock;
use App\Ordering\Application\Port\CustomerSummaries;
use App\Ordering\Application\Port\OrderDeliveryQuotes;
use App\Ordering\Application\View\BackofficeOrderView;
use App\Ordering\Domain\BillingDetails;
use App\Ordering\Domain\Contact;
use App\Ordering\Domain\EmailAddress;
use App\Ordering\Domain\InvalidBillingDetails;
use App\Ordering\Domain\InvalidOrderDetails;
use App\Ordering\Domain\InvalidOrderInput;
use App\Ordering\Domain\Order;
use App\Ordering\Domain\OrderDetailsNotChangeable;
use App\Ordering\Domain\OrderModifiedConcurrently;
use App\Ordering\Domain\OrderNotFound;
use App\Ordering\Domain\OrderPickupPoint;
use App\Ordering\Domain\OrderRepository;
use App\Ordering\Domain\ShippingAddress;
use App\Ordering\Domain\StaffActor;
use App\Ordering\Domain\UuidFormat;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use App\Shared\Domain\Event\DomainEventPublisher;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Corrects the details of an order before the shipment (docs/features/order-edit/spec.md) in the transaction of
 * command.bus: the lock of the order and the version the staff member saw (StaffOrderLock, so the correction and the
 * shipment exclude each other, E5), whether the order still takes a correction (409), the fields against the kind of
 * its delivery (422 at the field), the domain, the save. The contact of the customer's newest order is the customer's
 * in the panel, so it changes with it (E8). A new address of a paid guest order replaces its access token and sends the
 * new link there through the outbox (E10). The audit entry takes the changed fields of the entry of the history of the
 * details. Corrected details equal to the stored ones change nothing.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class ChangeOrderDetailsHandler
{
    private const array ADDRESS = ['street', 'postalCode', 'city'];

    public function __construct(
        private OrderRepository $orders,
        private OrderDeliveryQuotes $deliveries,
        private CustomerSummaries $customers,
        private Clock $clock,
        private DomainEventPublisher $events,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @throws OrderNotFound             also for an id that is no UUID
     * @throws OrderModifiedConcurrently the version is not the stored one
     * @throws OrderDetailsNotChangeable
     * @throws InvalidOrderDetails       the details do not fit the kind of the delivery, or the point is unknown
     * @throws InvalidOrderInput         a field breaks the rules of its value object
     * @throws InvalidBillingDetails
     */
    public function __invoke(ChangeOrderDetails $command): BackofficeOrderView
    {
        $order = StaffOrderLock::lock($this->orders, $command->orderId, $command->expectedVersion);
        $order->assertDetailsChangeable();

        $contact = Contact::of(EmailAddress::fromString($command->email), $command->fullName, $command->phone);
        $changed = $order->changeDetails(
            StaffActor::of($command->staffId, $command->staffUsername),
            $contact,
            $this->address($order, $command),
            $this->pickupPoint($order, $command->pickupPointId),
            null === $command->billingDetails ? null : BillingDetails::of(...$command->billingDetails),
            $this->clock->now(),
        );
        if (!$changed) {
            $this->audit->noChange();
        } else {
            $this->orders->save($order);
            $this->audit->record($this->auditChange($order));
            $customerId = $order->owner()->customerId();
            if (null !== $customerId) {
                $this->customers->changeContact($customerId, $order->id(), $order->contact());
            }
            $events = IntegrationEvents::translate($order->releaseEvents());
            if ([] !== $events) {
                $this->events->publish(...$events);
            }
        }

        return BackofficeOrderView::of($this->orders->get($order->id()), $this->clock->now());
    }

    private function auditChange(Order $order): AuditChange
    {
        $history = $order->detailsHistory();
        $last = end($history);
        // changeDetails() appended the entry of this change.
        false !== $last || throw new \LogicException('A changed order has an entry of its details history.');
        $changes = $last->changes();

        return AuditChange::updated(
            OrderingAudit::order(),
            $order->id()->toString(),
            $order->number()->toString(),
            array_map(static fn (array $change): ?string => $change[0], $changes),
            array_map(static fn (array $change): ?string => $change[1], $changes),
        );
    }

    /**
     * @throws InvalidOrderDetails
     * @throws InvalidOrderInput
     */
    private function address(Order $order, ChangeOrderDetails $command): ?ShippingAddress
    {
        $values = ['street' => $command->street, 'postalCode' => $command->postalCode, 'city' => $command->city];
        foreach (self::ADDRESS as $field) {
            if ($order->goesToPickupPoint() && null !== $values[$field]) {
                throw InvalidOrderDetails::addressWithPickupPoint($field);
            }
            if (!$order->goesToPickupPoint() && null === $values[$field]) {
                throw InvalidOrderDetails::addressMissing($field);
            }
        }
        if (null === $command->street || null === $command->postalCode || null === $command->city) {
            return null;
        }

        return ShippingAddress::inPoland($command->street, $command->postalCode, $command->city);
    }

    /**
     * @throws InvalidOrderDetails
     */
    private function pickupPoint(Order $order, ?string $pointId): ?OrderPickupPoint
    {
        if (null === $pointId) {
            return null;
        }
        if (!$order->goesToPickupPoint()) {
            throw InvalidOrderDetails::pickupPointOfCourierOrder();
        }
        try {
            $id = UuidFormat::normalise($pointId, 'The id of a pickup point');
        } catch (\InvalidArgumentException) {
            throw InvalidOrderDetails::pickupPoint();
        }
        $point = $this->deliveries->pickupPoint($id) ?? throw InvalidOrderDetails::pickupPoint();

        return OrderPickupPoint::of($point['code'], $point['name'], $point['street'], $point['postalCode'], $point['city'], $point['openingHours']);
    }
}
