<?php

declare(strict_types=1);

namespace App\Tests\Integration\Shared\Concurrency;

use App\Shared\Infrastructure\Concurrency\ExecutionSlots;
use App\Shared\Infrastructure\Concurrency\NoFreeSlot;
use PHPUnit\Framework\TestCase;

/**
 * Places of a pod on the real filesystem (docs/features/overload-protection/spec.md, R1): `flock` excludes separate
 * opens of a file also within one process, so a nested run stands for another thread of the pod.
 */
final class ExecutionSlotsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/execution-slots-test-'.bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testRunsTheWorkInAFreePlaceAndReturnsItsResult(): void
    {
        $result = new \stdClass();

        self::assertSame($result, $this->slots(1)->run(static fn (): \stdClass => $result));
    }

    public function testCreatesItsDirectory(): void
    {
        $this->slots(1)->run(static fn (): null => null);

        self::assertDirectoryExists($this->directory);
    }

    public function testRefusesAtOnceWithoutRunningTheWorkWhenAllPlacesAreTaken(): void
    {
        $slots = $this->slots(2);
        $ran = false;

        $refusal = null;
        // Plain closures, not arrow functions: an arrow function would capture $ran and $refusal by value.
        $slots->run(static function () use ($slots, &$ran, &$refusal): void {
            $slots->run(static function () use ($slots, &$ran, &$refusal): void {
                $started = hrtime(true);
                try {
                    $slots->run(static function () use (&$ran): void {
                        $ran = true;
                    });
                } catch (NoFreeSlot $e) {
                    $refusal = $e;
                    self::assertLessThan(50_000_000, hrtime(true) - $started, 'the refusal does not wait');
                }
            });
        });

        self::assertInstanceOf(NoFreeSlot::class, $refusal);
        self::assertFalse($ran);
    }

    public function testAnotherSetOfPlacesIsIndependent(): void
    {
        $search = $this->slots(1, 'search');
        $panel = $this->slots(1, 'panel');

        self::assertTrue($search->run(static fn (): bool => self::runsInAFreePlace($panel)));
    }

    public function testAPlaceFreedByAFinishedRunIsTakenAgain(): void
    {
        $slots = $this->slots(1);
        $slots->run(static fn (): null => null);

        self::assertTrue(self::runsInAFreePlace($slots));
    }

    public function testThePlaceIsFreedWhenTheWorkThrows(): void
    {
        $slots = $this->slots(1);
        try {
            $slots->run(static function (): never {
                throw new \RuntimeException('search failed');
            });
        } catch (\RuntimeException $e) {
            self::assertSame('search failed', $e->getMessage());
        }

        self::assertTrue(self::runsInAFreePlace($slots));
    }

    public function testAPlaceHeldByAnotherProcessIsNotFree(): void
    {
        $slots = $this->slots(1);
        $slots->run(static fn (): null => null);
        $held = fopen($this->directory.'/search-0.lock', 'c');
        self::assertIsResource($held);
        self::assertTrue(flock($held, \LOCK_EX | \LOCK_NB));

        try {
            $this->expectException(NoFreeSlot::class);
            $slots->run(static fn (): null => null);
        } finally {
            fclose($held);
        }
    }

    public function testAtLeastOnePlace(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->slots(0);
    }

    private function slots(int $count, string $name = 'search'): ExecutionSlots
    {
        return new ExecutionSlots($this->directory, $count, $name);
    }

    private static function runsInAFreePlace(ExecutionSlots $slots): bool
    {
        $ran = false;
        $slots->run(static function () use (&$ran): void {
            $ran = true;
        });

        return $ran;
    }
}
