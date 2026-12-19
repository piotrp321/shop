<?php

declare(strict_types=1);

namespace App\Tests\Unit\Bin;

use PHPUnit\Framework\TestCase;

/**
 * Runs bin/seed-demo from a temporary copy next to a fake bin/console that logs its arguments, so no real seed runs.
 * The script finds the console relative to itself, which is what lets the copy pick up the fake.
 */
final class SeedDemoScriptTest extends TestCase
{
    private const SEEDS = [
        'catalog:seed-demo',
        'content:seed-demo',
        'pricing:seed-demo',
        'delivery:seed-demo',
        'payment-simulator:seed-demo',
        'payment:seed-demo',
        'ordering:seed-demo',
        'invoicing:seed-demo',
        'review:seed-demo',
        'inventory:seed-demo',
        'backoffice:seed-demo',
    ];

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/seed-demo-test-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/bin', 0o700, true);
        copy(\dirname(__DIR__, 3).'/bin/seed-demo', $this->dir.'/bin/seed-demo');
        copy(\dirname(__DIR__, 3).'/bin/demo-traffic-hold.sh', $this->dir.'/bin/demo-traffic-hold.sh');
        chmod($this->dir.'/bin/seed-demo', 0o700);

        // Logs the arguments of every call; fails the call named in FAKE_FAIL_ON (the command name is the first argument).
        // The lock of the demo traffic is held like the real command does (`held`, then it waits to be stopped), its call
        // logged apart; every other call records whether the holder runs, and the call named in FAKE_DROP_LOCK_ON ends it.
        file_put_contents($this->dir.'/bin/console', <<<'SH'
            #!/bin/sh
            dir="$(dirname "$0")"
            if [ "$*" = demo-traffic:hold ]; then
                echo "$$" > "$dir/hold.pid"
                echo held
                exec sleep 60
            fi
            [ -s "$dir/hold.pid" ] && kill -0 "$(cat "$dir/hold.pid")" 2>/dev/null || echo "$*" >> "$dir/unheld.log"
            [ "${FAKE_DROP_LOCK_ON:-}" != "$1" ] || { kill "$(cat "$dir/hold.pid")"; while [ -e "/proc/$(cat "$dir/hold.pid")" ] && ! grep -q ') Z' "/proc/$(cat "$dir/hold.pid")/stat" 2>/dev/null; do sleep 0.05; done; }
            echo "$*" >> "$dir/calls.log"
            if [ "${FAKE_FAIL_ON:-}" = "$1" ]; then
                echo "boom in $1" >&2
                exit 3
            fi
            SH);
        chmod($this->dir.'/bin/console', 0o700);
    }

    protected function tearDown(): void
    {
        if (file_exists($this->dir.'/bin/hold.pid')) {
            posix_kill((int) file_get_contents($this->dir.'/bin/hold.pid'), \SIGKILL);
        }
        foreach (glob($this->dir.'/bin/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir.'/bin');
        rmdir($this->dir);
    }

    public function testRunsTheSeedsThenTheReindexTheSitemapAndThePurgeInTheOrderOfMakeSeed(): void
    {
        [$code] = $this->runScript(['APP_ENV' => 'dev']);

        self::assertSame(0, $code);
        self::assertSame([...self::SEEDS, 'catalog:reindex', 'catalog:sitemap:generate', 'storefront:cache:purge-all'], $this->calls());
    }

    public function testEveryCallRunsUnderTheLockOfTheDemoTrafficReleasedAtTheEnd(): void
    {
        [$code] = $this->runScript(['APP_ENV' => 'dev']);

        self::assertSame(0, $code);
        self::assertFileDoesNotExist($this->dir.'/bin/unheld.log');
        self::assertFalse(posix_kill((int) file_get_contents($this->dir.'/bin/hold.pid'), 0), 'The script stops the holder at its end.');
    }

    public function testALostLockStopsTheScriptBeforeTheNextSeed(): void
    {
        [$code, $stderr] = $this->runScript(['APP_ENV' => 'dev', 'FAKE_DROP_LOCK_ON' => 'pricing:seed-demo']);

        self::assertNotSame(0, $code);
        self::assertStringContainsString('The lock of the demo traffic runs is lost', $stderr);
        self::assertSame(\array_slice(self::SEEDS, 0, 3), $this->calls());
    }

    public function testALostLockStopsTheScriptAfterAFinalStep(): void
    {
        [$code, $stderr] = $this->runScript(['APP_ENV' => 'dev', 'FAKE_DROP_LOCK_ON' => 'catalog:reindex']);

        self::assertNotSame(0, $code);
        self::assertStringContainsString('The lock of the demo traffic runs is lost', $stderr);
        self::assertSame([...self::SEEDS, 'catalog:reindex'], $this->calls());
    }

    public function testForTheGeneratorALostLockOfTheGeneratorStopsTheScriptBeforeTheNextSeed(): void
    {
        // The holder of bin/generate-demo: not a child of the script, which gets its pid.
        $holder = proc_open(['/bin/sh', $this->dir.'/bin/console', 'demo-traffic:hold'], [1 => ['pipe', 'w']], $pipes, $this->dir);
        self::assertIsResource($holder);
        self::assertSame('held', trim((string) fgets($pipes[1])));

        [$code, $stderr] = $this->runScript(
            ['APP_ENV' => 'prod', 'FAKE_DROP_LOCK_ON' => 'pricing:seed-demo', 'DEMO_TRAFFIC_HOLD_PID' => trim((string) file_get_contents($this->dir.'/bin/hold.pid'))],
            ['--generator', '--force-reset'],
        );
        proc_close($holder);

        self::assertNotSame(0, $code);
        self::assertStringContainsString('The lock of the demo traffic runs is lost', $stderr);
        self::assertSame(['catalog:seed-demo --force-reset --generator', 'content:seed-demo --force-reset', 'pricing:seed-demo --force-reset'], $this->calls());
    }

    public function testForTheGeneratorOnlyTheSeedsRunAndTheCatalogSeedGetsTheOption(): void
    {
        [$code] = $this->runScript(['APP_ENV' => 'prod'], ['--generator', '--force-reset']);

        self::assertSame(0, $code);
        self::assertSame(
            [
                'catalog:seed-demo --force-reset --generator',
                ...array_map(static fn (string $seed): string => $seed.' --force-reset', \array_slice(self::SEEDS, 1)),
            ],
            $this->calls(),
        );
        self::assertFileDoesNotExist($this->dir.'/bin/hold.pid', 'bin/generate-demo holds the lock itself.');
    }

    public function testAnUnknownArgumentIsRefusedBeforeAnythingRuns(): void
    {
        [$code] = $this->runScript(['APP_ENV' => 'dev'], ['--other']);

        self::assertSame(2, $code);
        self::assertFileDoesNotExist($this->dir.'/bin/calls.log');
    }

    public function testPassesForceResetToTheSeedsOnlyWhenGivenAndNeverAddsItItself(): void
    {
        [$code] = $this->runScript(['APP_ENV' => 'prod'], ['--force-reset']);

        self::assertSame(0, $code);
        self::assertSame(
            [
                ...array_map(static fn (string $seed): string => $seed.' --force-reset', self::SEEDS),
                'catalog:reindex',
                'catalog:sitemap:generate',
                'storefront:cache:purge-all',
            ],
            $this->calls(),
        );
    }

    public function testDoesNotAddForceResetByItself(): void
    {
        foreach ([['APP_ENV' => 'prod'], ['APP_ENV' => 'test'], []] as $env) {
            file_exists($this->dir.'/bin/calls.log') && unlink($this->dir.'/bin/calls.log');

            [$code] = $this->runScript($env);

            self::assertSame(0, $code);
            foreach ($this->calls() as $call) {
                self::assertStringNotContainsString('--force-reset', $call);
            }
        }
    }

    public function testAFailingSeedStopsTheScriptWithANonZeroCodeAndRunsNothingAfterIt(): void
    {
        [$code, $stderr] = $this->runScript(['APP_ENV' => 'prod', 'FAKE_FAIL_ON' => 'payment:seed-demo'], ['--force-reset']);

        self::assertSame(3, $code);
        self::assertStringContainsString('boom in payment:seed-demo', $stderr);
        self::assertSame(
            ['catalog:seed-demo --force-reset', 'content:seed-demo --force-reset', 'pricing:seed-demo --force-reset', 'delivery:seed-demo --force-reset', 'payment-simulator:seed-demo --force-reset', 'payment:seed-demo --force-reset'],
            $this->calls(),
        );
    }

    public function testAFailingPurgeStopsTheScript(): void
    {
        [$code] = $this->runScript(['APP_ENV' => 'dev', 'FAKE_FAIL_ON' => 'storefront:cache:purge-all']);

        self::assertSame(3, $code);
        self::assertSame([...self::SEEDS, 'catalog:reindex', 'catalog:sitemap:generate', 'storefront:cache:purge-all'], $this->calls());
    }

    /**
     * @param array<string, string> $env
     * @param list<string>          $arguments
     *
     * @return array{int, string} exit code and standard error
     */
    private function runScript(array $env, array $arguments = []): array
    {
        $process = proc_open(
            ['/bin/sh', $this->dir.'/bin/seed-demo', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->dir,
            ['PATH' => '/usr/local/bin:/usr/bin:/bin', ...$env],
        );
        self::assertIsResource($process);
        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stderr];
    }

    /**
     * @return list<string>
     */
    private function calls(): array
    {
        $log = file_get_contents($this->dir.'/bin/calls.log');

        return false === $log ? [] : explode("\n", trim($log));
    }
}
