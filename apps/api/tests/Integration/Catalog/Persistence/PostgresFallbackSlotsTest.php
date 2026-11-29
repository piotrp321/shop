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
        self::assertSame('done', $this->slots($this->kernelConnection)->run(static fn (): string => 'done'));
    }

    public function testTwoWorksRunAtOnceAndTheThirdIsRefusedWithoutRunning(): void
    {
        $ran = false;

        $result = $this->slots($this->other())->run(fn (): string => $this->slots($this->other())->run(function () use (&$ran): string {
            try {
                $this->slots($this->kernelConnection)->run(static function () use (&$ran): string {
                    $ran = true;

                    return 'third';
                });
            } catch (ProductListBusy) {
                return 'refused';
            }

            return 'ran';
        }));

        self::assertSame('refused', $result);
        self::assertFalse($ran, 'a refused work is never started');
    }

    public function testAPlaceIsGivenBackWhenTheWorkEnds(): void
    {
        $first = $this->other();
        $second = $this->other();
        $this->slots($first)->run(static fn (): null => null);
        $this->slots($second)->run(static fn (): null => null);

        // Both places are free again: two works at once fit, as in the first place.
        $inner = $this->slots($first)->run(fn (): string => $this->slots($second)->run(static fn (): string => 'two at once'));

        self::assertSame('two at once', $inner);
    }

    public function testAPlaceIsGivenBackWhenTheWorkFails(): void
    {
        $holder = $this->other();
        $failing = $this->other();

        try {
            $this->slots($failing)->run(static function (): never {
                throw new \RuntimeException('the query failed');
            });
            self::fail('The failure of the work passes through.');
        } catch (\RuntimeException $e) {
            self::assertSame('the query failed', $e->getMessage());
        }

        // The failed work's place is free: with one more holder the kernel's connection still gets the second place.
        $result = $this->slots($holder)->run(fn (): string => $this->slots($this->kernelConnection)->run(static fn (): string => 'got a place'));
        self::assertSame('got a place', $result);
    }

    public function testAPlaceIsGivenBackWhenTheWorkFailsOnTheSameConnectionManyTimes(): void
    {
        $slots = $this->slots($this->kernelConnection);

        // More failures than places: a place that was not given back would refuse the third one.
        for ($i = 0; $i < 5; ++$i) {
            try {
                $slots->run(static function (): never {
                    throw new \RuntimeException('failed');
                });
            } catch (\RuntimeException) {
            }
        }

        self::assertSame('free', $slots->run(static fn (): string => 'free'));
        $holder = $this->other();
        self::assertSame('free', $this->slots($holder)->run(fn (): string => $slots->run(static fn (): string => 'free')));
    }

    public function testTheRefusalSaysToTryAgainLaterInPolish(): void
    {
        $this->slots($this->other())->run(fn (): mixed => $this->slots($this->other())->run(function (): null {
            try {
                $this->slots($this->kernelConnection)->run(static fn (): null => null);
                self::fail('The third work is refused.');
            } catch (ProductListBusy $busy) {
                self::assertSame('Lista produktów jest chwilowo przeciążona. Spróbuj ponownie za chwilę.', $busy->getMessage());
                self::assertGreaterThanOrEqual(1, $busy->retryAfterSeconds());
            }

            return null;
        }));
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
