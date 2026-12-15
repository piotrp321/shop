<?php

declare(strict_types=1);

namespace App\Payment\UI\Http\Export;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Payment\Application\Query\ExportPaymentRefunds;
use App\Payment\Application\Query\PaymentRefundExportPage;
use App\Payment\Application\Query\PaymentRefundState;
use App\Payment\Application\Query\PaymentRefundView;
use App\Payment\Domain\ProviderCode;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Shared\Infrastructure\Export\ExportSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The export of the refunds of payments (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): a row per refund of the
 * state of the list, read from the database in the order of the list ({@see ExportPaymentRefunds}); only the refunds
 * required at or before the start of the job (E4). No snapshot: every page is its own short read.
 *
 * @implements ExportSource<PaymentRefundExportQuery>
 */
final class PaymentRefundExportSource implements ExportSource
{
    use HandleTrait;

    /** The tabs of the list in the panel (apps/admin/src/views/PaymentRefundsView.vue). */
    private const array STATE_LABELS = ['pending' => 'Do wykonania', 'completed' => 'Wykonane'];
    /** The reasons of a refund in the panel (apps/admin/src/payment-refunds/format.ts). */
    private const array REASON_LABELS = [
        'order_cancelled' => 'Zapłacono po anulowaniu',
        'paid_after_deadline' => 'Zapłacono po terminie',
        'duplicate' => 'Podwójna płatność',
    ];

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function type(): string
    {
        return 'payment_refunds';
    }

    public function attribute(): string
    {
        return PermissionCatalog::FINANCE_REFUNDS_EXPORT;
    }

    public function fileName(): string
    {
        return 'zwroty-platnosci';
    }

    public function header(): array
    {
        return ['zamowienie', 'dostawca', 'kwota', 'waluta', 'powod', 'do_zwrotu_od', 'wykonany', 'id_zwrotu'];
    }

    public function filtersClass(): string
    {
        return PaymentRefundExportQuery::class;
    }

    public function check(object $filters): void
    {
        // The state is checked by the validation of the class; it names no record.
    }

    public function describe(object $filters): array
    {
        // The validation has accepted only one of the states.
        \assert(\is_string($filters->state));

        return ['Stan: '.(self::STATE_LABELS[$filters->state] ?? $filters->state)];
    }

    public function page(object $filters, ?array $cursor, \DateTimeImmutable $startedAt, int $limit): ExportPage
    {
        // The validation has accepted only one of the states.
        \assert(\is_string($filters->state));
        $page = $this->handle(new ExportPaymentRefunds(PaymentRefundState::from($filters->state), $startedAt, $cursor, $limit));
        \assert($page instanceof PaymentRefundExportPage);

        return new ExportPage(array_map(self::row(...), $page->items), $page->cursor, $page->ended);
    }

    public function close(array $cursor): void
    {
        // The cursor holds no snapshot.
    }

    /**
     * @return list<string|int|null>
     */
    private static function row(PaymentRefundView $refund): array
    {
        $completion = $refund->refund->completion;

        return [
            $refund->orderNumber,
            ProviderCode::tryFrom($refund->provider)?->displayName() ?? $refund->provider,
            CsvFormat::amount($refund->amount),
            $refund->currency,
            self::REASON_LABELS[$refund->refund->reason] ?? $refund->refund->reason,
            CsvFormat::polishTime($refund->refund->requiredAt),
            null === $completion ? null : CsvFormat::polishTime($completion->completedAt),
            $refund->paymentId,
        ];
    }
}
