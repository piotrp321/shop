<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared;

use App\Shared\Domain\Exception\TryAgainLater;
use App\Tests\Integration\Shared\RateLimit\ConfigurationOfEnvironment;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/**
 * A 503 that asks the client to come back later ({@see TryAgainLater}: no free search place, a search that cannot answer
 * now, the busy fallback of the panel) is logged by the framework at `info`, as the `prod` container is built from
 * config/ (docs/features/overload-protection/spec.md, R2 and R5). At the default level (critical, with its trace) every
 * refused request would set off the `fingers_crossed` buffer and write up to 50 lines while the pod sheds load; its cause
 * is the event `search_unavailable` of its own channel.
 *
 * Each test runs in its own process: the compiled container of an environment would stay in the memory of the suite.
 */
#[RunTestsInSeparateProcesses]
final class TryAgainLaterLogLevelConfigurationTest extends TestCase
{
    public function testTheFrameworkLogsATryAgainLaterAtInfoWithoutChangingItsStatus(): void
    {
        $listener = ConfigurationOfEnvironment::definitions('prod')['exception_listener'];
        $mapping = $listener->getArgument(3);

        self::assertIsArray($mapping);
        self::assertArrayHasKey(TryAgainLater::class, $mapping);
        self::assertIsArray($mapping[TryAgainLater::class]);
        self::assertSame('info', $mapping[TryAgainLater::class]['log_level'] ?? null);
        self::assertNull($mapping[TryAgainLater::class]['status_code'] ?? null, 'the status stays the one of ProblemDetailsSubscriber');
    }
}
