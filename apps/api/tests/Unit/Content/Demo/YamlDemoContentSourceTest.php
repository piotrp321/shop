<?php

declare(strict_types=1);

namespace App\Tests\Unit\Content\Demo;

use App\Content\Domain\InfoPageSlug;
use App\Content\Infrastructure\Demo\YamlDemoContentSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The file of the demo content: the real one is valid and complete, and a broken one is refused with a message before
 * the seed changes anything.
 */
final class YamlDemoContentSourceTest extends TestCase
{
    private ?string $file = null;

    protected function tearDown(): void
    {
        if (null !== $this->file && is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testTheRealFileHasFiveBannersTheSectionsTheCategoriesAndTheSixPages(): void
    {
        $content = new YamlDemoContentSource(self::root().'/fixtures/content.yaml', self::root().'/fixtures/images')->load();

        self::assertCount(5, $content->banners);
        self::assertSame([true, true, true, true, false], array_map(static fn ($banner): bool => $banner->active, $content->banners));
        self::assertSame(14, $content->banners[3]->startsInDays);
        self::assertSame([true, true, true, false], array_map(static fn ($section): bool => $section->active, $content->sections));
        self::assertNotSame([], $content->sections);
        self::assertNotSame([], $content->featuredSlugPaths);
        self::assertEqualsCanonicalizing(InfoPageSlug::values(), array_keys($content->pages));
        foreach ($content->banners as $banner) {
            self::assertFileExists($content->photoPaths[$banner->imageFile]);
        }
    }

    /**
     * The store declares every cookie as a `*_COOKIE` constant under apps/store/src (the container of the API does not see
     * that code): `apps/store/src/legal/cookies.test.ts` pins the same list, so a new cookie fails both tests until the
     * policy names it.
     */
    private const array STORE_COOKIES = ['store_cart', 'store_cart_notice', 'store_order_confirmation', 'store_login', 'store_session'];

    public function testThePrivacyPolicyNamesEveryCookieOfTheStore(): void
    {
        $content = new YamlDemoContentSource(self::root().'/fixtures/content.yaml', self::root().'/fixtures/images')->load();

        $policy = $content->pages['polityka-prywatnosci'] ?? null;
        self::assertNotNull($policy);
        $text = $policy->title.' '.$policy->lead.' '.implode(' ', array_map(static fn (array $section): string => $section['heading'].' '.$section['body'], $policy->sections));
        foreach (self::STORE_COOKIES as $cookie) {
            self::assertStringContainsString($cookie.':', $text, 'The privacy policy must name the cookie '.$cookie.'.');
        }
        self::assertStringContainsString('wyłącznie ciasteczek niezbędnych', $text);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function brokenFiles(): iterable
    {
        yield 'not YAML' => ["banners: [a\n", 'not valid YAML'];
        yield 'a list' => ["- a\n", 'unknown key "0"'];
        yield 'an unknown key' => ["extra: 1\n", 'unknown key "extra"'];
        yield 'no pages' => ["banners: []\n", 'must have `pages`'];
        yield 'an unknown banner key' => ["banners:\n  - image: a.jpg\n    colour: red\n", 'must be a mapping of image'];
        yield 'a missing photo' => ["banners:\n  - image: missing.jpg\n    alt: a\n    title: b\n", 'does not exist'];
        yield 'a photo outside the directory' => ["banners:\n  - image: ../content.yaml\n    alt: a\n    title: b\n", 'is not a file name'];
    }

    #[DataProvider('brokenFiles')]
    public function testABrokenFileIsRefusedWithAMessage(string $yaml, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        $this->load($yaml);
    }

    public function testAMissingFileIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('does not exist');

        new YamlDemoContentSource('/nonexistent/content.yaml', self::root().'/fixtures/images')->load();
    }

    public function testTheContentIsCheckedWithTheRulesOfTheCommands(): void
    {
        $real = (string) file_get_contents(self::root().'/fixtures/content.yaml');
        $title = str_repeat('a', 81);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid at title');

        $this->load(preg_replace('/^(\s+)title: .*$/m', '$1title: '.$title, $real, 1) ?? '');
    }

    public function testARepeatedFeaturedCategoryIsRefused(): void
    {
        $real = (string) file_get_contents(self::root().'/fixtures/content.yaml');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('more than once');

        $this->load(str_replace('  - "rower"', '  - "bieganie"', $real));
    }

    private function load(string $yaml): \App\Content\Application\Demo\DemoContent
    {
        $this->file = tempnam(sys_get_temp_dir(), 'content').'.yaml';
        file_put_contents($this->file, $yaml);

        return new YamlDemoContentSource($this->file, self::root().'/fixtures/images')->load();
    }

    private static function root(): string
    {
        return \dirname(__DIR__, 4);
    }
}
