<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Persistence;

use App\Catalog\Application\Query\ProductListBusy;
use App\Catalog\Infrastructure\Persistence\Doctrine\PostgresFallbackSlots;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The places of the fallback of the product list to the database (docs/features/admin-queries/spec.md, D14): two at
 * once for the whole API, whoever holds them (every PHP process has a connection of its own, so the tests hold the
 * places with connections of their own, outside the transaction of the test), a third is refused without waiting, and
 * a place is given back whenever the work ends, a failure included.
 */
final class PostgresFallbackSlotsTest extends KernelTestCase
{
    /** @var list<Connection> */
    private array $others = [];
    private Connection $kernelConnection;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($connection instanceof Connection);
        $this->kernelConnection = $connection;
    }

    protected function tearDown(): void
    {
        foreach ($this->others as $other) {
            $other->close();
        }
        parent::tearDown();
    }

    public function testTheWorkRunsAndItsResultIsReturned(): void
    {
        $result = bin2hex(random_bytes(4));

        self::assertSame($result, $this->slots($this->kernelConnection)->run(static fn (): string => $result));
    }

    public function testTwoWorksRunAtOnceAndTheThirdIsRefusedWithoutRunning(): void
    {
        $started = [];

        $this->slots($this->other())->run(function () use (&$started): void {
            $started[] = 'first';
            $this->slots($this->other())->run(function () use (&$started): void {
                $started[] = 'second';
                try {
                    $this->slots($this->kernelConnection)->run(static function () use (&$started): void {
                        $started[] = 'third';
                    });
                    $started[] = 'not refused';
                } catch (ProductListBusy) {
                    $started[] = 'refused';
                }
            });
        });

        self::assertSame(['first', 'second', 'refused'], $started, 'a refused work is never started');
    }

    public function testAPlaceIsGivenBackWhenTheWorkEnds(): void
    {
        $first = $this->other();
        $second = $this->other();
        $this->slots($first)->run(static function (): void {});
        $this->slots($second)->run(static function (): void {});

        // Both places are free again: two works at once fit, as in the first place.
        $ran = [];
        $this->slots($first)->run(function () use ($second, &$ran): void {
            $this->slots($second)->run(static function () use (&$ran): void {
                $ran[] = 'two at once';
            });
        });

        self::assertSame(['two at once'], $ran);
    }

    public function testAPlaceIsGivenBackWhenTheWorkFails(): void
    {
        $holder = $this->other();
        $failing = $this->other();

        $message = 'no failure';
        try {
            $this->slots($failing)->run(static function (): void {
                throw new \RuntimeException('the query failed');
            });
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
        }
        self::assertSame('the query failed', $message, 'the failure of the work passes through');

        // The failed work's place is free: with one more holder the kernel's connection still gets the second place.
        $ran = [];
        $this->slots($holder)->run(function () use (&$ran): void {
            $this->slots($this->kernelConnection)->run(static function () use (&$ran): void {
                $ran[] = 'got a place';
            });
        });
        self::assertSame(['got a place'], $ran);
    }

    public function testAPlaceIsGivenBackWhenTheWorkFailsManyTimesOnTheSameConnection(): void
    {
        $slots = $this->slots($this->kernelConnection);

        // More failures than places: a place that was not given back would refuse the third one.
        $failures = 0;
        for ($i = 0; $i < 5; ++$i) {
            try {
                $slots->run(static function (): void {
                    throw new \RuntimeException('failed');
                });
            } catch (\RuntimeException) {
                ++$failures;
            }
        }
        self::assertSame(5, $failures);

        // Two places free for two other sessions as well as for this one: the three of them cannot all be free if one stayed taken.
        $ran = [];
        $this->slots($this->other())->run(static function () use ($slots, &$ran): void {
            $slots->run(static function () use (&$ran): void {
                $ran[] = 'free';
            });
        });
        self::assertSame(['free'], $ran);
    }

    public function testTheRefusalSaysToTryAgainLaterInPolish(): void
    {
        $busy = null;
        $this->slots($this->other())->run(function () use (&$busy): void {
            $this->slots($this->other())->run(function () use (&$busy): void {
                try {
                    $this->slots($this->kernelConnection)->run(static function (): void {});
                } catch (ProductListBusy $refusal) {
                    $busy = $refusal;
                }
            });
        });

        self::assertInstanceOf(ProductListBusy::class, $busy);
        self::assertSame('Lista produktów jest chwilowo przeciążona. Spróbuj ponownie za chwilę.', $busy->getMessage());
        self::assertGreaterThanOrEqual(1, $busy->retryAfterSeconds());
    }

    public function testThePlaceIsHeldInATransactionOfTheWorkAndLeavesNoLockOnTheSession(): void
    {
        $session = $this->other();
        $inTransaction = null;

        $this->slots($session)->run(static function () use ($session, &$inTransaction): void {
            $inTransaction = $session->isTransactionActive();
        });

        self::assertTrue($inTransaction, 'the lock lives and ends with the transaction that covers the work');
        self::assertFalse($session->isTransactionActive());
        self::assertSame(0, $this->advisoryLocksOf($session), 'a persistent connection of the next request has none');

        try {
            $this->slots($session)->run(static function (): void {
                throw new \RuntimeException('failed');
            });
        } catch (\RuntimeException) {
        }
        self::assertFalse($session->isTransactionActive());
        self::assertSame(0, $this->advisoryLocksOf($session));
    }

    public function testThePlaceIsFreeAfterTheTransactionIsRolledBackWithoutTheWorkEndingNormally(): void
    {
        $session = $this->other();
        // What a fatal error or PDO's rollback does: the transaction ends, no code of the class runs.
        $session->beginTransaction();
        self::assertTrue($session->fetchOne('SELECT pg_try_advisory_xact_lock(?, 1)', [PostgresFallbackSlots::LOCK_NAMESPACE]));
        self::assertSame(1, $this->advisoryLocksOf($session));
        $session->rollBack();

        self::assertSame(0, $this->advisoryLocksOf($session));
    }

    private function advisoryLocksOf(Connection $session): int
    {
        $count = $session->fetchOne("SELECT count(*) FROM pg_locks WHERE locktype = 'advisory' AND pid = pg_backend_pid()");
        \assert(\is_int($count));

        return $count;
    }

    private function slots(Connection $connection): PostgresFallbackSlots
    {
        return new PostgresFallbackSlots($connection);
    }

    /**
     * A session of its own: another PHP process, outside the transaction of the test.
     */
    private function other(): Connection
    {
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $this->kernelConnection->getParams();

        return $this->others[] = DriverManager::getConnection($params, new DbalConfiguration());
    }
}
