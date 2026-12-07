<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http\Export;

use App\Ordering\Application\Query\BackofficeCustomerListItem;
use App\Ordering\Application\Query\CustomerExportPage;
use App\Ordering\Application\Query\ExportCustomers;
use App\Ordering\UI\Http\BackofficeOrderAttributes;
use App\Shared\Infrastructure\Csv\CsvFormat;
use App\Shared\Infrastructure\Export\ExportPage;
use App\Shared\Infrastructure\Export\ExportSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The export of the customer list (docs/features/csv-transfer/spec.md, "Gridy i kolumny"): a row per customer with the
 * search of the list, read from the customer summaries by the customer id ({@see ExportCustomers}); only the customers
 * whose first order was placed at or before the start of the job (E4). No snapshot: every page is its own short read.
 *
 * @implements ExportSource<CustomerExportQuery>
 */
final class CustomerExportSource implements ExportSource
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function type(): string
    {
        return 'customers';
    }

    public function attribute(): string
    {
        // The roles that see the customers export them (U2 of the spec).
        return BackofficeOrderAttributes::EXPORT_CUSTOMERS;
    }

    public function fileName(): string
    {
        return 'klienci';
    }

    public function header(): array
    {
        return ['email', 'klient', 'zamowienia', 'wartosc_oplaconych', 'waluta', 'ostatnie_zamowienie', 'id_klienta'];
    }

    public function filtersClass(): string
    {
        return CustomerExportQuery::class;
    }

    public function check(object $filters): void
    {
        // The search is checked by the validation of the class; it names no record.
    }

    public function describe(object $filters): array
    {
        return \is_string($filters->q) ? ['Szukaj: '.$filters->q] : [];
    }

    public function page(object $filters, ?array $cursor, \DateTimeImmutable $startedAt, int $limit): ExportPage
    {
        // The validation has accepted only a text here.
        $page = $this->handle(new ExportCustomers(\is_string($filters->q) ? $filters->q : null, $startedAt, $cursor, $limit));
        \assert($page instanceof CustomerExportPage);

        return new ExportPage(array_map(self::row(...), $page->items), $page->cursor, $page->ended);
    }

    public function close(array $cursor): void
    {
        // The cursor holds no snapshot.
    }

    /**
     * @return list<string|int|null>
     */
    private static function row(BackofficeCustomerListItem $customer): array
    {
        return [
            $customer->email,
            $customer->fullName,
            $customer->orderCount,
            CsvFormat::amount($customer->paidGross),
            $customer->currency,
            CsvFormat::polishTime($customer->lastOrderAt),
            $customer->customerId,
        ];
    }
}
