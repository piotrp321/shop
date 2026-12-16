<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Concurrency;

use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use App\Shared\Infrastructure\Http\Idempotency\AdminCreations;
use App\Tests\Integration\Ordering\Concurrency\ParallelProcesses;
use Doctrine\DBAL\Configuration as DbalConfiguration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\NativeClock;

/**
 * The Idempotency-Key of the creations of the panel on PostgreSQL under concurrency (docs/features/admin-idempotency/
 * spec.md): every participant sends the same key at once from a process and a connection of its own. The creation is
 * the closure, so "created" counts the objects. The keys commit, so they are deleted after the test.
 */
final class AdminCreationsConcurrencyTest extends KernelTestCase
{
    private const int ROUNDS = 3;
    private const int PARTICIPANTS = 6;
    private const string ACTOR = 'concurrency-test-actor';

    private Connection $control;
    /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} */
    private array $params;

    protected function setUp(): void
    {
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        \assert($kernelConnection instanceof Connection);
        /** @var array{driver: 'pdo_pgsql', host: string, dbname: string, user: string, password: string} $params */
        $params = $kernelConnection->getParams();
        $this->params = $params;
        $this->control = DriverManager::getConnection($params, new DbalConfiguration());
    }

    protected function tearDown(): void
    {
        $this->control->executeStatement('DELETE FROM admin_creation_key WHERE actor_id = ?', [self::ACTOR]);
        $this->control->close();
        parent::tearDown();
    }

    public function testOfConcurrentRequestsWithOneKeyExactlyOneCreatesAndTheOthersGetItsObject(): void
    {
        for ($round = 1; $round <= self::ROUNDS; ++$round) {
            $key = 'round-'.$round.'-'.bin2hex(random_bytes(4));

            $outcomes = ParallelProcesses::run($this->control, array_fill(0, self::PARTICIPANTS, $this->participant($key, ['name' => 'A'], fail: false)));

            $created = array_values(array_filter($outcomes, static fn (string $outcome): bool => str_starts_with($outcome, 'created ')));
            self::assertCount(1, $created, 'round '.$round.': '.implode(', ', $outcomes));
            $id = substr($created[0], \strlen('created '));
            self::assertSame(array_fill(0, self::PARTICIPANTS - 1, 'replayed '.$id), array_values(array_diff($outcomes, $created)), 'round '.$round);
        }
    }

    public function testAConcurrentRequestWithAnotherBodyIsRefusedAndCreatesNothing(): void
    {
        $key = 'other-body-'.bin2hex(random_bytes(4));

        $outcomes = ParallelProcesses::run($this->control, [
            $this->participant($key, ['name' => 'A'], fail: false),
            $this->participant($key, ['name' => 'B'], fail: false),
        ]);

        sort($outcomes);
        self::assertCount(2, $outcomes);
        self::assertStringStartsWith('App\Shared\Infrastructure\Http\Idempotency\AdminCreationKeyReused: ', $outcomes[0]);
        self::assertStringStartsWith('created ', $outcomes[1]);
    }

    /**
     * A creation that fails rolls its key back: a request waiting for that key creates the object itself.
     */
    public function testAFailedCreationLeavesTheKeyToTheConcurrentRequest(): void
    {
        $key = 'failed-'.bin2hex(random_bytes(4));
        // The failing creation holds the key for 0.3 s; the other one asks for it after 0.1 s.

        $outcomes = ParallelProcesses::run($this->control, [
            $this->participant($key, ['name' => 'A'], fail: true),
            // Starts later, so it waits for the key of the failing creation.
            $this->participant($key, ['name' => 'A'], fail: false, delayMicroseconds: 100_000),
        ]);

        self::assertSame('RuntimeException: refused', $outcomes[0]);
        self::assertStringStartsWith('created ', $outcomes[1]);
        self::assertSame(1, $this->control->fetchOne('SELECT count(*) FROM admin_creation_key WHERE actor_id = ? AND idempotency_key = ?', [self::ACTOR, $key]));
    }

    /**
     * @param array<string, string> $body
     *
     * @return \Closure(): (\Closure(): string)
     */
    private function participant(string $key, array $body, bool $fail, int $delayMicroseconds = 0): \Closure
    {
        $params = $this->params;

        return static function () use ($params, $key, $body, $fail, $delayMicroseconds): \Closure {
            $connection = DriverManager::getConnection($params, new DbalConfiguration());
            $creations = new AdminCreations($connection, new class implements AuditTrail {
                public function record(AuditChange $change): void
                {
                }

                public function noChange(): void
                {
                }
            }, new NativeClock());

            return static function () use ($connection, $creations, $key, $body, $fail, $delayMicroseconds): string {
                usleep($delayMicroseconds);
                $creation = $creations->create(self::ACTOR, $key, 'testCreation', (object) $body, static function () use ($connection, $fail): void {
                    // Holds the key long enough for the other participants to wait for it.
                    $connection->executeQuery('SELECT pg_sleep(0.3)');
                    if ($fail) {
                        throw new \RuntimeException('refused');
                    }
                });

                return ($creation->created ? 'created ' : 'replayed ').$creation->id;
            };
        };
    }
}
