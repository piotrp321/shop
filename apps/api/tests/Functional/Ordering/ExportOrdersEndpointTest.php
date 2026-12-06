<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Tests\Integration\Ordering\OrderingFixture;
use App\Tests\Support\Csv\CsvExportRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /api/v1/admin/orders/export on PostgreSQL (shop_test, rolled back after each test)
 * (docs/features/admin-tools/spec.md, X1–X4). The paging up to the limit and the format are the shared mechanism's
 * (CsvDownloadTest, CsvFormatTest); here: the rows, the filters and sort of the list, and who may export.
 */
final class ExportOrdersEndpointTest extends WebTestCase
{
    use BackofficeOrderEndpointTestTrait;

    private const string HEADER = "\xEF\xBB\xBFnumer;zlozone;status;email;klient;wartosc_brutto;waluta;sztuk;zwrot_kwota;zwrot_termin;zwrot_wykonany;id_zamowienia\r\n";

    public function testEveryOrderIsARowInTheOrderOfTheListWithPolishTimesAndAmountsInZloty(): void
    {
        $older = OrderingFixture::order($this->connection, email: 'anna@example.com', fullName: '=Anna Nowak', placedAt: '2026-07-01 08:30:00+00:00');
        $newer = OrderingFixture::order($this->connection, paid: true, email: 'jan@example.com', placedAt: '2026-12-01 23:15:00+00:00', deliveryGross: 1_999);
        $this->connection->executeStatement("UPDATE ordering_order SET status = 'cancelled', cancelled_at = '2026-12-02 08:00:00+00', cancellation_reason = 'staff', refund_amount = total_gross, refund_due_at = '2026-12-15 10:00:00+00', refund_completed_at = '2026-12-02 09:00:00+00', refund_completed_by_staff_id = 'kc-staff', refund_completed_by_username = 'anna' WHERE id = ?", [$newer]);

        $body = $this->export('', ['support']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('text/csv; charset=utf-8', $this->response()->headers->get('Content-Type'));
        self::assertStringContainsString('attachment; filename=zamowienia.csv', (string) $this->response()->headers->get('Content-Disposition'));
        self::assertStringStartsWith(self::HEADER, $body);
        self::assertSame([
            \sprintf('%s;"2026-12-02 00:15:00";Anulowane;jan@example.com;"Jan Kowalski";32,29;PLN;1;32,29;"2026-12-15 11:00:00";"2026-12-02 10:00:00";%s', $this->number($newer), $newer),
            \sprintf("%s;\"2026-07-01 10:30:00\";\"Czeka na płatność\";anna@example.com;\"'=Anna Nowak\";12,30;PLN;1;;;;%s", $this->number($older), $older),
        ], CsvExportRequest::rows($body));
    }

    public function testTheFiltersAndTheSortOfTheListApply(): void
    {
        $cheap = OrderingFixture::order($this->connection, paid: true, email: 'tani@example.com');
        $dear = OrderingFixture::order($this->connection, paid: true, email: 'drogi@example.com', deliveryGross: 5_000);
        OrderingFixture::order($this->connection, email: 'nowy@example.com');

        $rows = CsvExportRequest::rows($this->export('status=paid&sort=total', ['admin']));

        self::assertResponseStatusCodeSame(200);
        self::assertSame([$cheap, $dear], array_map(static fn (string $row): string => substr($row, -36), $rows));

        $rows = CsvExportRequest::rows($this->export('q=drogi%40example.com', ['admin']));
        self::assertSame([$dear], array_map(static fn (string $row): string => substr($row, -36), $rows));
    }

    public function testNoOrderIsAFileWithTheHeaderOnly(): void
    {
        self::assertSame(self::HEADER, $this->export('status=returned', ['admin']));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badQueries(): iterable
    {
        yield 'a sort by the amount with a search' => ['sort=total&q=Kowalski', 'sort'];
        yield 'an unknown status' => ['status=lost', 'status'];
        yield 'a range that ends before it starts' => ['placedFrom=2026-12-02&placedTo=2026-12-01', 'placedTo'];
        yield 'the orders of a customer with a sort' => ['customerId=kc-1&sort=total', 'sort'];
    }

    #[DataProvider('badQueries')]
    public function testAFilterTheListRefusesIsA400BeforeTheFileStarts(string $query, string $field): void
    {
        $this->client->request('GET', '/api/v1/admin/orders/export?'.$query, server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::staff(['admin'])]);

        self::assertContains($field, $this->violationPaths(400, $this->decoded()));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function staffWhoMayNotExport(): iterable
    {
        yield 'warehouse' => [['warehouse']];
        yield 'marketing' => [['marketing']];
        yield 'warehouse and marketing' => [['warehouse', 'marketing']];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('staffWhoMayNotExport')]
    public function testOnlyAdministratorsAndSupportExportOrders(array $roles): void
    {
        $this->client->request('GET', '/api/v1/admin/orders/export?status=lost', server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::staff($roles)]);

        $this->assertProblem(403, $this->decoded());
    }

    public function testWithoutATokenItIsA401(): void
    {
        $this->client->request('GET', '/api/v1/admin/orders/export');

        $this->assertUnauthorized($this->decoded());
    }

    /**
     * @param list<string> $roles
     */
    private function export(string $query, array $roles): string
    {
        return CsvExportRequest::get($this->client, '/api/v1/admin/orders/export'.('' === $query ? '' : '?'.$query), self::staff($roles));
    }

    private function number(string $orderId): string
    {
        $number = $this->connection->fetchOne('SELECT number FROM ordering_order WHERE id = ?', [$orderId]);
        self::assertIsString($number);

        return $number;
    }
}
