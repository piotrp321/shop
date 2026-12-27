<?php

declare(strict_types=1);

namespace App\DemoTraffic;

use App\Inventory\Application\Command\ReceiveStock;
use App\Inventory\Application\Query\GetPickingPlan;
use App\Inventory\Application\Query\PickingPlanLine;
use App\Ordering\Application\Command\AcceptReturnRequest;
use App\Ordering\Application\Command\ChangeOrderStatus;
use App\Ordering\Application\Command\CompleteRefund;
use App\Ordering\Application\Command\RejectReturnRequest;
use App\Ordering\Application\Command\RestockReturn;
use App\Ordering\Application\Command\ReturnLine;
use App\Ordering\Application\Command\SubmitReturnRequest;
use App\Ordering\Application\Command\SubmittedReturnRequest;
use App\Ordering\Application\OrderAccess;
use App\Ordering\Application\Port\DemoOrderFlag;
use App\Ordering\Application\Port\PickedQuantity;
use App\Ordering\Domain\StaffTransition;
use App\Payment\Application\Command\CompletePaymentRefund;
use App\PaymentSimulator\DecideTransaction;
use App\PaymentSimulator\Provider;
use App\Review\Application\Command\ModerateReview;
use App\Review\Application\Command\WriteReview;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

/**
 * The steps after the order, due by Schedule (docs/features/demo-traffic/spec.md, W3–W6): the buyer pays, the staff
 * ships, delivers, decides the requests, refunds and restocks, the customer asks to return and rates, the warehouse
 * receives goods. Every step is the command of the panel or the store, with the version the read saw; a step someone
 * else took first is refused by the command and counted.
 */
final readonly class Desk
{
    private const array WITHDRAWAL_REASONS = ['changed_mind', 'wrong_size', 'not_as_expected', 'other'];
    private const array COMPLAINT_REASONS = ['damaged', 'defective', 'not_as_described', 'wrong_item'];
    /** Shares of the ratings 5 to 1 (the ones of the generator). */
    private const array RATINGS = [5 => 0.55, 4 => 0.25, 3 => 0.10, 2 => 0.06, 1 => 0.04];
    private const int LOW_STOCK = 2;
    /** The notes of a cancellation by the staff, which requires one (the notes of the generator). */
    private const array CANCELLATION_NOTES = [
        'Brak towaru w magazynie.',
        'Anulowano na prośbę klienta.',
        'Nie udało się skontaktować z klientem.',
        'Klient zmienił zdanie przed wysyłką.',
    ];

    public function __construct(
        private Buses $buses,
        private Schedule $schedule,
        private Market $market,
        private Attempts $attempts,
        private DemoOrderFlag $demoFlag,
        private Connection $connection,
    ) {
    }

    public function run(\DateTimeImmutable $now, \DateTimeImmutable $history, int $limit, Tally $tally): void
    {
        foreach ($this->schedule->payments($now, $limit) as $payment) {
            $this->attempts->run($tally, 'pay', fn () => $this->buses->command(
                new DecideTransaction($payment['transaction_id'], Provider::from($payment['provider']), true),
            ));
        }

        $staff = $this->market->staff();
        if ([] === $staff) {
            return;
        }
        $member = static fn (): array => $staff[array_rand($staff)];

        foreach ($this->schedule->shipments($now, $limit) as $order) {
            $by = $member();
            if ($order['cancel']) {
                $this->attempts->run($tally, 'cancel', fn () => $this->buses->command(
                    new ChangeOrderStatus($order['id'], StaffTransition::Cancel, (int) $order['version'], self::CANCELLATION_NOTES[crc32($order['id']) % \count(self::CANCELLATION_NOTES)], $by['staff_id'], $by['staff_username']),
                ));
                continue;
            }
            $this->attempts->run($tally, 'ship', fn () => $this->buses->command(new ChangeOrderStatus(
                $order['id'], StaffTransition::Ship, (int) $order['version'], null, $by['staff_id'], $by['staff_username'],
                strtoupper(substr(str_replace('-', '', Uuid::v4()->toRfc4122()), 0, 14)),
                $this->picking($order['id']),
            )));
        }

        foreach ($this->schedule->deliveries($now, $limit) as $order) {
            $by = $member();
            $this->attempts->run($tally, 'deliver', fn () => $this->buses->command(
                new ChangeOrderStatus($order['id'], StaffTransition::Deliver, (int) $order['version'], null, $by['staff_id'], $by['staff_username']),
            ));
        }

        foreach ($this->schedule->returnRequests($now, $limit) as $order) {
            $this->attempts->run($tally, 'request', fn () => $this->submitRequest($order, $history));
        }

        foreach ($this->schedule->requestDecisions($now, $limit) as $request) {
            $by = $member();
            $this->attempts->run($tally, $request['reject'] ? 'reject' : 'accept', fn () => $this->buses->command($request['reject']
                ? new RejectReturnRequest($request['id'], (int) $request['version'], $this->market->rejectionReason($request['kind'], $history), $by['staff_id'], $by['staff_username'])
                : new AcceptReturnRequest($request['id'], (int) $request['version'], 'Zwrot przyjęty.', null, $by['staff_id'], $by['staff_username'])));
        }

        foreach ($this->schedule->returnRefunds($now, $limit) as $return) {
            $by = $member();
            $this->attempts->run($tally, 'refund', fn () => $this->buses->command(
                new CompleteRefund($return['order_id'], (int) $return['version'], null, $by['staff_id'], $by['staff_username'], $return['return_id']),
            ));
        }

        $warehouse = $this->market->mainWarehouse() ?? '';
        foreach ('' === $warehouse ? [] : $this->schedule->restocks($now, $limit) as $return) {
            $by = $member();
            /** @var list<array{variantId: string, quantity: int}> $lines */
            $lines = json_decode($return['lines'], true, 512, \JSON_THROW_ON_ERROR);
            $this->attempts->run($tally, 'restock', fn () => $this->buses->command(new RestockReturn(
                $return['order_id'], $return['return_id'], (int) $return['version'], $warehouse,
                array_map(static fn (array $line): ReturnLine => new ReturnLine($line['variantId'], $line['quantity']), $lines),
                null, $by['staff_id'], $by['staff_username'],
            )));
        }

        foreach ($this->schedule->cancellationRefunds($now, $limit) as $order) {
            $by = $member();
            $this->attempts->run($tally, 'refund', fn () => $this->buses->command(
                new CompleteRefund($order['id'], (int) $order['version'], null, $by['staff_id'], $by['staff_username']),
            ));
        }

        foreach ($this->schedule->paymentRefunds($now, $limit) as $payment) {
            $by = $member();
            $this->attempts->run($tally, 'payment-refund', fn () => $this->buses->command(
                new CompletePaymentRefund($payment['id'], null, $by['staff_id'], $by['staff_username']),
            ));
        }

        foreach ($this->schedule->reviews($now, $limit) as $pair) {
            $rating = self::rating((float) $pair['pick']);
            $this->attempts->run($tally, 'review', fn () => $this->buses->command(new WriteReview(
                $pair['product_id'], $pair['customer_id'], self::authorName($pair['full_name']), $rating, $this->market->reviewBody($rating, $history),
            )));
        }

        foreach ($this->schedule->moderations($now, $limit) as $review) {
            $by = $member();
            $this->attempts->run($tally, 'moderate', fn () => $this->buses->command(
                new ModerateReview($review['id'], (int) $review['version'], (bool) $review['approve'], $by['staff_id']),
            ));
        }
    }

    /**
     * Goods for the variants the buyers wanted, bought or refused, whose stock is at most the threshold (W5): a delivery
     * of 20 to 60 pieces into the first warehouse, once an hour at most for a variant (the receipt key).
     *
     * @param list<string> $variantIds
     */
    public function restock(array $variantIds, \DateTimeImmutable $now, Tally $tally): void
    {
        $warehouse = $this->market->mainWarehouse();
        $staff = $this->market->staff();
        if (null === $warehouse || [] === $staff) {
            return;
        }
        foreach ($this->market->lowStock($variantIds, self::LOW_STOCK) as $variantId) {
            $by = $staff[array_rand($staff)];
            $this->attempts->run($tally, 'receive', fn () => $this->buses->command(ReceiveStock::byStaff(
                $variantId, $warehouse, random_int(20, 60), 'demo-traffic:'.$variantId.':'.$now->format('YmdH'), null, $by['staff_id'], $by['staff_username'],
            )));
        }
    }

    /**
     * @param array{id: string, owner_type: string, customer_id: ?string, access_token: ?string, complaint: bool, partial: bool, pick: float} $order
     */
    private function submitRequest(array $order, \DateTimeImmutable $history): void
    {
        $reasons = $order['complaint'] ? self::COMPLAINT_REASONS : self::WITHDRAWAL_REASONS;
        $reason = $reasons[(int) floor((float) $order['pick'] * \count($reasons))];
        /** @var list<array{variant_id: string, quantity: int}> $lines */
        $lines = $this->connection->fetchAllAssociative('SELECT variant_id, quantity FROM ordering_order_line WHERE order_id = ? ORDER BY position', [$order['id']]);
        if ([] === $lines) {
            throw new Skipped('An order without lines.');
        }
        $returned = $order['partial'] ? [new ReturnLine($lines[0]['variant_id'], 1)] : array_map(static fn (array $line): ReturnLine => new ReturnLine($line['variant_id'], (int) $line['quantity']), $lines);

        // The request and its flag commit together: a run stopped between them would leave a request no step reads.
        $this->connection->transactional(function () use ($order, $reason, $returned, $history): void {
            /** @var SubmittedReturnRequest $submitted */
            $submitted = $this->buses->command(new SubmitReturnRequest(
                $order['id'],
                'guest' === $order['owner_type'] ? OrderAccess::guest((string) $order['access_token']) : OrderAccess::customer((string) $order['customer_id']),
                'demo-traffic:'.$order['id'],
                $order['complaint'] ? 'complaint' : 'withdrawal',
                $reason,
                $this->market->requestDescription($reason, $history),
                $returned,
            ));
            $this->demoFlag->markReturnRequest($submitted->request->id);
        });
    }

    /**
     * The plan of the panel: the reserved units from the warehouses in their order.
     *
     * @return list<PickedQuantity>
     */
    private function picking(string $orderId): array
    {
        /** @var list<PickingPlanLine> $plan */
        $plan = $this->buses->query(new GetPickingPlan($orderId));
        $picking = [];
        foreach ($plan as $line) {
            foreach ($line->warehouses as $part) {
                $picking[] = new PickedQuantity($line->variantId, $part->warehouse->id, $part->quantity);
            }
        }

        return $picking;
    }

    private static function rating(float $pick): int
    {
        foreach (self::RATINGS as $rating => $share) {
            $pick -= $share;
            if ($pick < 0) {
                return $rating;
            }
        }

        return 1;
    }

    /**
     * "Jan K." from "Jan Kowalski", the way the store shows the authors.
     */
    private static function authorName(string $fullName): string
    {
        $parts = preg_split('/\s+/u', trim($fullName)) ?: [];
        $first = $parts[0] ?? $fullName;
        $last = $parts[\count($parts) - 1] ?? '';

        return \count($parts) > 1 ? $first.' '.mb_substr($last, 0, 1).'.' : $first;
    }
}
