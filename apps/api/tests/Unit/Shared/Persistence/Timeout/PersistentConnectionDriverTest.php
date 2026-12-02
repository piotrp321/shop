<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Persistence\Timeout;

use App\Shared\Infrastructure\Persistence\Timeout\DatabaseTimeouts;
use App\Shared\Infrastructure\Persistence\Timeout\TimeoutMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception as DriverException;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ServerVersionProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * PERF-4 (docs/features/api-runtime/spec.md, R1, R2, P7): the persistent connection only for HTTP requests, reset at
 * every connect, and one reconnect when the reset finds the connection dead. The driver below records what is asked.
 */
final class PersistentConnectionDriverTest extends TestCase
{
    /** @return iterable<string, array{bool}> */
    public static function webModes(): iterable
    {
        yield 'web' => [true];
        yield 'console and workers' => [false];
    }

    #[DataProvider('webModes')]
    public function testTheConnectionIsPersistentOnlyForAWebRequest(bool $web): void
    {
        $driver = new RecordingDriver();

        $this->wrap($driver, $web)->connect(['charset' => 'utf8', 'host' => 'db']);

        self::assertCount(1, $driver->connects);
        self::assertSame($web, $driver->connects[0]['persistent'] ?? false);
    }

    public function testAConsoleConnectionKeepsItsCharsetAndIsNotReset(): void
    {
        $driver = new RecordingDriver();

        $this->wrap($driver, false)->connect(['charset' => 'utf8']);

        self::assertSame('utf8', $driver->connects[0]['charset']);
        self::assertSame([], $driver->executed);
    }

    public function testAWebConnectionIsResetBeforeTheCharsetAndWithoutItInTheParameters(): void
    {
        $driver = new RecordingDriver();

        $this->wrap($driver, true)->connect(['charset' => 'utf8']);

        self::assertArrayNotHasKey('charset', $driver->connects[0]);
        self::assertSame(['DISCARD ALL', "SET NAMES 'utf8'"], $driver->executed);
    }

    public function testATransactionOpenedByARawBeginIsRolledBackBeforeTheReset(): void
    {
        $driver = new RecordingDriver();
        $driver->inTransaction = true;

        $this->wrap($driver, true)->connect(['charset' => 'utf8']);

        self::assertSame(['ROLLBACK', 'DISCARD ALL', "SET NAMES 'utf8'"], $driver->executed);
    }

    /** @return iterable<string, array{DriverException}> */
    public static function lostConnections(): iterable
    {
        yield 'connection failure class' => [new FakeDriverException('x', '08006')];
        yield 'terminated by the administrator' => [new FakeDriverException('x', '57P01')];
        yield 'closed by the server' => [new FakeDriverException('server closed the connection unexpectedly', 'HY000')];
        yield 'no connection' => [new FakeDriverException('no connection to the server', 'HY000')];
        // A reset by the peer or a broken socket: libpq reports it with SQLSTATE HY000 (PDO general error 7).
        yield 'reset while reading' => [new FakeDriverException('SQLSTATE[HY000]: General error: 7 could not receive data from server: Connection reset by peer', 'HY000')];
        yield 'broken pipe while sending' => [new FakeDriverException('SQLSTATE[HY000]: General error: 7 could not send data to server: Broken pipe', 'HY000')];
        yield 'TLS socket gone' => [new FakeDriverException('SSL SYSCALL error: EOF detected', 'HY000')];
        yield 'TLS closed' => [new FakeDriverException('SSL connection has been closed unexpectedly', 'HY000')];
        yield 'lost' => [new FakeDriverException('connection to server was lost', 'HY000')];
    }

    #[DataProvider('lostConnections')]
    public function testADeadConnectionIsReplacedOnceAndResetAgain(DriverException $lost): void
    {
        $driver = new RecordingDriver();
        $driver->failures = [$lost];
        $logger = new RecordingLogger();

        $this->wrap($driver, true, $logger)->connect(['charset' => 'utf8']);

        self::assertCount(2, $driver->connects);
        self::assertTrue($driver->connects[0]['persistent']);
        self::assertTrue($driver->connects[1]['persistent'], 'the replacement stays the persistent connection of the thread');
        self::assertSame(['DISCARD ALL', 'DISCARD ALL', "SET NAMES 'utf8'"], $driver->executed);
        self::assertSame(['warning'], $logger->levels);
    }

    public function testAnotherErrorOfTheResetIsThrownWithoutReconnecting(): void
    {
        $driver = new RecordingDriver();
        $driver->failures = [new FakeDriverException('permission denied', '42501')];

        try {
            $this->wrap($driver, true)->connect([]);
            self::fail('The error must be thrown.');
        } catch (FakeDriverException $e) {
            self::assertSame('42501', $e->getSQLState());
        }
        self::assertCount(1, $driver->connects);
    }

    public function testASecondLostConnectionIsThrown(): void
    {
        $driver = new RecordingDriver();
        $driver->failures = [new FakeDriverException('x', '08006'), new FakeDriverException('x', '08006')];
        $logger = new RecordingLogger();

        $this->expectException(FakeDriverException::class);
        try {
            $this->wrap($driver, true, $logger)->connect([]);
        } finally {
            self::assertCount(2, $driver->connects, 'exactly one reconnect');
            self::assertSame([], $logger->levels, 'a replacement that failed is not logged as replaced');
        }
    }

    private function wrap(Driver $driver, bool $web, ?AbstractLogger $logger = null): Driver
    {
        $timeouts = new DatabaseTimeouts(
            array_fill_keys(
                [DatabaseTimeouts::CONSOLE, DatabaseTimeouts::HTTP, DatabaseTimeouts::HTTP_LONG, DatabaseTimeouts::WORKER, DatabaseTimeouts::MIGRATION],
                ['statement' => 0, 'idle_in_transaction' => 0, 'lock' => 0],
            ),
            [],
            [],
        );

        return (new TimeoutMiddleware($timeouts, $web, $logger ?? new \Psr\Log\NullLogger()))->wrap($driver);
    }
}

final class FakeDriverException extends \Exception implements DriverException
{
    public function __construct(string $message, private readonly ?string $sqlState)
    {
        parent::__construct($message);
    }

    public function getSQLState(): ?string
    {
        return $this->sqlState;
    }
}

final class RecordingLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $levels = [];

    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        $this->levels[] = \is_string($level) ? $level : 'unknown';
    }
}

final class RecordingDriver implements Driver
{
    /** @var list<array<string, mixed>> */
    public array $connects = [];
    /** @var list<string> */
    public array $executed = [];
    /** @var list<DriverException> failures of consecutive DISCARD ALL */
    public array $failures = [];
    public bool $inTransaction = false;

    public function connect(array $params): Connection
    {
        $this->connects[] = $params;

        return new RecordingConnection($this);
    }

    public function getDatabasePlatform(ServerVersionProvider $versionProvider): \Doctrine\DBAL\Platforms\AbstractPlatform
    {
        throw new \LogicException('Not used.');
    }

    public function getExceptionConverter(): Driver\API\ExceptionConverter
    {
        throw new \LogicException('Not used.');
    }
}

final readonly class RecordingConnection implements Connection
{
    public function __construct(private RecordingDriver $driver)
    {
    }

    public function exec(string $sql): int
    {
        if ('DISCARD ALL' === $sql && [] !== $this->driver->failures) {
            $this->driver->executed[] = $sql;
            throw array_shift($this->driver->failures);
        }
        $this->driver->executed[] = $sql;
        if ('ROLLBACK' === $sql) {
            $this->driver->inTransaction = false;
        }

        return 0;
    }

    public function getNativeConnection(): object
    {
        return new class($this->driver) extends \PDO {
            public function __construct(private readonly RecordingDriver $driver)
            {
            }

            public function inTransaction(): bool
            {
                return $this->driver->inTransaction;
            }
        };
    }

    public function prepare(string $sql): Statement
    {
        throw new \LogicException('Not used.');
    }

    public function query(string $sql): Result
    {
        throw new \LogicException('Not used.');
    }

    public function quote(string $value): string
    {
        return "'".$value."'";
    }

    public function lastInsertId(): int
    {
        return 0;
    }

    public function beginTransaction(): void
    {
    }

    public function commit(): void
    {
    }

    public function rollBack(): void
    {
    }

    public function getServerVersion(): string
    {
        return '18';
    }
}
