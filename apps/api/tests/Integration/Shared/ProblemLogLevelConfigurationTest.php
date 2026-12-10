<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Pricing\Domain\Tax\TaxClassWithoutRate;
use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\InvalidInput;
use App\Shared\Domain\Exception\NotFound;
use App\Shared\Domain\Exception\ProblemException;
use App\Shared\Domain\Exception\TooManyRequests;
use App\Shared\Domain\Exception\TryAgainLater;
use App\Shared\Domain\Exception\Unavailable;
use App\Tests\Integration\Shared\RateLimit\ConfigurationOfEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\EventListener\ErrorListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * The level at which the framework logs an exception of the project, with the mapping of the `prod` container as it is
 * built from config/. A 4xx answer mapped from the domain (404, 409, 422, 429) and a 503 that asks the client to come
 * back later ({@see TryAgainLater}, docs/features/overload-protection/spec.md, R2 and R5) are expected outcomes of
 * requests, logged at `info`: at the default level (critical, with its trace) every refused request would set off the
 * `fingers_crossed` buffer. Any other 503 (a dependency down) stays critical. The status stays that of
 * ProblemDetailsSubscriber.
 *
 * Each test runs in its own process: the compiled container of an environment would stay in the memory of the suite.
 */
#[RunTestsInSeparateProcesses]
final class ProblemLogLevelConfigurationTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function exceptions(): iterable
    {
        yield 'not found' => ['not-found', 'info'];
        yield 'conflict' => ['conflict', 'info'];
        yield 'invalid input' => ['invalid-input', 'info'];
        yield 'too many requests' => ['too-many-requests', 'info'];
        yield 'problem of no known kind' => ['problem', 'info'];
        yield 'try again later' => ['try-again-later', 'info'];
        yield 'unavailable' => ['unavailable', 'critical'];
        yield 'tax class without a rate' => ['no-rate', 'critical'];
        yield 'error outside the project' => ['logic', 'critical'];
    }

    #[DataProvider('exceptions')]
    public function testTheFrameworkLogsAnExceptionOfTheProjectAtTheLevelOfItsKind(string $kind, string $level): void
    {
        $exception = match ($kind) {
            'not-found' => new class('x') extends \DomainException implements NotFound {},
            'conflict' => new class('x') extends \DomainException implements Conflict {},
            'invalid-input' => new class('x') extends \DomainException implements InvalidInput {},
            'too-many-requests' => new class('x') extends \DomainException implements TooManyRequests {},
            'problem' => new class('x') extends \DomainException implements ProblemException {},
            'try-again-later' => new class('x') extends \RuntimeException implements TryAgainLater {
                public function retryAfterSeconds(): int
                {
                    return 1;
                }
            },
            'unavailable' => new class('x') extends \RuntimeException implements Unavailable {},
            'no-rate' => new TaxClassWithoutRate(),
            default => new \LogicException('x'),
        };
        $mapping = ConfigurationOfEnvironment::definitions('prod')['exception_listener']->getArgument(3);
        self::assertIsArray($mapping);
        foreach ([TryAgainLater::class, Unavailable::class, ProblemException::class] as $class) {
            self::assertIsArray($mapping[$class] ?? null);
            self::assertNull($mapping[$class]['status_code'] ?? null, 'the status stays the one of ProblemDetailsSubscriber');
        }

        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $levels = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                \assert(\is_string($level));
                $this->levels[] = $level;
            }
        };
        $kernel = $this->createStub(HttpKernelInterface::class);
        /** @var array<class-string, array{log_level: string|null, status_code: int<100, 599>|null, log_channel: string|null}> $mapping the mapping as the framework builds it */
        $listener = new ErrorListener(null, $logger, false, $mapping);

        $listener->logKernelException(new ExceptionEvent($kernel, new Request(), HttpKernelInterface::MAIN_REQUEST, $exception));

        self::assertSame([$level], $logger->levels);
    }
}
