<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Observability;

use App\Kernel;
use PHPUnit\Framework\TestCase;

final class ProfilerStorageConfigurationTest extends TestCase
{
    /**
     * FrameworkBundle bakes the dsn into the compiled container (the cache of the image is warmed in the build, with no
     * PROFILER_DIR), where an env() parameter with a %parameter% default stays literal and api-profiler fails to start
     * ("Unable to create the storage directory (%kernel.project_dir%/var/profiler)"). So the compiled container of the
     * profiler environment is what is checked, not the YAML.
     */
    public function testTheCompiledProfilerEnvironmentStoresProfilesUnderTheVolumeOfApiProfiler(): void
    {
        putenv('PROFILER_DIR');
        unset($_ENV['PROFILER_DIR'], $_SERVER['PROFILER_DIR']);

        $kernel = new Kernel('profiler', true);
        $kernel->boot();

        try {
            self::assertSame('file:/var/profiler/symfony', $kernel->getContainer()->getParameter('profiler.storage.dsn'));
        } finally {
            $kernel->shutdown();
        }
    }
}
