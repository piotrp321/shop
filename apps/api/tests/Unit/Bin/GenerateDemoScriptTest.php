<?php

declare(strict_types=1);

namespace App\Tests\Unit\Bin;

use App\Tests\Support\Monotonic;
use PHPUnit\Framework\TestCase;

/**
 * Runs bin/generate-demo from a temporary copy next to a fake bin/console and a fake bin/seed-demo that log their
 * arguments, so no real step runs. The script finds both relative to itself, which lets the copy pick up the fakes.
 * The fake console fails a call whose arguments contain FAKE_FAIL_ON and, for a call that contains FAKE_HANG_ON, records
 * its process id and waits (a part that has to be stopped by the script).
 */
final class GenerateDemoScriptTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/generate-demo-test-'.bin2hex(random_bytes(6));
        mkdir($this->dir.'/bin', 0o700, true);
        copy(\dirname(__DIR__, 3).'/bin/generate-demo', $this->dir.'/bin/generate-demo');
        copy(\dirname(__DIR__, 3).'/bin/demo-traffic-hold.sh', $this->dir.'/bin/demo-traffic-hold.sh');
        chmod($this->dir.'/bin/generate-demo', 0o700);

        file_put_contents($this->dir.'/bin/console', <<<'SH'
            #!/bin/sh
            echo "$*" >> "$(dirname "$0")/calls.log"
            if [ -n "${FAKE_HANG_ON:-}" ] && case "$*" in *"$FAKE_HANG_ON"*) true;; *) false;; esac; then
                echo "$$" >> "$(dirname "$0")/hung.log"
                exec sleep 60
            fi
            if [ -n "${FAKE_FAIL_ON:-}" ] && case "$*" in *"$FAKE_FAIL_ON"*) true;; *) false;; esac; then
                echo "boom in $*" >&2
                exit "${FAKE_FAIL_CODE:-3}"
            fi
            SH);
        chmod($this->dir.'/bin/console', 0o700);
        file_put_contents($this->dir.'/bin/seed-demo', <<<'SH'
            #!/bin/sh
            echo "seed-demo $*" >> "$(dirname "$0")/calls.log"
            if [ "${FAKE_FAIL_ON:-}" = "seed-demo" ]; then
                echo "boom in seed-demo" >&2
                exit 4
            fi
            SH);
        chmod($this->dir.'/bin/seed-demo', 0o700);
    }

    protected function tearDown(): void
    {
        if (file_exists($this->dir.'/bin/hold.pid')) {
            posix_kill((int) file_get_contents($this->dir.'/bin/hold.pid'), \SIGKILL);
        }
        foreach (file_exists($this->dir.'/bin/hung.log') ? explode("\n", trim((string) file_get_contents($this->dir.'/bin/hung.log'))) : [] as $pid) {
            '' !== $pid && posix_kill((int) $pid, \SIGKILL);
        }
        foreach (glob($this->dir.'/bin/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir.'/bin');
        rmdir($this->dir);
    }

    public function testRunsTheStepsInTheOrderOfTheSpecification(): void
    {
        [$code] = $this->runScript(['--profile=small', '--anchor=2026-11-17T00:00:00Z', '--processes=2'], ['APP_ENV' => 'dev', ...self::PHOTO_VARIABLES]);

        self::assertSame(0, $code);
        $all = $this->calls();
        $common = '--demo-profile=small --anchor=2026-11-17T00:00:00Z';
        // The photos and the read models run beside the other steps, so their place among the calls is not fixed (below).
        $calls = array_values(array_filter($all, static fn (string $call): bool => !str_starts_with($call, 'demo-data:photos') && !str_starts_with($call, 'ordering:read-models:rebuild')));
        self::assertSame('demo-data:products '.$common.' --list-parts', $calls[0], 'The options are checked before anything is deleted.');
        self::assertSame('demo-data:order-numbers '.$common, $calls[1], 'The sequence of the order numbers moves before the reset, so no order of the open shop gets a number of the generator.');
        self::assertSame('seed-demo --generator', $calls[2]);
        self::assertSame('demo-data:categories '.$common, $calls[3]);
        self::assertSame('demo-data:promotions '.$common, $calls[4], 'The promotions need no product in the tables.');
        $workers = \array_slice($calls, 5, 2);
        sort($workers);
        self::assertSame(['demo-data:products '.$common.' --worker=0 --workers=2', 'demo-data:products '.$common.' --worker=1 --workers=2'], $workers, 'The prices are written by the products step.');
        $orderWorkers = \array_slice($calls, 7, 2);
        sort($orderWorkers);
        self::assertSame(['demo-data:orders '.$common.' --worker=0 --workers=2', 'demo-data:orders '.$common.' --worker=1 --workers=2'], $orderWorkers);
        self::assertSame(
            // The statistics of the orders are refreshed before the steps that join them, and of every table at the end.
            ['demo-data:analyze', 'demo-data:stock '.$common, 'demo-data:invoices '.$common, 'demo-data:addresses '.$common, 'demo-data:reviews '.$common, 'demo-data:staff-access '.$common, 'demo-data:analyze', 'catalog:reindex --async --wait --no-debug', 'catalog:sitemap:generate', 'storefront:cache:purge-all', 'backoffice:transfers:seed-demo'],
            \array_slice($calls, 9),
            'The script does not verify the data.',
        );

        $photos = array_search('demo-data:photos '.$common, $all, true);
        self::assertIsInt($photos);
        self::assertGreaterThan(array_search('seed-demo --generator', $all, true), $photos, 'The upload starts after the reset and the seed, like the other steps that need the seed.');
        // The upload starts in the background before the promotions, but its call can be logged after any later step: only the
        // wait before ANALYZE bounds it (that it runs beside the other steps is the next test).
        self::assertLessThan(array_search('demo-data:analyze', $all, true) + 1 + array_search('demo-data:analyze', \array_slice($all, array_search('demo-data:analyze', $all, true) + 1), true), $photos, 'The upload is awaited before the last ANALYZE.');
        $rebuild = array_search('ordering:read-models:rebuild --no-debug', $all, true);
        self::assertIsInt($rebuild);
        self::assertGreaterThan(array_search('demo-data:orders '.$common.' --worker=1 --workers=2', $all, true), $rebuild);
        self::assertLessThan(array_search('catalog:sitemap:generate', $all, true), $rebuild);
    }

    public function testTheLockOfTheDemoTrafficIsHeldFromBeforeTheFirstChangeToTheEnd(): void
    {
        file_put_contents($this->dir.'/bin/console', <<<'SH'
            #!/bin/sh
            dir="$(dirname "$0")"
            if [ "$*" = demo-traffic:hold ]; then
                echo "$$" > "$dir/hold.pid"
                sleep 1
                echo held
                exec sleep 60
            fi
            # Every step after the options and the photo pool runs only while the lock is held.
            case "$*" in
                *--list-parts*|*--preflight*) ;;
                *) [ -s "$dir/hold.pid" ] && kill -0 "$(cat "$dir/hold.pid")" || echo "$*" >> "$dir/unheld.log" ;;
            esac
            echo "$*" >> "$dir/calls.log"
            SH);

        [$code] = $this->runScript(['--processes=1'], ['APP_ENV' => 'dev', ...self::PHOTO_VARIABLES]);

        self::assertSame(0, $code);
        self::assertFileDoesNotExist($this->dir.'/bin/unheld.log');
        self::assertFalse(posix_kill((int) file_get_contents($this->dir.'/bin/hold.pid'), 0), 'The script stops the holder at its end.');

        // A holder that dies before it holds the lock stops the script before anything is deleted.
        unlink($this->dir.'/bin/calls.log');
        unlink($this->dir.'/bin/hold.pid');
        file_put_contents($this->dir.'/bin/console', str_replace('sleep 1', 'echo "no database" >&2; exit 1', (string) file_get_contents($this->dir.'/bin/console')));
        [$code, $stderr] = $this->runScript(['--processes=1'], ['APP_ENV' => 'dev', ...self::PHOTO_VARIABLES]);

        self::assertSame(1, $code);
        self::assertStringContainsString('no database', $stderr);
        self::assertSame(['check', 'demo-data:photos'], $this->names());
    }

    public function testALostLockStopsTheScriptAfterTheStepItWasLostIn(): void
    {
        file_put_contents($this->dir.'/bin/console', <<<'SH'
            #!/bin/sh
            dir="$(dirname "$0")"
            if [ "$*" = demo-traffic:hold ]; then
                echo "$$" > "$dir/hold.pid"
                echo held
                exec sleep 60
            fi
            echo "$*" >> "$dir/calls.log"
            # The connection of the holder ends during the categories step.
            case "$*" in demo-data:categories*) kill "$(cat "$dir/hold.pid")"; while [ -e "/proc/$(cat "$dir/hold.pid")" ] && ! grep -q ') Z' "/proc/$(cat "$dir/hold.pid")/stat" 2>/dev/null; do sleep 0.05; done ;; esac
            SH);

        [$code, $stderr] = $this->runScript(['--processes=1'], ['APP_ENV' => 'dev', ...self::PHOTO_VARIABLES]);

        self::assertSame(1, $code);
        self::assertStringContainsString('The lock of the demo traffic runs is lost', $stderr);
        self::assertContains('demo-data:categories', $this->names());
        self::assertNotContains('demo-data:promotions', $this->names(), 'Nothing runs after the step the lock was lost in.');
    }

    public function testTheLockIsReleasedOnlyAfterTheBackgroundStepsAreStopped(): void
    {
        file_put_contents($this->dir.'/bin/console', <<<'SH'
            #!/bin/sh
            dir="$(dirname "$0")"
            if [ "$*" = demo-traffic:hold ]; then
                echo "$$" > "$dir/hold.pid"
                echo held
                exec sleep 60
            fi
            echo "$*" >> "$dir/calls.log"
            case "$*" in
                *--list-parts*|*--preflight*) ;;
                # The upload in the background runs until the script stops it, and notes whether the lock is still held then.
                demo-data:photos*)
                    trap 'kill -0 "$(cat "$dir/hold.pid")" 2>/dev/null && touch "$dir/held.when.stopped"; exit 143' TERM
                    while :; do sleep 0.1; done
                    ;;
                demo-data:promotions*) echo "boom in $*" >&2; exit 3 ;;
            esac
            SH);

        [$code] = $this->runScript(['--processes=1'], ['APP_ENV' => 'dev', ...self::PHOTO_VARIABLES]);

        self::assertSame(3, $code);
        self::assertFileExists($this->dir.'/bin/held.when.stopped');
        self::assertFalse(posix_kill((int) file_get_contents($this->dir.'/bin/hold.pid'), 0), 'The script stops the holder at its end.');
    }

    public function testEveryStepLogsItsStartAndItsEndWithTheDurationAndAFailureItsCode(): void
    {
        [, , $stdout] = $this->runScript(['--processes=1'], ['APP_ENV' => 'dev', ...self::PHOTO_VARIABLES]);

        $time = '\\[generate-demo \\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}Z\\] ';
        foreach (['seed-demo', 'demo-data:products', 'demo-data:orders', 'demo-data:stock', 'catalog:reindex', 'catalog:sitemap:generate'] as $step) {
            self::assertMatchesRegularExpression('/^'.$time.preg_quote($step, '/').': started$/m', $stdout);
            self::assertMatchesRegularExpression('/^'.$time.preg_quote($step, '/').': finished in \\d+ s$/m', $stdout);
        }
        self::assertMatchesRegularExpression('/^'.$time.'photos: started in the background$/m', $stdout);
        self::assertMatchesRegularExpression('/^'.$time.'rebuild: finished in \\d+ s$/m', $stdout);

        unlink($this->dir.'/bin/calls.log');
        [$code, , $stdout] = $this->runScript(['--processes=1'], ['APP_ENV' => 'dev', 'FAKE_FAIL_ON' => 'demo-data:invoices', 'FAKE_FAIL_CODE' => '5', ...self::PHOTO_VARIABLES]);

        self::assertSame(5, $code);
        self::assertMatchesRegularExpression('/^'.$time.'demo-data:invoices: failed with code 5 after \\d+ s$/m', $stdout);
        self::assertStringNotContainsString('demo-data:addresses', $stdout);
    }

    public function testThePhotosAndTheReadModelsRunBesideTheOtherStepsAndAreAwaited(): void
    {
        // Each background step waits for a foreground step that comes later: it can only end when it runs beside them.
        file_put_contents($this->dir.'/bin/console', <<<'SH'
            #!/bin/sh
            dir="$(dirname "$0")"
            echo "$*" >> "$dir/calls.log"
            wait_for() { n=0; while [ ! -e "$dir/$1" ]; do n=$((n + 1)); [ "$n" -gt 100 ] && exit 9; sleep 0.05; done; }
            case "$*" in
                demo-data:photos*--preflight) ;;
                demo-data:photos*) wait_for stock.ran; sleep 0.5; touch "$dir/photos.done" ;;
                demo-data:stock*) touch "$dir/stock.ran" ;;
                demo-data:analyze*) [ ! -e "$dir/photos.done" ] || touch "$dir/analyze.after.photos" ;;
                ordering:read-models:rebuild*) wait_for reindex.ran; sleep 0.5; touch "$dir/rebuild.done" ;;
                catalog:reindex*) touch "$dir/reindex.ran" ;;
                catalog:sitemap:generate*) [ -e "$dir/rebuild.done" ] && touch "$dir/sitemap.after.rebuild" ;;
            esac
            SH);

        [$code, $stderr] = $this->runScript(['--processes=1'], ['APP_ENV' => 'dev', ...self::PHOTO_VARIABLES]);

        self::assertSame(0, $code, $stderr);
        self::assertFileExists($this->dir.'/bin/analyze.after.photos', 'ANALYZE waits for the photos.');
        self::assertFileExists($this->dir.'/bin/sitemap.after.rebuild', 'The sitemap files wait for the read models.');
        foreach (['stock.ran', 'photos.done', 'analyze.after.photos', 'reindex.ran', 'rebuild.done', 'sitemap.after.rebuild'] as $marker) {
            unlink($this->dir.'/bin/'.$marker);
        }
    }

    public function testAFailingPhotosStepStopsTheScriptBeforeAnalyze(): void
    {
        [$code, $stderr] = $this->runScript(['--processes=1'], ['APP_ENV' => 'dev', 'FAKE_FAIL_ON' => 'demo-data:photos', ...self::PHOTO_VARIABLES]);

        self::assertSame(3, $code);
        self::assertStringContainsString('boom in demo-data:photos', $stderr);
        $names = $this->names();
        // The failure is noticed between the steps, so the steps before ANALYZE may have run, but never ANALYZE and the rest.
        foreach (['demo-data:analyze', 'catalog:reindex', 'catalog:sitemap:generate', 'storefront:cache:purge-all'] as $later) {
            self::assertNotContains($later, $names);
        }
    }

    public function testAFailingReadModelRebuildStopsTheScriptBeforeTheSitemapFiles(): void
    {
        [$code, $stderr] = $this->runScript(['--processes=1'], ['APP_ENV' => 'dev', 'FAKE_FAIL_ON' => 'ordering:read-models:rebuild', 'FAKE_FAIL_CODE' => '6', ...self::PHOTO_VARIABLES]);

        self::assertSame(6, $code);
        self::assertStringContainsString('boom in ordering:read-models:rebuild', $stderr);
        $names = $this->names();
        self::assertNotContains('catalog:sitemap:generate', $names);
        self::assertNotContains('storefront:cache:purge-all', $names);
    }

    public function testAFailingStepStopsABackgroundStepThatIsStillRunning(): void
    {
        $started = Monotonic::seconds();

        [$code, $stderr] = $this->runScript(
            ['--processes=1'],
            ['APP_ENV' => 'dev', 'FAKE_FAIL_ON' => 'demo-data:orders', 'FAKE_FAIL_CODE' => '8', ...self::PHOTO_VARIABLES],
            // The upload would run for a minute: the script has to stop them.
            hang: 'demo-data:photos',
        );

        self::assertSame(8, $code);
        self::assertStringContainsString('boom in demo-data:orders', $stderr);
        self::assertLessThan(20.0, Monotonic::seconds() - $started, 'The script waited for the upload.');
        $hung = file_exists($this->dir.'/bin/hung.log') ? array_filter(explode("\n", trim((string) file_get_contents($this->dir.'/bin/hung.log')))) : [];
        self::assertCount(1, $hung, 'The upload had started.');
        foreach ($hung as $pid) {
            self::assertFalse(posix_kill((int) $pid, 0), 'The upload with process id '.$pid.' is still running.');
        }
    }

    public function testTheDefaultsAreTheSmallProfileFourProcessesAndTheStartOfTheCurrentUtcDay(): void
    {
        [$code] = $this->runScript([], ['APP_ENV' => 'dev', ...self::PHOTO_VARIABLES]);

        self::assertSame(0, $code);
        $calls = $this->calls();
        $workers = array_values(array_filter($calls, static fn (string $call): bool => str_starts_with($call, 'demo-data:products') && !str_contains($call, '--list-parts')));
        self::assertCount(4, $workers);
        $categories = array_values(array_filter($calls, static fn (string $call): bool => str_starts_with($call, 'demo-data:categories')));
        self::assertCount(1, $categories);
        self::assertMatchesRegularExpression('/^demo-data:categories --demo-profile=small --anchor=\d{4}-\d{2}-\d{2}T00:00:00Z$/D', $categories[0]);
        self::assertSame(1, preg_match('/--anchor=(\S+)/', $categories[0], $anchor));
        // Every step that takes the options gets the same anchor, taken once.
        foreach (array_filter($calls, static fn (string $call): bool => str_starts_with($call, 'demo-data:') && 'demo-data:analyze' !== $call) as $call) {
            self::assertStringContainsString('--anchor='.$anchor[1], $call);
        }
        foreach ($workers as $worker) {
            self::assertStringContainsString('--workers=4', $worker);
        }
    }

    public function testThePartsRunInParallel(): void
    {
        // Every part waits for the others: they can only all finish when they run at the same time.
        file_put_contents($this->dir.'/bin/console', <<<'SH'
            #!/bin/sh
            echo "$*" >> "$(dirname "$0")/calls.log"
            case "$*" in
                *--list-parts*) ;;
                demo-data:products*)
                    touch "$(dirname "$0")/started.$$"
                    n=0
                    while [ "$(ls "$(dirname "$0")" | grep -c '^started\.')" -lt 3 ]; do
                        n=$((n + 1)); [ "$n" -gt 100 ] && exit 9
                        sleep 0.1
                    done
                    ;;
            esac
            SH);

        [$code] = $this->runScript(['--processes=3'], ['APP_ENV' => 'dev', ...self::PHOTO_VARIABLES]);

        self::assertSame(0, $code);
        foreach (glob($this->dir.'/bin/started.*') ?: [] as $file) {
            unlink($file);
        }
    }

    public function testNoStepGetsForceResetAndProdWithoutItIsRefused(): void
    {
        [$code, $stderr] = $this->runScript([], ['APP_ENV' => 'prod']);

        self::assertNotSame(0, $code);
        self::assertStringContainsString('--force-reset', $stderr);
        self::assertSame([], $this->calls(), 'Nothing runs when the script refuses.');
    }

    public function testProdWithForceResetRunsEverything(): void
    {
        [$code] = $this->runScript(['--force-reset', '--processes=1'], ['APP_ENV' => 'prod', ...self::PHOTO_VARIABLES]);

        self::assertSame(0, $code);
        $calls = $this->calls();
        self::assertSame('seed-demo --generator --force-reset', $calls[3]);
        self::assertContains('storefront:cache:purge-all', $calls);
        self::assertNotContains('demo-data:verify', $this->names());
    }

    public function testForceResetIsAcceptedOutsideProd(): void
    {
        [$code] = $this->runScript(['--force-reset', '--processes=1'], ['APP_ENV' => 'dev', ...self::PHOTO_VARIABLES]);

        self::assertSame(0, $code);
    }

    /**
     * @return iterable<string, array{string, list<string>}> the call that fails and the calls that happened until it
     */
    public static function failingSteps(): iterable
    {
        // The steps of the main line; the photos and the read models (background steps) have tests of their own. One row per
        // kind of step: the first console step, bin/seed-demo (its own exit code), the parts and the last step.
        // ANALYZE runs after the orders and again at the end; the names count once, so the list has the first.
        $steps = ['check', 'demo-data:order-numbers', 'seed-demo', 'demo-data:categories', 'demo-data:promotions', 'demo-data:products', 'demo-data:orders', 'demo-data:analyze', 'demo-data:stock', 'demo-data:invoices', 'demo-data:addresses', 'demo-data:reviews', 'demo-data:staff-access', 'catalog:reindex', 'catalog:sitemap:generate', 'storefront:cache:purge-all'];
        foreach (['demo-data:order-numbers', 'seed-demo', 'demo-data:orders', 'storefront:cache:purge-all'] as $failing) {
            yield $failing => [$failing, \array_slice($steps, 0, array_search($failing, $steps, true) + 1)];
        }
        // The check of the options, which has no name of its own: it is the products command asked for the parts.
        yield 'check of the options' => ['--list-parts', ['check']];
    }

    /**
     * @param list<string> $expected the commands that ran, by name, in order (the parts count once)
     *
     * @dataProvider failingSteps
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failingSteps')]
    public function testAFailingStepStopsTheScriptWithItsCodeAndRunsNothingAfterIt(string $failing, array $expected): void
    {
        [$code, $stderr] = $this->runScript(['--processes=1'], ['APP_ENV' => 'dev', 'FAKE_FAIL_ON' => $failing, ...self::PHOTO_VARIABLES]);

        self::assertSame('seed-demo' === $failing ? 4 : 3, $code);
        self::assertStringContainsString('boom in', $stderr);
        self::assertSame($expected, array_values(array_unique(array_filter($this->names(), static fn (string $name): bool => !\in_array($name, ['demo-data:photos', 'ordering:read-models:rebuild'], true)))));
    }

    public function testAFailingPartStopsTheOtherPartsAndTheFollowingSteps(): void
    {
        $started = Monotonic::seconds();

        [$code, $stderr] = $this->runScript(
            ['--processes=3'],
            ['APP_ENV' => 'dev', 'FAKE_FAIL_ON' => '--worker=1', 'FAKE_FAIL_CODE' => '7', ...self::PHOTO_VARIABLES],
            // The parts 0 and 2 would run for a minute: the script has to stop them.
            hang: '--worker=0|--worker=2',
        );

        self::assertSame(7, $code);
        self::assertStringContainsString('boom in demo-data:products', $stderr);
        self::assertLessThan(20.0, Monotonic::seconds() - $started, 'The script waited for the other parts.');
        $names = $this->names();
        self::assertNotContains('demo-data:orders', $names);
        self::assertNotContains('catalog:reindex', $names);

        $hung = file_exists($this->dir.'/bin/hung.log') ? array_filter(explode("\n", trim((string) file_get_contents($this->dir.'/bin/hung.log')))) : [];
        self::assertCount(2, $hung, 'Both other parts had started.');
        foreach ($hung as $pid) {
            self::assertFalse(posix_kill((int) $pid, 0), 'The part with process id '.$pid.' is still running.');
        }
    }

    private const array PHOTO_VARIABLES = [
        'DEMO_PHOTOS_ENDPOINT' => 'https://account-1234.r2.example.invalid',
        'DEMO_PHOTOS_BUCKET' => 'bucket-of-the-test',
        'DEMO_PHOTOS_ACCESS_KEY_ID' => 'AKIA-key-id-of-the-test',
        'DEMO_PHOTOS_SECRET_ACCESS_KEY' => 'secret-value-of-the-test',
    ];

    public function testAProfileWithoutThePhotoVariablesIsRefusedBeforeAnyStep(): void
    {
        [$code, $stderr] = $this->runScript(['--profile=medium'], ['APP_ENV' => 'dev']);

        self::assertSame(1, $code);
        foreach (array_keys(self::PHOTO_VARIABLES) as $name) {
            self::assertStringContainsString($name, $stderr);
        }
        self::assertSame([], $this->calls(), 'Not even the check of the options runs, and nothing is deleted.');
    }

    public function testOnlyTheMissingOrBlankPhotoVariablesAreNamedAndNoValueIsPrinted(): void
    {
        $env = ['APP_ENV' => 'dev', ...self::PHOTO_VARIABLES, 'DEMO_PHOTOS_BUCKET' => '', 'DEMO_PHOTOS_ENDPOINT' => "  \t"];
        unset($env['DEMO_PHOTOS_SECRET_ACCESS_KEY']);

        [$code, $stderr] = $this->runScript(['--profile=server'], $env);

        self::assertSame(1, $code);
        self::assertStringContainsString('DEMO_PHOTOS_BUCKET', $stderr);
        self::assertStringContainsString('DEMO_PHOTOS_ENDPOINT', $stderr);
        self::assertStringContainsString('DEMO_PHOTOS_SECRET_ACCESS_KEY', $stderr);
        self::assertStringNotContainsString('DEMO_PHOTOS_ACCESS_KEY_ID', $stderr);
        foreach (self::PHOTO_VARIABLES as $value) {
            self::assertStringNotContainsString($value, $stderr);
        }
        self::assertSame([], $this->calls());
    }

    public function testEveryProfileChecksThePhotoPoolBeforeItDeletesAnything(): void
    {
        [$code, $stderr] = $this->runScript(['--profile=medium', '--anchor=2026-11-17T00:00:00Z', '--processes=1'], ['APP_ENV' => 'dev', ...self::PHOTO_VARIABLES]);

        self::assertSame(0, $code, $stderr);
        $calls = $this->calls();
        $common = '--demo-profile=medium --anchor=2026-11-17T00:00:00Z';
        self::assertSame('demo-data:products '.$common.' --list-parts', $calls[0]);
        self::assertSame('demo-data:photos '.$common.' --preflight', $calls[1]);
        self::assertSame('demo-data:order-numbers '.$common, $calls[2]);
        self::assertSame('seed-demo --generator', $calls[3]);
        self::assertContains('demo-data:photos '.$common, $calls);
        foreach (self::PHOTO_VARIABLES as $value) {
            self::assertStringNotContainsString($value, $stderr);
            self::assertStringNotContainsString($value, implode("\n", $calls));
        }
    }

    public function testAFailingPhotoPreflightStopsTheScriptBeforeTheReset(): void
    {
        [$code] = $this->runScript(['--profile=medium'], ['APP_ENV' => 'dev', 'FAKE_FAIL_ON' => '--preflight', 'FAKE_FAIL_CODE' => '1', ...self::PHOTO_VARIABLES]);

        self::assertSame(1, $code);
        self::assertSame(['check', 'demo-data:photos'], $this->names());
    }

    public function testAnInvalidProcessCountIsRefused(): void
    {
        foreach (['--processes=0', '--processes=abc', '--processes=-1', '--processes='] as $argument) {
            file_exists($this->dir.'/bin/calls.log') && unlink($this->dir.'/bin/calls.log');

            [$code, $stderr] = $this->runScript([$argument], ['APP_ENV' => 'dev', ...self::PHOTO_VARIABLES]);

            self::assertSame(2, $code, $argument);
            self::assertStringContainsString('--processes', $stderr);
            self::assertSame([], $this->calls(), $argument);
        }
    }

    public function testAnUnknownOptionIsRefusedWithTheUsage(): void
    {
        [$code, $stderr] = $this->runScript(['--turbo'], ['APP_ENV' => 'dev', ...self::PHOTO_VARIABLES]);

        self::assertSame(2, $code);
        self::assertStringContainsString('Usage', $stderr);
        self::assertSame([], $this->calls());
    }

    public function testAProfileThatIsNotAWordIsRefused(): void
    {
        [$code] = $this->runScript(['--profile=small; rm -rf /'], ['APP_ENV' => 'dev', ...self::PHOTO_VARIABLES]);

        self::assertSame(2, $code);
        self::assertSame([], $this->calls());
    }

    /**
     * @param list<string>          $arguments
     * @param array<string, string> $env
     * @param string|null           $hang      `|`-separated parts of the arguments of the calls that wait for a minute; the
     *                                         call that fails (FAKE_FAIL_ON) then fails only after all of them started
     *
     * @return array{int, string, string} exit code, standard error and standard output
     */
    private function runScript(array $arguments, array $env, ?string $hang = null): array
    {
        $calls = [];
        foreach (explode('|', $hang ?? '') as $part) {
            '' !== $part && $calls[] = $part;
        }
        if ([] !== $calls) {
            // One fake console that hangs on every named call: rewrite it with a case on the arguments.
            $patterns = implode('|', array_map(static fn (string $part): string => '*"'.$part.'"*', $calls));
            $count = \count($calls);
            file_put_contents($this->dir.'/bin/console', <<<SH
                #!/bin/sh
                echo "\$*" >> "\$(dirname "\$0")/calls.log"
                case "\$*" in
                    *--preflight) ;;
                    $patterns)
                        echo "\$\$" >> "\$(dirname "\$0")/hung.log"
                        exec sleep 60
                        ;;
                esac
                if [ -n "\${FAKE_FAIL_ON:-}" ] && case "\$*" in *"\$FAKE_FAIL_ON"*) true;; *) false;; esac; then
                    # The script stops the other parts as soon as it sees this one fail, also a part that has not yet
                    # recorded its process id. So the failing call waits (10 s at most) until every hanging call has
                    # recorded itself: then the test knows each part the script had to stop.
                    n=0
                    while [ "\$(cat "\$(dirname "\$0")/hung.log" 2>/dev/null | wc -l)" -lt $count ]; do
                        n=\$((n + 1)); [ "\$n" -gt 200 ] && break
                        sleep 0.05
                    done
                    echo "boom in \$*" >&2
                    exit "\${FAKE_FAIL_CODE:-3}"
                fi
                SH);
        }

        // Every fake console holds the lock of the demo traffic like the real command: it prints `held` and waits to be
        // stopped. Its call goes to a log of its own, so the lists of the steps stay those of the data.
        $console = (string) file_get_contents($this->dir.'/bin/console');
        if (!str_contains($console, 'demo-traffic:hold')) {
            file_put_contents($this->dir.'/bin/console', preg_replace('/^#!\/bin\/sh\n/', <<<'SH'
                #!/bin/sh
                if [ "$*" = demo-traffic:hold ]; then
                    echo "$$" > "$(dirname "$0")/hold.pid"
                    echo held
                    exec sleep 60
                fi

                SH, $console, 1));
        }

        $process = proc_open(
            ['/bin/sh', $this->dir.'/bin/generate-demo', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->dir,
            ['PATH' => '/usr/local/bin:/usr/bin:/bin', ...$env],
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stderr, $stdout];
    }

    /**
     * @return list<string> the command of every call; the check of the options (the products command asked for the parts) is `check`
     */
    private function names(): array
    {
        return array_map(static fn (string $call): string => str_contains($call, '--list-parts') ? 'check' : explode(' ', $call)[0], $this->calls());
    }

    /**
     * @return list<string>
     */
    private function calls(): array
    {
        $log = @file_get_contents($this->dir.'/bin/calls.log');

        return false === $log ? [] : array_map('rtrim', explode("\n", trim($log)));
    }
}
