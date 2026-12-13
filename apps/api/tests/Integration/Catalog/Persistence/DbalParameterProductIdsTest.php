<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Persistence;

use App\Catalog\Domain\Product\ProductParameter;
use App\Catalog\Infrastructure\Persistence\Doctrine\DbalParameterProductIds;
use App\Tests\Integration\Pricing\Promotion\TestDatabase;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\TestCase;

/**
 * The scan of the products for a parameter on PostgreSQL: pages by the primary key after a cursor, the name compared by
 * the key of ProductParameter (case and surrounding spaces do not count, as in the documents of the index), the cursor
 * the last product scanned, not the last found, and null once the table ends. The rows are made in a transaction that is
 * rolled back, with ids above any other row, so the pages start after a cursor below them.
 */
final class DbalParameterProductIdsTest extends TestCase
{
    private const string START = 'fff00000-0000-4000-8000-000000000000';
    private const string CATEGORY = 'fff00000-0000-4000-8000-0000000000c1';

    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = TestDatabase::connect();
        $this->connection->beginTransaction();
        $this->connection->executeStatement('INSERT INTO catalog_category (id, name, slug, path) VALUES (?, ?, ?, ?)', [self::CATEGORY, 'Skan', 'skan-fff', '/'.self::CATEGORY.'/']);
        $this->product(1, [['name' => 'Materiał', 'value' => 'skóra']]);
        $this->product(2, []);
        $this->product(3, [['name' => 'Kraj', 'value' => 'Polska'], ['name' => 'MATERIAŁ', 'value' => 'len']]);
        $this->product(4, [['name' => 'Kraj', 'value' => 'Polska']]);
        $this->product(5, [['name' => 'Materiał', 'value' => 'nylon']]);
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }
        $this->connection->close();
        parent::tearDown();
    }

    public function testPagesByIdAndTheCursorIsTheLastProductScanned(): void
    {
        $ids = new DbalParameterProductIds($this->connection);
        $key = ProductParameter::keyOfName('Materiał');

        // Three products scanned (1, 2, 3): two of them have the parameter, the cursor is 3.
        self::assertSame([[self::id(1), self::id(3)], self::id(3)], $ids->after($key, self::START, 3, 10));
        // Then 4 and 5: only the last has it.
        self::assertSame([[self::id(5)], self::id(5)], $ids->after($key, self::id(3), 3, 10));
        // A page without a match still moves the cursor.
        self::assertSame([[], self::id(4)], $ids->after($key, self::id(3), 1, 10));
        // Nothing left: no cursor.
        self::assertSame([[], null], $ids->after($key, self::id(5), 3, 10));
    }

    public function testTheScanStopsBeforeTheMatchPastTheLimit(): void
    {
        $ids = new DbalParameterProductIds($this->connection);
        $key = ProductParameter::keyOfName('Materiał');

        // Products 1, 3 and 5 have the parameter: with a limit of one the scan stops before 3, the next one before 5.
        self::assertSame([[self::id(1)], self::id(2)], $ids->after($key, self::START, 5, 1));
        self::assertSame([[self::id(3)], self::id(4)], $ids->after($key, self::id(2), 5, 1));
        // Exactly the limit: the scan goes on to the end of the page.
        self::assertSame([[self::id(1), self::id(3), self::id(5)], self::id(5)], $ids->after($key, self::START, 5, 3));
    }

    public function testTheNameIsComparedByTheKeyOfTheName(): void
    {
        $ids = new DbalParameterProductIds($this->connection);

        self::assertSame([[self::id(1), self::id(3), self::id(5)], self::id(5)], $ids->after(ProductParameter::keyOfName('  materiał '), self::START, 5, 10));
        self::assertSame([[self::id(3), self::id(4)], self::id(5)], $ids->after(ProductParameter::keyOfName('KRAJ'), self::START, 5, 10));
        self::assertSame([[], self::id(5)], $ids->after(ProductParameter::keyOfName('Nieznany'), self::START, 5, 10));
    }

    /**
     * @param list<array{name: string, value: string}> $parameters
     */
    private function product(int $n, array $parameters): void
    {
        $this->connection->executeStatement(
            "INSERT INTO catalog_product (id, name, short_description, tax_class, images, variant_axes, parameters, primary_category_id, version, status, updated_at) VALUES (?, 'Produkt', '', 'standard', '[]', '[]', ?, ?, 1, 'published', now())",
            [self::id($n), json_encode($parameters, \JSON_THROW_ON_ERROR), self::CATEGORY],
        );
    }

    private static function id(int $n): string
    {
        return \sprintf('fff00000-0000-4000-8000-%012d', $n);
    }
}
