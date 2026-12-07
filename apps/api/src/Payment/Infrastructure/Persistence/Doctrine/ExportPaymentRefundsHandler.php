<?php

declare(strict_types=1);

namespace App\Payment\Infrastructure\Persistence\Doctrine;

use App\Payment\Application\Query\ExportPaymentRefunds;
use App\Payment\Application\Query\InvalidPaymentRefundCursor;
use App\Payment\Application\Query\PaymentRefundCursor;
use App\Payment\Application\Query\PaymentRefundExportPage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The refunds of one state in the order of its list (DbalPaymentRefunds): the moment the refund became required for the
 * pending ones, the moment of completion for the completed ones. Both are set once, so a refund keeps its place while the
 * export runs and is exported at most once (E4); a pending refund completed meanwhile leaves the pending list. Only the
 * refunds required at or before the start of the job; one more than the limit is read to tell the end. Nothing is counted.
 */
#[AsMessageHandler(bus: 'query.bus')]
final readonly class ExportPaymentRefundsHandler
{
    public function __construct(private DbalPaymentRefunds $refunds)
    {
    }

    /**
     * @throws InvalidPaymentRefundCursor a cursor that is not of this export
     */
    public function __invoke(ExportPaymentRefunds $query): PaymentRefundExportPage
    {
        $state = $query->state;
        $text = $query->cursor['after'] ?? null;
        $after = match (true) {
            null === $query->cursor || [] === $query->cursor => null,
            \is_string($text) => PaymentRefundCursor::decode($text, $state),
            default => throw new InvalidPaymentRefundCursor(),
        };

        $refunds = $this->refunds->read($state, $after, $query->startedAt, $query->limit + 1);
        $ended = \count($refunds) <= $query->limit;
        $refunds = \array_slice($refunds, 0, $query->limit);
        $last = array_last($refunds);
        $cursor = null === $last ? ($query->cursor ?? []) : ['after' => DbalPaymentRefunds::cursorAfter($last, $state)->encode()];

        return new PaymentRefundExportPage($refunds, $cursor, $ended);
    }
}
