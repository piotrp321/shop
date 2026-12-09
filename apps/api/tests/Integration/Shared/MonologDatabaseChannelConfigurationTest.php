<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Shared\Infrastructure\Persistence\Timeout\TimeoutMiddleware;
use App\Tests\Integration\Shared\RateLimit\ConfigurationOfEnvironment;
use Monolog\Handler\FingersCrossedHandler;
use Monolog\Handler\StreamHandler;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The warning of a replaced persistent connection (docs/features/api-runtime/spec.md, R2) is logged by a request that
 * then succeeds, so in the `prod` container it goes to the `database` channel, which is written from the level warning
 * outside the `fingers_crossed` buffer: the buffer is dropped when the request ends without an error.
 *
 * Each test runs in its own process: the compiled container of an environment would stay in the memory of the suite.
 */
#[RunTestsInSeparateProcesses]
final class MonologDatabaseChannelConfigurationTest extends TestCase
{
    /** @var array<string, Definition> */
    private static array $definitions = [];

    public function testTheDatabaseChannelIsWrittenFromWarningOutsideTheBuffer(): void
    {
        self::definitions();
        self::assertArrayHasKey('monolog.logger.database', self::$definitions);

        $streams = [];
        foreach (self::$definitions['monolog.logger.database']->getMethodCalls() as $call) {
            self::assertIsArray($call);
            if ('pushHandler' !== ($call[0] ?? null)) {
                continue;
            }
            self::assertIsArray($call[1] ?? null);
            $reference = $call[1][0] ?? null;
            self::assertInstanceOf(Reference::class, $reference);
            $handler = self::$definitions[(string) $reference];
            self::assertNotSame(FingersCrossedHandler::class, $handler->getClass(), 'the buffer would drop the warning of a request that succeeds');
            if (StreamHandler::class === $handler->getClass()) {
                $streams[] = [$handler->getArgument(0), $handler->getArgument(1)];
            }
        }
        self::assertSame([['php://stderr', 'warning']], $streams);
    }

    public function testTheMiddlewareOfTheConnectionsLogsToTheDatabaseChannel(): void
    {
        self::definitions();
        self::assertArrayHasKey(TimeoutMiddleware::class, self::$definitions);

        // The arguments of the built container are positional: (timeouts, web, logger).
        $logger = self::$definitions[TimeoutMiddleware::class]->getArgument(2);
        self::assertInstanceOf(Reference::class, $logger);
        self::assertSame('monolog.logger.database', (string) $logger);
    }

    private static function definitions(): void
    {
        if ([] === self::$definitions) {
            self::$definitions = ConfigurationOfEnvironment::definitions('prod');
        }
    }
}
