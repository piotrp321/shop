<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared;

use App\Tests\Support\Monotonic;
use PHPUnit\Framework\TestCase;

/**
 * Every time limit and every measured duration of the tests reads {@see Monotonic}, never the wall clock: the clock of
 * the Docker VM stands still while the host sleeps and is set forward when it wakes, so a deadline of `microtime()`
 * expires at once in a run that the sleep of the host interrupted (issue #1215: the participants of ConcurrentCommands
 * killed as "did not finish in time" right after a wake).
 */
final class MonotonicTimeInTestsTest extends TestCase
{
    public function testNoTestReadsTheWallClockForAnElapsedTime(): void
    {
        $root = \dirname(__DIR__, 2);
        $readers = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            \assert($file instanceof \SplFileInfo);
            if ('php' !== $file->getExtension()) {
                continue;
            }
            if (self::callsMicrotime((string) file_get_contents($file->getPathname()))) {
                $readers[] = substr($file->getPathname(), \strlen($root) + 1);
            }
        }
        sort($readers);

        self::assertSame([], $readers, 'Measure time limits and durations with App\Tests\Support\Monotonic::seconds(), not microtime().');
    }

    public function testTheGuardSeesACallAndIgnoresTheWordInAComment(): void
    {
        self::assertTrue(self::callsMicrotime('<?php $deadline = \microtime(true) + 5;'));
        self::assertTrue(self::callsMicrotime('<?php $deadline = MICROTIME (true) + 5;'));
        self::assertFalse(self::callsMicrotime("<?php // microtime(true)\n\$deadline = Monotonic::seconds() + 5;"));
    }

    public function testTheClockGoesForward(): void
    {
        $before = Monotonic::seconds();
        usleep(10_000);

        self::assertGreaterThanOrEqual(0.01, Monotonic::seconds() - $before);
    }

    private static function callsMicrotime(string $code): bool
    {
        $tokens = array_values(array_filter(
            token_get_all($code),
            static fn (array|string $token): bool => !\is_array($token) || !\in_array($token[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true),
        ));
        foreach ($tokens as $index => $token) {
            if (\is_array($token) && \in_array($token[0], [\T_STRING, \T_NAME_FULLY_QUALIFIED], true)
                && 'microtime' === strtolower(ltrim($token[1], '\\')) && '(' === ($tokens[$index + 1] ?? null)) {
                return true;
            }
        }

        return false;
    }
}
