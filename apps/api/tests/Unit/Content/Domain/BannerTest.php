<?php

declare(strict_types=1);

namespace App\Tests\Unit\Content\Domain;

use App\Content\Domain\Banner;
use App\Content\Domain\BannerContent;
use App\Content\Domain\BannerDisplay;
use App\Content\Domain\ContentLimitReached;
use App\Content\Domain\InvalidContent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @phpstan-type Change array{position?: int, imageKey?: string, imageAlt?: string, eyebrow?: ?string, title?: string, text?: ?string, linkPath?: ?string, linkLabel?: ?string, active?: bool, visibleFrom?: ?\DateTimeImmutable, visibleUntil?: ?\DateTimeImmutable}
 */
final class BannerTest extends TestCase
{
    private const string KEY = 'originals/0000000000000000000000000000000000000000000000000000000000000000.jpg';

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-11 12:00:00', new \DateTimeZone('UTC'));
    }

    /**
     * @param Change $change the values to change; the keys are the names of BannerContent::of()
     */
    private static function content(array $change = []): BannerContent
    {
        $values = $change + [
            'position' => 1, 'imageKey' => self::KEY, 'imageAlt' => 'Wędrowcy na szlaku', 'eyebrow' => 'Nowa kolekcja', 'title' => 'Szlak czeka',
            'text' => 'Wszystko na wyprawę', 'linkPath' => '/turystyka', 'linkLabel' => 'Zobacz', 'active' => true, 'visibleFrom' => null, 'visibleUntil' => null,
        ];

        return BannerContent::of(...$values);
    }

    public function testTextsAreNormalizedAndEmptyOptionalOnesBecomeNull(): void
    {
        $content = self::content(['title' => "  Szlak\u{A0}", 'eyebrow' => '   ', 'text' => null, 'linkPath' => null, 'linkLabel' => null]);

        self::assertSame('Szlak', $content->title);
        self::assertNull($content->eyebrow);
        self::assertNull($content->text);
    }

    /**
     * @return iterable<string, array{Change, string}>
     */
    public static function invalid(): iterable
    {
        yield 'empty title' => [['title' => ' '], 'title'];
        yield 'title too long' => [['title' => str_repeat('a', 81)], 'title'];
        yield 'a control character' => [['text' => "a\u{0}b"], 'text'];
        yield 'a line separator in the title' => [['title' => "a\u{2028}b"], 'title'];
        yield 'a line break in the title' => [['title' => "a\nb"], 'title'];
        yield 'position too high' => [['position' => 1000], 'position'];
        yield 'negative position' => [['position' => -1], 'position'];
        yield 'a foreign image key' => [['imageKey' => '../etc/passwd'], 'imageKey'];
        yield 'an upper case image key' => [['imageKey' => 'originals/'.str_repeat('A', 64).'.jpg'], 'imageKey'];
        yield 'a link to another host' => [['linkPath' => 'https://example.com/'], 'linkPath'];
        yield 'a protocol relative link' => [['linkPath' => '//example.com'], 'linkPath'];
        yield 'a link with a space' => [['linkPath' => '/a b'], 'linkPath'];
        yield 'a link with a backslash' => [['linkPath' => '/\\evil'], 'linkPath'];
        yield 'a link without a slash' => [['linkPath' => 'turystyka'], 'linkPath'];
        yield 'a link without a label' => [['linkLabel' => null], 'linkLabel'];
        yield 'an end before the start' => [['visibleFrom' => new \DateTimeImmutable('2026-12-12'), 'visibleUntil' => new \DateTimeImmutable('2026-12-11')], 'visibleUntil'];
        yield 'an end equal to the start' => [['visibleFrom' => new \DateTimeImmutable('2026-12-12'), 'visibleUntil' => new \DateTimeImmutable('2026-12-12')], 'visibleUntil'];
    }

    /**
     * @param Change $change
     */
    #[DataProvider('invalid')]
    public function testInvalidValuesAreRefusedAtTheirField(array $change, string $field): void
    {
        try {
            self::content($change);
            self::fail('The content must be refused.');
        } catch (InvalidContent $e) {
            self::assertSame($field, $e->field);
            self::assertNotSame('', $e->getMessage());
        }
    }

    public function testAVisibleBannerIsActiveAndInsideItsWindow(): void
    {
        $from = new \DateTimeImmutable('2026-12-10 12:00:00');
        $until = new \DateTimeImmutable('2026-12-12 12:00:00');
        $banner = Banner::create('id', self::content(['visibleFrom' => $from, 'visibleUntil' => $until]), 0, self::now());

        self::assertTrue($banner->isVisibleAt($from), 'the start is inside');
        self::assertTrue($banner->isVisibleAt(self::now()));
        self::assertFalse($banner->isVisibleAt($until), 'the end is outside');
        self::assertFalse($banner->isVisibleAt($from->modify('-1 second')));
        self::assertTrue(Banner::create('id', self::content(), 0, self::now())->isVisibleAt(self::now()), 'no window is always');
        self::assertFalse(Banner::create('id', self::content(['active' => false]), 0, self::now())->isVisibleAt(self::now()));
    }

    public function testTheDisplayTellsWhyABannerIsNotShown(): void
    {
        $from = new \DateTimeImmutable('2026-12-10 12:00:00');
        $until = new \DateTimeImmutable('2026-12-12 12:00:00');
        $window = Banner::create('id', self::content(['visibleFrom' => $from, 'visibleUntil' => $until]), 0, self::now());

        self::assertSame(BannerDisplay::Scheduled, $window->displayAt($from->modify('-1 second')));
        self::assertSame(BannerDisplay::Visible, $window->displayAt($from));
        self::assertSame(BannerDisplay::Ended, $window->displayAt($until));
        self::assertSame(BannerDisplay::Inactive, Banner::create('id', self::content(['active' => false, 'visibleFrom' => $from]), 0, self::now())->displayAt($until), 'switched off beats the window');
    }

    public function testEveryReviseRaisesTheVersion(): void
    {
        $banner = Banner::create('id', self::content(), 3, self::now());
        self::assertSame(1, $banner->version());

        $banner->revise(self::content(['title' => 'Inny']), self::now()->modify('+1 minute'));

        self::assertSame(2, $banner->version());
        self::assertSame('Inny', $banner->content()->title);
        self::assertEquals(self::now()->modify('+1 minute'), $banner->updatedAt());
    }

    public function testTheTenthBannerIsTheLast(): void
    {
        Banner::create('id', self::content(), Banner::MAX - 1, self::now());

        $this->expectException(ContentLimitReached::class);
        Banner::create('id', self::content(), Banner::MAX, self::now());
    }
}
