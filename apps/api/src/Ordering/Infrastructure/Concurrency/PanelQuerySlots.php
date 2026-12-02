<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Concurrency;

use App\Ordering\Application\Query\BackofficeListBusy;
use App\Shared\Infrastructure\Concurrency\ExecutionSlots;
use App\Shared\Infrastructure\Concurrency\NoFreeSlot;
use Psr\Log\LoggerInterface;

/**
 * The panel places of the pod (docs/features/overload-protection/spec.md, R4, R5): a query of an expensive list runs in
 * one of them, without waiting. Without a free place the query does not run, the list is {@see BackofficeListBusy} (503
 * with `Retry-After`) and the refusal is the event `panel_query_refused` of the log.
 */
final readonly class PanelQuerySlots
{
    public function __construct(private ExecutionSlots $slots, private LoggerInterface $logger)
    {
    }

    /**
     * @template T
     *
     * @param string        $list  the list of the panel, for the event: `orders` or `customers`
     * @param \Closure(): T $query
     *
     * @return T
     *
     * @throws BackofficeListBusy
     */
    public function run(string $list, \Closure $query): mixed
    {
        try {
            return $this->slots->run($query);
        } catch (NoFreeSlot $refusal) {
            $this->logger->warning('panel_query_refused', ['event' => 'panel_query_refused', 'list' => $list, 'cause' => 'no_slot']);

            throw new BackofficeListBusy($refusal);
        }
    }
}
