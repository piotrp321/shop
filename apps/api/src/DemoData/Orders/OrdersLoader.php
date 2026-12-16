<?php

declare(strict_types=1);

namespace App\DemoData\Orders;

use App\DemoData\Accounts\PersonDictionaries;
use App\DemoData\Catalog\Dictionaries;
use App\DemoData\Copy\CopyWriter;
use App\DemoData\Copy\Sql;
use App\DemoData\Profile\RunContext;
use Doctrine\DBAL\Connection;

/**
 * Step 5 of the generator: the orders with their lines, their history, the payments of the paid ones and the usages of
 * the historical codes, written with COPY part by part (no aggregates, no events, no scheduled messages, no e-mails:
 * nothing is in progress, P8). The products, variants and prices the lines hold are computed by the generators of the products
 * step (OrderGenerator), so the step reads no table of the catalog; the discount codes (FK of the usages) come from the promotions step.
 *
 * Tables written: ordering_order (with its payment state and its delivery), ordering_order_line (with the SKU), ordering_order_delivery_vat, ordering_order_status_change, payment_payment,
 * pricing_discount_code_usage, ordering_order_return (the returns, whole or of a part of the pieces, restocked or not),
 * ordering_return_request (the requests, numbered in their order). payment_payment also holds the payments marked for a
 * refund (OrderSpec::$refundPayments).
 */
final readonly class OrdersLoader
{
    private const array ORDER_COLUMNS = [
        'id', 'number', 'status', 'owner_type', 'customer_id', 'email', 'full_name', 'phone', 'street', 'postal_code', 'city', 'country', 'currency',
        'total_net', 'total_vat', 'total_gross', 'idempotency_key', 'request_fingerprint', 'placed_at', 'version', 'payment_deadline', 'access_token',
        'paid_at', 'payment_id', 'cancelled_at', 'cancellation_reason', 'shipped_at', 'delivered_at', 'returned_at', 'refund_amount', 'refund_due_at',
        'refund_completed_at', 'refund_completed_by_staff_id', 'refund_completed_by_username', 'refund_note', 'discount_code', 'discount_kind',
        'discount_value', 'discount_gross', 'pending_refund_amount', 'pending_refund_due_at', 'demo', 'payment_state',
        'delivery_method_id', 'delivery_method_name', 'delivery_tracking_url_template', 'delivery_gross', 'delivery_net', 'delivery_vat', 'tracking_number',
        'pickup_point', 'billing_details',
    ];
    private const array RETURN_COLUMNS = [
        'id', 'order_id', 'sequence', 'registered_at', 'staff_id', 'staff_username', 'note', 'lines', 'refund_amount', 'refund_due_at',
        'refund_completed_at', 'refund_completed_by_staff_id', 'refund_completed_by_username', 'request_id',
        'restocked_at', 'restocked_by_staff_id', 'restocked_by_username', 'restock_lines',
    ];
    private const array REQUEST_COLUMNS = [
        'id', 'order_id', 'sequence', 'kind', 'reason', 'description', 'demo', 'lines', 'submitted_at', 'idempotency_key', 'request_fingerprint',
        'status', 'decided_at', 'decided_by_staff_id', 'decided_by_username', 'rejection_reason', 'return_id', 'version',
    ];
    /** The note staff gives with a return (required): of the whole order at once, or of the pieces of a request. */
    private const string WHOLE_RETURN_NOTE = 'Zwrot całego zamówienia.';
    private const string RETURN_NOTE = 'Zwrot sztuk ze zgłoszenia.';
    private const array PAYMENT_COLUMNS = [
        'id', 'order_id', 'provider', 'amount', 'currency', 'status', 'provider_payment_id', 'redirect_url', 'idempotency_key', 'request_fingerprint', 'created_at',
        'completed_at', 'executed_at', 'refund_required_reason', 'refund_required_at', 'refund_completed_at', 'refund_completed_by_staff_id', 'refund_completed_by_username',
    ];
    private const array LINE_COLUMNS = [
        'id', 'order_id', 'position', 'variant_id', 'product_id', 'product_name', 'variant_label', 'quantity', 'unit_net', 'unit_vat', 'unit_gross',
        'vat_rate_bp', 'tax_class', 'line_net', 'line_vat', 'line_gross', 'discount_gross', 'promotion_id', 'promotion_name', 'promotion_percent_off',
        'promotion_amount_off', 'regular_unit_gross', 'sku',
    ];

    public function __construct(
        private Connection $connection,
        private CopyWriter $copy,
        private Dictionaries $dictionaries,
        private PersonDictionaries $people,
    ) {
    }

    /**
     * Writes the orders of the parts `worker`, `worker + workers`, …, each in a transaction of its own.
     *
     * @param \Closure(int, int, int): void|null $progress called after each part with the part, its orders and its lines
     *
     * @return array{parts: int, orders: int, lines: int}
     *
     * @throws \RuntimeException when an order finds no product it may take
     */
    public function load(RunContext $context, int $worker, int $workers, ?\Closure $progress = null): array
    {
        $generator = OrderGenerator::forRun($this->dictionaries, $this->people, $context, $this->deliveryMethodIds());
        $totals = ['parts' => 0, 'orders' => 0, 'lines' => 0];
        for ($part = $worker; $part < $generator->parts(); $part += $workers) {
            [$orders, $lines] = $this->connection->transactional(fn (): array => $this->loadPart($generator->part($part)));
            ++$totals['parts'];
            $totals['orders'] += $orders;
            $totals['lines'] += $lines;
            if (null !== $progress) {
                $progress($part, $orders, $lines);
            }
        }

        return $totals;
    }

    /**
     * The ids the shop has for its delivery methods (the panel filters the orders by them), by lower-case name: the ones
     * of `delivery:seed-demo`, which the generator runs before the orders. Empty without them (the generator takes ids of
     * the seed).
     *
     * @return array<string, string>
     */
    private function deliveryMethodIds(): array
    {
        $ids = [];
        foreach ($this->connection->fetchAllNumeric('SELECT lower(name), id FROM delivery_method') as [$name, $id]) {
            $ids[Sql::string($name)] = Sql::string($id);
        }

        return $ids;
    }

    /**
     * @param list<OrderSpec> $orders
     *
     * @return array{int, int} the orders and the lines written
     */
    private function loadPart(array $orders): array
    {
        $this->copy->relaxDurability();
        $written = $this->copy->copy('ordering_order', self::ORDER_COLUMNS, $this->orderRows($orders));
        $lines = $this->copy->copy('ordering_order_line', self::LINE_COLUMNS, $this->lineRows($orders));
        $this->copy->copy('ordering_order_delivery_vat', ['order_id', 'vat_rate_bp', 'gross', 'net', 'vat'], $this->deliveryShareRows($orders));
        $this->copy->copy(
            'ordering_order_status_change',
            ['order_id', 'position', 'from_status', 'to_status', 'occurred_at', 'actor_type', 'staff_id', 'staff_username', 'note'],
            $this->historyRows($orders),
        );
        $this->copy->copy(
            'payment_payment',
            self::PAYMENT_COLUMNS,
            $this->paymentRows($orders),
        );
        $this->copy->copy('pricing_discount_code_usage', ['id', 'code_id', 'order_id', 'used_at', 'released_at'], $this->usageRows($orders));
        $this->copy->copy('ordering_order_return', self::RETURN_COLUMNS, $this->returnRows($orders));
        $this->copy->copy('ordering_return_request', self::REQUEST_COLUMNS, $this->requestRows($orders));

        return [$written, $lines];
    }

    /**
     * @param list<OrderSpec> $orders
     *
     * @return \Generator<int, list<mixed>>
     */
    private function orderRows(array $orders): \Generator
    {
        foreach ($orders as $o) {
            // The refund of a cancellation stays on the order, the one of a return is the row of the return; the
            // summary of the refunds to make is the sum of the pending ones with the nearest term.
            $pending = [];
            if (null !== $o->refundAmount && null !== $o->refundDueAt && null === $o->refundCompletedAt) {
                $pending[] = [$o->refundAmount, $o->refundDueAt];
            }
            foreach ($o->returns as $return) {
                if (null === $return->refundCompletedAt) {
                    $pending[] = [$return->refundAmount, $return->refundDueAt];
                }
            }
            $d = $o->delivery;
            $toAddress = null === $d->pickupPoint;
            yield [
                $o->id, $o->number, $o->status, $o->ownerType, $o->customerId, $o->email, $o->fullName, $o->phone,
                // An order to a pickup point has no shipping address (CHECK ordering_order_destination_check).
                $toAddress ? $o->street : null, $toAddress ? $o->postalCode : null, $toAddress ? $o->city : null, 'PL', 'PLN',
                $o->totalNet, $o->totalVat, $o->totalGross, $o->idempotencyKey, $o->requestFingerprint, $o->placedAt, $o->version, $o->paymentDeadline, $o->accessToken,
                $o->paidAt, $o->paymentId, $o->cancelledAt, $o->cancellationReason, $o->shippedAt, $o->deliveredAt, $o->returnedAt,
                $o->refundAmount, $o->refundDueAt, $o->refundCompletedAt, $o->refundCompletedById, $o->refundCompletedByUsername, null === $o->refundCompletedAt ? null : StaffNotes::refund($o->id), $o->discountCode, $o->discountKind,
                $o->discountValue, $o->discountGross, [] === $pending ? null : array_sum(array_column($pending, 0)), [] === $pending ? null : min(array_column($pending, 1)),
                // Only the generator marks an order as demo; the retention of personal data leaves it alone (docs/features/demo-data/spec.md, "Flaga `demo`").
                true, $o->paymentState,
                $d->methodId, $d->methodName, $d->trackingUrlTemplate, $d->gross, $d->net, $d->vat, $d->trackingNumber,
                null === $d->pickupPoint ? null : json_encode($d->pickupPoint, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
                null === $d->billing ? null : json_encode($d->billing, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE),
            ];
        }
    }

    /**
     * The shares of the cost of the delivery by VAT rate (none for a free delivery).
     *
     * @param list<OrderSpec> $orders
     *
     * @return \Generator<int, list<mixed>>
     */
    private function deliveryShareRows(array $orders): \Generator
    {
        foreach ($orders as $order) {
            foreach ($order->delivery->shares as $share) {
                yield [$order->id, $share['rateBp'], $share['gross'], $share['net'], $share['vat']];
            }
        }
    }

    /**
     * @param list<OrderSpec> $orders
     *
     * @return \Generator<int, list<mixed>>
     */
    private function lineRows(array $orders): \Generator
    {
        foreach ($orders as $order) {
            foreach ($order->lines as $l) {
                yield [
                    $l->id, $order->id, $l->position, $l->variantId, $l->productId, $l->productName, $l->variantLabel, $l->quantity, $l->unitNet, $l->unitVat, $l->unitGross,
                    $l->vatRateBp, $l->taxClass, $l->lineNet, $l->lineVat, $l->lineGross, $l->discountGross, $l->promotionId, $l->promotionName, $l->promotionPercentOff,
                    $l->promotionAmountOff, $l->regularUnitGross, $l->sku,
                ];
            }
        }
    }

    /**
     * @param list<OrderSpec> $orders
     *
     * @return \Generator<int, list<mixed>>
     */
    private function historyRows(array $orders): \Generator
    {
        foreach ($orders as $order) {
            foreach ($order->history as $change) {
                yield [$order->id, $change->position, $change->from, $change->to, $change->occurredAt, $change->actorType, $change->staffId, $change->staffUsername,
                    'cancelled' === $change->to && 'staff' === $change->actorType ? StaffNotes::cancellation($order->id) : null];
            }
        }
    }

    /**
     * @param list<OrderSpec> $orders
     *
     * @return \Generator<int, list<mixed>>
     */
    private function paymentRows(array $orders): \Generator
    {
        foreach ($orders as $order) {
            $payment = $order->payment;
            foreach (null === $payment ? $order->refundPayments : [$payment, ...$order->refundPayments] as $p) {
                yield [
                    $p->id, $order->id, $p->provider, $p->amount, 'PLN', 'succeeded', null, null, $p->idempotencyKey, $p->requestFingerprint, $p->createdAt, $p->executedAt, $p->executedAt,
                    $p->refundRequiredReason, null === $p->refundRequiredReason ? null : $p->executedAt, $p->refundCompletedAt, $p->refundCompletedById, $p->refundCompletedByUsername,
                ];
            }
        }
    }

    /**
     * The requests, numbered in their order; demo, so the retention leaves its description alone. Its fingerprint is of
     * no submission (no customer has its key), only of its id.
     *
     * @param list<OrderSpec> $orders
     *
     * @return \Generator<int, list<mixed>>
     */
    private function requestRows(array $orders): \Generator
    {
        foreach ($orders as $o) {
            foreach ($o->requests as $i => $r) {
                yield [
                    $r->id, $o->id, $i + 1, $r->kind, $r->reason, $r->description, true, json_encode($r->lines, \JSON_THROW_ON_ERROR), $r->submittedAt,
                    $r->idempotencyKey, hash('sha256', 'demo:'.$r->id), $r->status, $r->decidedAt, $r->decidedById, $r->decidedByUsername,
                    $r->rejectionReason, $r->returnId, null === $r->decidedAt ? 1 : 2,
                ];
            }
        }
    }

    /**
     * @param list<OrderSpec> $orders
     *
     * @return \Generator<int, list<mixed>>
     */
    private function returnRows(array $orders): \Generator
    {
        foreach ($orders as $o) {
            foreach ($o->returns as $r) {
                yield [
                    $r->id, $o->id, $r->sequence, $r->registeredAt, $r->staffId, $r->staffUsername, $r->deliveryReturned && 1 === $r->sequence ? self::WHOLE_RETURN_NOTE : self::RETURN_NOTE,
                    json_encode($r->lines, \JSON_THROW_ON_ERROR), $r->refundAmount, $r->refundDueAt, $r->refundCompletedAt, $r->refundCompletedById, $r->refundCompletedByUsername,
                    $r->requestId, $r->restockedAt, $r->restockedById, $r->restockedByUsername, null === $r->restockLines ? null : json_encode($r->restockLines, \JSON_THROW_ON_ERROR),
                ];
            }
        }
    }

    /**
     * @param list<OrderSpec> $orders
     *
     * @return \Generator<int, list<mixed>>
     */
    private function usageRows(array $orders): \Generator
    {
        foreach ($orders as $order) {
            $usage = $order->codeUsage;
            if (null !== $usage) {
                yield [$usage->id, $usage->codeId, $order->id, $usage->usedAt, $usage->releasedAt];
            }
        }
    }
}
