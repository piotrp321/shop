<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog\Search;

use App\Catalog\Application\Search\ProductSearchIndexRebuilder;
use App\Catalog\Infrastructure\Search\ElasticsearchSearchIndexMaintenance;
use App\Catalog\Infrastructure\Search\IndexFirstBackofficeProductSource;
use App\Catalog\Infrastructure\Search\SlottedProductSearch;
use App\Ordering\Infrastructure\Concurrency\PanelQuerySlots;
use App\Tests\Integration\Shared\RateLimit\ConfigurationOfEnvironment;
use Monolog\Handler\FingersCrossedHandler;
use Monolog\Handler\StreamHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The logs of the search that must be written also when the request or command ends without an error, as the `prod`
 * container is built from config/: each in its own channel, written to stderr as JSON outside the `fingers_crossed`
 * buffer (which keeps the logs of failed requests only), and used by every service that logs it.
 *
 * - `search_rebuild`: progress and retries of the index rebuild (docs/features/search/spec.md), from `info` up;
 * - `search_availability`: the event `search_unavailable` of the listings and of the product list of the panel
 *   (docs/features/overload-protection/spec.md, R5), from `warning` up; a list that falls back to the database answers 200;
 * - `panel_availability`: the event `panel_query_refused` of the expensive lists of the panel (R4, R5), from `warning` up.
 *
 * Each test runs in its own process: the compiled container of an environment would stay in the memory of the suite.
 */
#[RunTestsInSeparateProcesses]
final class SearchLogChannelsConfigurationTest extends TestCase
{
    /** @var array<string, Definition>|null */
    private static ?array $definitions = null;

    /**
     * @return iterable<string, array{string, string, list<class-string>}>
     */
    public static function channels(): iterable
    {
        yield 'rebuild' => ['search_rebuild', 'info', [ProductSearchIndexRebuilder::class, ElasticsearchSearchIndexMaintenance::class]];
        yield 'availability' => ['search_availability', 'warning', [SlottedProductSearch::class, IndexFirstBackofficeProductSource::class]];
        yield 'panel availability' => ['panel_availability', 'warning', [PanelQuerySlots::class]];
    }

    /**
     * @param list<class-string> $services
     */
    #[DataProvider('channels')]
    public function testInProductionTheChannelGoesToStderrOutsideTheBuffer(string $channel, string $level, array $services): void
    {
        $definitions = self::definitions();
        $logger = 'monolog.logger.'.$channel;
        self::assertNotSame([], $services);
        self::assertArrayHasKey($logger, $definitions);
        $handlers = self::handlersOf($definitions[$logger]);

        $streams = array_values(array_filter($handlers, static fn (string $id): bool => StreamHandler::class === $definitions[$id]->getClass()));
        self::assertCount(1, $streams, 'one stream handler for the channel');
        $stream = $definitions[$streams[0]];
        self::assertSame('php://stderr', $stream->getArgument(0));
        self::assertSame($level, $stream->getArgument(1), 'from the level '.$level.' up');
        self::assertContains(['setFormatter', 'monolog.formatter.json'], self::calls($stream), 'JSON lines');

        foreach ($handlers as $id) {
            self::assertNotSame(FingersCrossedHandler::class, $definitions[$id]->getClass(), 'the buffer does not take the channel');
        }
        self::assertContains(FingersCrossedHandler::class, array_map(static fn (string $id): ?string => $definitions[$id]->getClass(), self::handlersOf($definitions['monolog.logger'])), 'the other channels keep the buffer');
        self::assertNotContains($streams[0], self::handlersOf($definitions['monolog.logger']), 'the other channels do not use the handler');
    }

    /**
     * @param list<class-string> $services
     */
    #[DataProvider('channels')]
    public function testEveryServiceThatLogsTheChannelGetsItsLogger(string $channel, string $level, array $services): void
    {
        $definitions = self::definitions();

        foreach ($services as $class) {
            $loggers = array_filter(
                $definitions[$class]->getArguments(),
                static fn (mixed $argument): bool => $argument instanceof Reference && 'monolog.logger.'.$channel === (string) $argument,
            );
            self::assertCount(1, $loggers, $class.' logs to the '.$channel.' channel');
        }
    }

    /**
     * @return list<string> the ids of the handlers pushed to the logger
     */
    private static function handlersOf(Definition $logger): array
    {
        $handlers = [];
        foreach (self::calls($logger) as [$method, $reference]) {
            if ('pushHandler' === $method) {
                $handlers[] = $reference;
            }
        }

        return $handlers;
    }

    /**
     * @return list<array{string, string}> the method calls of the definition: the method and its first argument as a string
     *                                     (the id of a reference)
     */
    private static function calls(Definition $definition): array
    {
        $calls = [];
        foreach ($definition->getMethodCalls() as $call) {
            self::assertIsArray($call);
            [$method, $arguments] = $call + [1 => []];
            self::assertIsString($method);
            self::assertIsArray($arguments);
            $first = $arguments[0] ?? '';
            $calls[] = [$method, $first instanceof Reference ? (string) $first : (\is_scalar($first) ? (string) $first : get_debug_type($first))];
        }

        return $calls;
    }

    /**
     * @return array<string, Definition>
     */
    private static function definitions(): array
    {
        return self::$definitions ??= ConfigurationOfEnvironment::definitions('prod');
    }
}
