<?php

declare(strict_types=1);

namespace App\Tests\Unit\Ordering;

use App\Ordering\Application\Port\SalesHours;
use App\Ordering\Application\Port\SalesTotals;
use App\Ordering\Domain\OrderId;
use App\Ordering\Domain\OrderReturnId;

/**
 * The hourly sales in memory: the added orders and refunds are kept by id (their values are computed by SQL from the
 * stored order, DbalSalesHoursTest); the totals sum the sales recorded for the hours of a period.
 */
final class InMemorySalesHours implements SalesHours
{
    /** @var list<string> the ids of the added orders, in order */
    public array $added = [];

    /** @var list<array{orderId: string, returnId: ?string}> the added refunds, in order */
    public array $refunds = [];

    /** @var list<array{paidAt: \DateTimeImmutable, gross: int}> the sales the totals sum */
    private array $sales = [];

    public function add(OrderId $orderId): void
    {
        $this->added[] = $orderId->toString();
    }

    public function addRefund(OrderId $orderId, ?OrderReturnId $returnId): void
    {
        $this->refunds[] = ['orderId' => $orderId->toString(), 'returnId' => $returnId?->toString()];
    }

    /**
     * A paid order of $gross at $paidAt, as the totals see it.
     */
    public function record(\DateTimeImmutable $paidAt, int $gross): void
    {
        $this->sales[] = ['paidAt' => $paidAt, 'gross' => $gross];
    }

    public function totals(\DateTimeImmutable $from, \DateTimeImmutable $to): SalesTotals
    {
        $count = 0;
        $gross = 0;
        foreach ($this->sales as $addition) {
            $hour = intdiv($addition['paidAt']->getTimestamp(), 3600) * 3600;
            if ($hour >= $from->getTimestamp() && $hour < $to->getTimestamp()) {
                ++$count;
                $gross += $addition['gross'];
            }
        }

        return new SalesTotals($count, $gross);
    }
}
