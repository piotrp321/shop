<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Persistence;

use App\Tests\Integration\Ordering\OrderingFixture;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The migration of the flag `demo` (docs/features/demo-data/spec.md, "Flaga `demo`") in the transaction DAMA rolls back
 * after each test: the orders of the verified range of the generator (number index 0 to the orders of the largest
 * profile whose whole range exists) keep true, every other existing order gets false, and a new order gets false.
 * Without a complete range every order gets false. Nothing is committed.
 */
final class OrderDemoFlagMigrationTest extends KernelTestCase
{
    private const string MIGRATION = __DIR__.'/../../../../migrations/Version20261206130000AddOrderDemoFlag.php';
    /** The orders of the profile small of fixtures/demo-data/profiles.yaml. */
    private const int SMALL = 5000;

    private Connection $connection;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        self::assertSame(0, $this->connection->fetchOne("SELECT count(*) FROM ordering_order WHERE number ~ '^R-1[0-9]{5}\$'"), 'the test database has no order in the range of the generator');
        $this->runMigration('down');
    }

    public function testTheOrdersOfTheCompleteRangeOfTheLargestProfileStayDemoAndEveryOtherOrderIsNot(): void
    {
        $template = OrderingFixture::order($this->connection, email: 'visitor@example.com');
        $this->copies($template, 0, self::SMALL);
        $past = $this->copies($template, self::SMALL, 1)[0];

        $this->runMigration('up');

        self::assertSame([[false, 2], [true, self::SMALL]], $this->flags(), 'the generator range is demo');
        self::assertFalse($this->demo($template), 'an order of a visitor outside the range');
        self::assertFalse($this->demo($past), 'the number right after the range of small');
        self::assertFalse($this->demo(OrderingFixture::order($this->connection)), 'a new order');
    }

    public function testWithoutAWholeRangeEveryOrderIsReal(): void
    {
        $template = OrderingFixture::order($this->connection);
        $this->copies($template, 1, self::SMALL - 1);

        $this->runMigration('up');

        self::assertSame([[false, self::SMALL]], $this->flags(), 'number index 0 is missing, so small is not complete');
    }

    public function testTheColumnIsNotNullWithTheDefaultFalse(): void
    {
        $this->runMigration('up');

        self::assertSame(['boolean', 'NO', 'false'], $this->connection->fetchNumeric("SELECT data_type, is_nullable, column_default FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'ordering_order' AND column_name = 'demo'"));
    }

    /**
     * Copies of the template numbered by the indexes from $from, $count of them (the number is FIRST + index).
     *
     * @return list<string> their ids
     */
    private function copies(string $template, int $from, int $count): array
    {
        $columns = $this->connection->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'ordering_order' AND column_name NOT IN ('id', 'number', 'idempotency_key') ORDER BY ordinal_position");
        $list = implode(', ', array_map(static fn (mixed $column): string => \is_string($column) ? $column : throw new \LogicException('A column name is a string.'), $columns));

        $ids = $this->connection->fetchFirstColumn(
            "INSERT INTO ordering_order (id, number, idempotency_key, {$list})
             SELECT gen_random_uuid(), 'R-'||(100001 + i), 'demo-flag-'||i, {$list} FROM ordering_order, generate_series(CAST(:from AS int), CAST(:to AS int)) AS i WHERE id = :template
             RETURNING id",
            ['from' => $from, 'to' => $from + $count - 1, 'template' => $template],
        );

        return array_map(static fn (mixed $id): string => \is_string($id) ? $id : throw new \LogicException('An id is a string.'), $ids);
    }

    private function demo(string $orderId): bool
    {
        $demo = $this->connection->fetchOne('SELECT demo FROM ordering_order WHERE id = ?', [$orderId]);
        self::assertIsBool($demo);

        return $demo;
    }

    /**
     * @return list<array{bool, int}> each flag and the number of orders with it
     */
    private function flags(): array
    {
        return array_map(static fn (array $row): array => [true === $row[0], \is_int($row[1]) ? $row[1] : throw new \LogicException('A count is an integer.')], $this->connection->fetchAllNumeric('SELECT demo, count(*) FROM ordering_order GROUP BY demo ORDER BY demo'));
    }

    private function runMigration(string $direction): void
    {
        require_once self::MIGRATION;
        $class = 'DoctrineMigrations\\'.basename(self::MIGRATION, '.php');
        self::assertTrue(class_exists($class), $class);
        $migration = new $class($this->connection, new NullLogger());
        self::assertInstanceOf(AbstractMigration::class, $migration);

        'up' === $direction ? $migration->up(new Schema()) : $migration->down(new Schema());
        foreach ($migration->getSql() as $query) {
            $this->connection->executeStatement($query->getStatement());
        }
    }
}
