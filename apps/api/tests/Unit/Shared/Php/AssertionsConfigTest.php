<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Php;

use App\Kernel;
use PHPUnit\Framework\TestCase;

/**
 * The PHP settings shared by all images (docker/php/conf.d/app.ini) keep assertions on: the code states its type
 * narrowing with \assert(), and the image has no php.ini that would say so. Symfony Runtime turns them off without
 * APP_DEBUG before it builds the kernel, so the kernel turns them back on.
 */
final class AssertionsConfigTest extends TestCase
{
    private const string FILE = __DIR__.'/../../../../docker/php/conf.d/app.ini';

    public function testAssertionsAreSwitchedOnExplicitly(): void
    {
        $settings = parse_ini_file(self::FILE, false, \INI_SCANNER_RAW);

        self::assertIsArray($settings);
        self::assertSame('1', $settings['zend.assertions'] ?? null);
    }

    public function testTheKernelWithoutDebugKeepsTheAssertionsTheRuntimeSwitchedOff(): void
    {
        $before = \ini_get('zend.assertions');
        self::assertNotFalse($before);

        try {
            // What the error handler of Symfony Runtime does without APP_DEBUG: ini_set('zend.assertions', 0).
            ini_set('zend.assertions', '0');

            new Kernel('prod', false);

            self::assertSame('1', \ini_get('zend.assertions'));
        } finally {
            ini_set('zend.assertions', $before);
        }
    }
}
