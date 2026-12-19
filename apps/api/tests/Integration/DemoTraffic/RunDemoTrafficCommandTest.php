<?php

declare(strict_types=1);

namespace App\Tests\Integration\DemoTraffic;

use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * The anchor of the demo data that the CronJob passes (docs/features/demo-traffic/spec.md, W1) in both forms of the
 * anchor of the generator, a date and a UTC moment; any other value fails the run before it does anything.
 */
final class RunDemoTrafficCommandTest extends KernelTestCase
{
    public function testTheAnchorIsADateOrAUtcMomentAndAnythingElseFailsTheRun(): void
    {
        $application = new Application(self::bootKernel());
        $application->setAutoExit(false);
        $tester = new ApplicationTester($application);

        foreach (['2026-11-19', '2026-11-19T00:00:00Z', '2026-11-19T00:00:00+00:00'] as $anchor) {
            self::assertSame(0, $tester->run(['command' => 'demo-traffic:run', '--anchor' => $anchor]), $anchor);
            self::assertStringContainsString('Expected ', $tester->getDisplay(), $anchor);
        }
        foreach (['19.11.2026', '2026-11-19 00:00', ''] as $anchor) {
            self::assertNotSame(0, $tester->run(['command' => 'demo-traffic:run', '--anchor' => $anchor]), $anchor);
            self::assertStringContainsString('--anchor must be', $tester->getDisplay(), $anchor);
        }
    }
}
