<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Concurrency;

use App\Ordering\Application\Command\AddOrderNote;
use App\Ordering\Domain\OrderNoteLimitReached;
use App\Tests\Integration\Inventory\Concurrency\ConcurrentCommands;
use App\Tests\Integration\Inventory\Concurrency\Outcome;
use App\Tests\Integration\Ordering\OrderingFixture;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Notes added at the same moment to an order at 499 notes, on PostgreSQL, each participant a process of its own
 * dispatching on command.bus (docs/features/admin-tools/spec.md, N4): the advisory lock of the notes of the order
 * makes the count and the write of each one run after the other, so one note is added and the others get the limit.
 * The orders commit, so they are deleted after the test.
 */
final class OrderNoteLimitConcurrencyTest extends KernelTestCase
{
    private const int ROUNDS = 5;

    private Connection $control;
    /** @var list<string> */
    private array $orders = [];

    protected function setUp(): void
    {
        // Boots the kernel, so its cache is warm before the participants boot theirs.
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($kernelConnection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $kernelConnection->getParams();
        $this->control = DriverManager::getConnection($params, new DbalConfiguration());
        $this->control->executeStatement("SET lock_timeout = '10s'");
    }

    protected function tearDown(): void
    {
        OrderingFixture::deleteOrders($this->control, $this->orders);
        $this->control->close();
        parent::tearDown();
    }

    public function testFourWritersAt499NotesAddOneNote(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $orderId = OrderingFixture::order($this->control, paid: true);
            $this->orders[] = $orderId;
            $this->control->executeStatement(
                "INSERT INTO ordering_order_note (id, order_id, text, staff_id, staff_username, created_at)
                 SELECT gen_random_uuid(), ?, 'Notatka ' || n, 'kc-1', 'anna', now() - interval '1 hour' FROM generate_series(1, 499) n",
                [$orderId],
            );

            $outcomes = ConcurrentCommands::run($this->control, array_map(
                static fn (int $writer): AddOrderNote => new AddOrderNote($orderId, 'Notatka '.$writer, 'kc-'.$writer, 'ewa'),
                [1, 2, 3, 4],
            ));

            $kinds = array_count_values(array_map(static fn (Outcome $outcome): string => $outcome->kind, $outcomes));
            ksort($kinds);
            $message = 'round '.$round.': '.implode('; ', array_map(static fn (Outcome $outcome): string => $outcome->kind.(null === $outcome->message ? '' : ' '.$outcome->message), $outcomes));
            self::assertSame([OrderNoteLimitReached::class => 3, Outcome::SUCCESS => 1], $kinds, $message);
            self::assertSame(500, OrderingFixture::count($this->control, 'SELECT COUNT(*) FROM ordering_order_note WHERE order_id = ?', [$orderId]), $message);
            self::assertSame(1, OrderingFixture::count($this->control, 'SELECT version FROM ordering_order WHERE id = ?', [$orderId]), $message.': the version stays');
        }
    }
}
