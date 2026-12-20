<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Observability;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class ProfilerStorageConfigurationTest extends TestCase
{
    /**
     * FrameworkBundle bakes the dsn into the compiled container (the cache is warmed in the image build), where an
     * env() parameter with a %parameter% default stays literal and api-profiler fails to start ("Unable to create the
     * storage directory (%kernel.project_dir%/var/profiler)"). The dsn of the profiler environment is a fixed path.
     */
    public function testTheProfilerEnvironmentStoresProfilesUnderAFixedPathOfTheVolume(): void
    {
        $config = Yaml::parseFile(__DIR__.'/../../../../config/packages/web_profiler.yaml');

        self::assertIsArray($config);
        $profilerEnvironment = $config['when@profiler'] ?? null;
        self::assertIsArray($profilerEnvironment);
        $framework = $profilerEnvironment['framework'] ?? null;
        self::assertIsArray($framework);
        $profiler = $framework['profiler'] ?? null;
        self::assertIsArray($profiler);

        self::assertSame('file:/var/profiler/symfony', $profiler['dsn'] ?? null);
    }
}
