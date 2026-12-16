<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Export;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Ordering\UI\Http\Export\SalesReportExportSource;
use App\Ordering\UI\Http\SalesReportQuery;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The export of the sales report (docs/features/sales-reports/spec.md, "Eksport CSV") on shop_test, rolled back after
 * each test: a row per day of the range, also without sales, page by page after the last day written.
 */
final class SalesReportExportSourceTest extends KernelTestCase
{
    private Connection $connection;
    private SalesReportExportSource $source;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);
        $this->source = new SalesReportExportSource($bus);
        $connection->executeStatement('DELETE FROM ordering_sales_hour');
    }

    public function testEveryDayIsARowWithTheMetricsOfTheReportPageByPage(): void
    {
        // 23:30 UTC on 4 May is 5 May in Warsaw; the refund exceeds the sales of the day.
        $this->connection->executeStatement("INSERT INTO ordering_sales_hour (hour_start, shard, order_count, quantity, net, gross, refund_net, refund_gross) VALUES
            ('2031-05-03 10:00:00+00', 1, 2, 3, 2000, 2460, 0, 0),
            ('2031-05-04 22:00:00+00', 1, 1, 1, 1000, 1230, 2000, 2460)");
        $filters = new SalesReportQuery('2031-05-03', '2031-05-06');

        $first = $this->source->page($filters, null, new \DateTimeImmutable(), 3);
        $last = $this->source->page($filters, $first->cursor, new \DateTimeImmutable(), 3);

        self::assertSame([
            ['2031-05-03', 2, 3, '20,00', '24,60', '12,30', '0,00', '0,00', '20,00', '24,60'],
            ['2031-05-04', 0, 0, '0,00', '0,00', null, '0,00', '0,00', '0,00', '0,00'],
            ['2031-05-05', 1, 1, '10,00', '12,30', '12,30', '20,00', '24,60', '-10,00', '-12,30'],
        ], $first->rows);
        self::assertFalse($first->ended);
        self::assertSame([['2031-05-06', 0, 0, '0,00', '0,00', null, '0,00', '0,00', '0,00', '0,00']], $last->rows);
        self::assertTrue($last->ended);
        self::assertSame(['Od: 2031-05-03', 'Do: 2031-05-06'], $this->source->describe($filters));
        self::assertSame(['sales_report', 'raport-sprzedazy', PermissionCatalog::REPORTS_SALES_VIEW], [$this->source->type(), $this->source->fileName(), $this->source->attribute()]);
    }

    public function testARangeOfAFullPageEndsOnIt(): void
    {
        $page = $this->source->page(new SalesReportQuery('2031-05-03', '2031-05-04'), null, new \DateTimeImmutable(), 2);

        self::assertCount(2, $page->rows);
        self::assertTrue($page->ended);
    }
}
