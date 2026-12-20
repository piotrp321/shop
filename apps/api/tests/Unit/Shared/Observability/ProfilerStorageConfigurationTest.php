<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Observability;

use PHPUnit\Framework\TestCase;

final class ProfilerStorageConfigurationTest extends TestCase
{
    /**
     * FrameworkBundle bakes the dsn into the compiled container (the cache is warmed in the image build), where an
     * env() parameter with a %parameter% default stays literal and api-profiler fails to start ("Unable to create the
     * storage directory (%kernel.project_dir%/var/profiler)"). The dsn of the profiler environment is a fixed path.
     */
    public function testTheProfilerEnvironmentStoresProfilesUnderAFixedPathOfTheVolume(): void
    {
        $yaml = (string) file_get_contents(__DIR__.'/../../../../config/packages/web_profiler.yaml');

        self::assertSame(1, preg_match("/^\\s+dsn: '([^']*)'\\s*$/m", $yaml, $match));
        self::assertSame('file:/var/profiler/symfony', $match[1]);
    }
}
