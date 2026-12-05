<?php

declare(strict_types=1);

namespace App\Tests\Unit\DemoData;

use App\DemoData\Photo\ImageKeys;
use PHPUnit\Framework\TestCase;

final class ImageKeysTest extends TestCase
{
    private const string SHA = 'ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12ab12';

    public function testTheKeyOfAFileIsTheSumAndTheLowerCaseExtensionOfItsName(): void
    {
        self::assertSame('originals/'.self::SHA.'.jpg', ImageKeys::forFile(self::SHA, 'ski-1.jpg'));
        self::assertSame('originals/'.self::SHA.'.png', ImageKeys::forFile(self::SHA, 'Ski.PNG'));
    }

    public function testTheKeyByTheNameIsTheOneByTheContentsOfAJpegNamedJpg(): void
    {
        $contents = (string) file_get_contents(\dirname(__DIR__, 3).'/fixtures/images/runner-country-road.jpg');

        self::assertSame(ImageKeys::forFile(hash('sha256', $contents), 'runner-country-road.jpg'), ImageKeys::verified('runner-country-road.jpg', $contents, ImageKeys::forContents($contents)));
    }

    public function testContentsOfAnotherTypeThanTheNameSaysAreRefusedWithoutTheirBytes(): void
    {
        $contents = (string) file_get_contents(\dirname(__DIR__, 3).'/fixtures/images/runner-country-road.jpg');
        $expected = ImageKeys::forFile(hash('sha256', $contents), 'runner-country-road.png');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"runner-country-road.png" would be stored under the key originals/'.hash('sha256', $contents).'.jpg, not under '.$expected);

        ImageKeys::verified('runner-country-road.png', $contents, $expected);
    }
}
