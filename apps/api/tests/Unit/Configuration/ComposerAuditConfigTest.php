<?php

declare(strict_types=1);

namespace App\Tests\Unit\Configuration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `composer audit` is the only gate for vulnerable dependencies: composer.json must not weaken it. Only
 * `config.audit.ignore` is allowed (documented in apps/api/CLAUDE.md); `config.policy` and every other `config.audit`
 * key can turn the audit off or make a missing network report "clean".
 */
final class ComposerAuditConfigTest extends TestCase
{
    public function testComposerJsonDoesNotWeakenTheAudit(): void
    {
        /** @var array<string, mixed> $composer */
        $composer = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/composer.json'), true, 512, \JSON_THROW_ON_ERROR);

        self::assertSame([], self::violations($composer));
    }

    /**
     * @param array<string, mixed> $composer
     */
    #[DataProvider('weakenedConfigs')]
    public function testDetectsWeakenedAudit(array $composer): void
    {
        self::assertNotSame([], self::violations($composer));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function weakenedConfigs(): iterable
    {
        yield 'policy disabled' => [['config' => ['policy' => false]]];
        yield 'policy advisories report' => [['config' => ['policy' => ['advisories' => ['audit' => 'report']]]]];
        yield 'audit abandoned' => [['config' => ['audit' => ['abandoned' => 'ignore']]]];
        yield 'audit ignore-unreachable' => [['config' => ['audit' => ['ignore-unreachable' => true]]]];
    }

    /**
     * @param array<string, mixed> $composer
     *
     * @return list<string>
     */
    private static function violations(array $composer): array
    {
        /** @var array<string, mixed> $config */
        $config = $composer['config'] ?? [];
        $violations = [];
        if (\array_key_exists('policy', $config)) {
            $violations[] = 'config.policy';
        }
        $audit = $config['audit'] ?? [];
        foreach (\is_array($audit) ? array_keys($audit) : ['audit'] as $key) {
            if ('ignore' !== $key) {
                $violations[] = 'config.audit.'.$key;
            }
        }

        return $violations;
    }
}
