<?php

declare(strict_types=1);

namespace App\Tests\Integration\Inventory\Export;

use App\Backoffice\Application\Security\PermissionCatalog;
use App\Inventory\UI\Http\Export\WarehouseExportQuery;
use App\Inventory\UI\Http\Export\WarehouseExportSource;
use App\Shared\Infrastructure\Export\ExportPage;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The export of the warehouses (docs/features/csv-transfer/spec.md, "Gridy i kolumny", E4) on shop_test (rolled back after
 * each test): every warehouse by id, each once.
 */
final class WarehouseExportSourceTest extends KernelTestCase
{
    private const string STARTED_AT = '2026-12-09T12:00:00+00:00';

    private Connection $connection;
    private WarehouseExportSource $source;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $this->connection = $connection;
        $bus = self::getContainer()->get('query.bus');
        \assert($bus instanceof MessageBusInterface);
        $this->source = new WarehouseExportSource($bus);
        $connection->executeStatement('DELETE FROM inventory_warehouse_stock');
        $connection->executeStatement('DELETE FROM inventory_warehouse');
    }

    public function testEveryWarehouseIsARowWithItsCodeNamePriorityAndId(): void
    {
        $main = $this->save('GLOWNY', '=Magazyn "główny"', 1);
        $krakow = $this->save('KRK', 'Magazyn Kraków', 20);
        $this->connection->executeStatement("UPDATE inventory_warehouse SET street = 'ul. Długa 5', postal_code = '30-418', city = 'Kraków', contact_person = 'Marek Nowicki', email = 'krk@sklep.example', phone = '+48 12 555 01 02' WHERE id = ?", [$krakow]);

        self::assertEqualsCanonicalizing(
            [
                ['GLOWNY', '=Magazyn "główny"', 1, null, null, null, null, null, null, $main],
                ['KRK', 'Magazyn Kraków', 20, 'ul. Długa 5', '30-418', 'Kraków', 'Marek Nowicki', 'krk@sklep.example', '+48 12 555 01 02', $krakow],
            ],
            $this->export(10),
        );
        self::assertSame(['kod', 'nazwa', 'priorytet', 'ulica', 'kod_pocztowy', 'miejscowosc', 'osoba_kontaktowa', 'email', 'telefon', 'id_magazynu'], $this->source->header());
        self::assertSame(['warehouses', 'magazyny', PermissionCatalog::INVENTORY_STOCK_EXPORT], [$this->source->type(), $this->source->fileName(), $this->source->attribute()]);
    }

    public function testThePagesReadEachWarehouseOnceByIdAlsoWhenOneIsRevisedBetweenThem(): void
    {
        $ids = [];
        foreach (range(1, 5) as $number) {
            $ids[] = $this->save('M'.$number, 'Magazyn '.$number, $number);
        }
        sort($ids);

        $first = $this->page(null, 2);
        self::assertFalse($first->ended);
        // A warehouse of an earlier page revised now is not read again: its id is the key.
        $this->connection->executeStatement('UPDATE inventory_warehouse SET priority = 99, version = version + 1 WHERE id = ?', [$ids[0]]);
        $rows = [...$first->rows, ...$this->rest($first, 2)];

        self::assertSame($ids, array_column($rows, 9));
        self::assertSame(99, $this->connection->fetchOne('SELECT priority FROM inventory_warehouse WHERE id = ?', [$ids[0]]));
        self::assertNotSame(99, $rows[0][2], 'the first warehouse as read on the first page');
    }

    public function testAPageAfterTheEndKeepsItsCursorAndThereAreNoFilters(): void
    {
        $only = $this->save('GLOWNY', 'Magazyn główny', 1);

        $page = $this->page(null, 1);
        self::assertSame(['after' => $only], $page->cursor);
        self::assertTrue($page->ended);
        $empty = $this->page($page->cursor, 1);
        self::assertSame([[], ['after' => $only], true], [$empty->rows, $empty->cursor, $empty->ended]);
        self::assertSame([], $this->source->describe(new WarehouseExportQuery()));
    }

    /**
     * @param array<string, mixed>|null $cursor
     * @param positive-int              $limit
     */
    private function page(?array $cursor, int $limit): ExportPage
    {
        return $this->source->page(new WarehouseExportQuery(), $cursor, new \DateTimeImmutable(self::STARTED_AT), $limit);
    }

    /**
     * @return list<list<string|int|null>>
     */
    private function export(int $limit): array
    {
        $first = $this->page(null, max(1, $limit));

        return [...$first->rows, ...$this->rest($first, max(1, $limit))];
    }

    /**
     * The rows of the pages after the first one.
     *
     * @param positive-int $limit
     *
     * @return list<list<string|int|null>>
     */
    private function rest(ExportPage $first, int $limit): array
    {
        $rows = [];
        $page = $first;
        $pages = 1;
        while (!$page->ended && $pages++ < 20) {
            $page = $this->page($page->cursor, $limit);
            $rows = [...$rows, ...$page->rows];
        }

        return $rows;
    }

    private function save(string $code, string $name, int $priority): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->connection->executeStatement(
            'INSERT INTO inventory_warehouse (id, code, name, priority, version) VALUES (?, ?, ?, ?, 1)',
            [$id, $code, $name, $priority],
        );

        return $id;
    }
}
