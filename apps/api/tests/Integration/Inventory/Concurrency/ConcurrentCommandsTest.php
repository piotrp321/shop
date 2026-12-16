<?php

declare(strict_types=1);

namespace App\Tests\Integration\Inventory\Concurrency;

use App\Ordering\Application\Command\MarkOrderPaidResult;
use App\Tests\Integration\Inventory\IndependentConnections;
use App\Tests\Support\Concurrency\ExceedTimeLimit;
use App\Tests\Support\Concurrency\KillOwnProcess;
use App\Tests\Support\TestMessage;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The harness of the concurrency tests: what a participant's command threw reaches the parent, and a participant
 * that dies without an outcome fails the run instead of being counted.
 */
final class ConcurrentCommandsTest extends KernelTestCase
{
    use IndependentConnections;

    public function testTheExceptionOfEveryParticipantReachesTheParentUnwrapped(): void
    {
        $outcomes = ConcurrentCommands::run($this->independentConnection(), array_fill(0, 3, new TestMessage('other')));

        self::assertCount(3, $outcomes);
        foreach ($outcomes as $outcome) {
            self::assertSame(\RuntimeException::class, $outcome->kind);
            self::assertSame('internal secret', $outcome->message);
            self::assertNull($outcome->result);
        }
    }

    public function testAnEnumResultReachesTheParentAsItsCaseName(): void
    {
        $outcomes = ConcurrentCommands::run($this->independentConnection(), [static fn (): MarkOrderPaidResult => MarkOrderPaidResult::OrderCancelled]);

        self::assertSame(Outcome::SUCCESS, $outcomes[0]->kind, (string) $outcomes[0]->message);
        self::assertSame(['case' => 'OrderCancelled'], $outcomes[0]->result);
    }

    public function testAParticipantDyingWithoutAnOutcomeFailsTheRun(): void
    {
        $control = $this->independentConnection();

        try {
            ConcurrentCommands::run($control, [new TestMessage('other'), new KillOwnProcess()]);
            self::fail('Expected the run to fail.');
        } catch (\RuntimeException $failure) {
            self::assertSame('Participant 1 left no outcome.', $failure->getMessage());
        }

        self::assertSame(1, $control->fetchOne('SELECT 1'));
        // The barrier was released: the control connection can take it again at once.
        self::assertSame(0, $control->fetchOne("SELECT COUNT(*) FROM pg_locks WHERE locktype = 'advisory' AND classid = CAST(6782 AS int)::oid AND pid = pg_backend_pid()"));
    }

    /**
     * A fatal error (here the time limit) is no Throwable: the participant must still end without running the
     * destructors it inherited, which would close the parent's connections (shared sockets after the fork).
     */
    public function testAParticipantEndingWithAFatalErrorLeavesTheParentsConnectionsWorking(): void
    {
        $control = $this->independentConnection();
        $kernelConnection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $kernelConnection);
        self::assertSame(1, $kernelConnection->fetchOne('SELECT 1'));

        try {
            ConcurrentCommands::run($control, [new ExceedTimeLimit()]);
            self::fail('Expected the run to fail.');
        } catch (\RuntimeException $failure) {
            self::assertSame('Participant 0 left no outcome.', $failure->getMessage());
        }

        self::assertSame(1, $control->fetchOne('SELECT 1'));
        self::assertSame(1, $kernelConnection->fetchOne('SELECT 1'));
    }
}
