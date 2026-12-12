<?php

declare(strict_types=1);

namespace App\Tests\Unit\Content\Domain;

use App\Content\Domain\FeaturedCategories;
use App\Content\Domain\HomeSection;
use App\Content\Domain\HomeSectionContent;
use App\Content\Domain\HomeSectionKind;
use App\Content\Domain\InfoPageContent;
use App\Content\Domain\InfoPageSlug;
use App\Content\Domain\InvalidContent;
use PHPUnit\Framework\TestCase;

final class ContentValuesTest extends TestCase
{
    private const string CATEGORY = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c8001';
    private const string OTHER = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c8002';

    public function testASectionOfACategoryNamesItsCategoryAndOthersDoNot(): void
    {
        self::assertSame(self::CATEGORY, HomeSectionContent::of(HomeSectionKind::Category, 'Na biwak', self::CATEGORY, 1, true)->categoryId);
        self::assertNull(HomeSectionContent::of(HomeSectionKind::New, 'Nowości', null, 1, true)->categoryId);

        foreach ([[HomeSectionKind::Category, null], [HomeSectionKind::Promotions, self::CATEGORY]] as [$kind, $category]) {
            try {
                HomeSectionContent::of($kind, 'Tytuł', $category, 1, true);
                self::fail('The section must be refused.');
            } catch (InvalidContent $e) {
                self::assertSame('categoryId', $e->field);
            }
        }
    }

    public function testASectionNeedsATitleAndAPosition(): void
    {
        foreach ([['  ', 1, 'title'], [str_repeat('a', 81), 1, 'title'], ['Tytuł', 1000, 'position']] as [$title, $position, $field]) {
            try {
                HomeSectionContent::of(HomeSectionKind::New, $title, null, $position, true);
                self::fail('The section must be refused.');
            } catch (InvalidContent $e) {
                self::assertSame($field, $e->field);
            }
        }
    }

    public function testTheNinthSectionIsRefused(): void
    {
        $content = HomeSectionContent::of(HomeSectionKind::New, 'Nowości', null, 1, true);
        HomeSection::create('id', $content, HomeSection::MAX - 1, new \DateTimeImmutable());

        $this->expectException(\App\Content\Domain\ContentLimitReached::class);
        HomeSection::create('id', $content, HomeSection::MAX, new \DateTimeImmutable());
    }

    public function testFeaturedCategoriesKeepTheOrderAndRaiseTheVersion(): void
    {
        $featured = FeaturedCategories::none();
        self::assertSame(0, $featured->version());

        $featured->replace([self::OTHER, self::CATEGORY]);

        self::assertSame([self::OTHER, self::CATEGORY], $featured->categoryIds());
        self::assertSame(1, $featured->version());
    }

    public function testACategoryIdIsKeptInLowerCaseByTheFeaturedCategoriesAndTheSection(): void
    {
        $featured = FeaturedCategories::none();
        $featured->replace([strtoupper(self::OTHER), self::CATEGORY]);
        self::assertSame([self::OTHER, self::CATEGORY], $featured->categoryIds());

        self::assertSame(self::CATEGORY, HomeSectionContent::of(HomeSectionKind::Category, 'Na biwak', strtoupper(self::CATEGORY), 1, true)->categoryId);
    }

    public function testFeaturedCategoriesRefuseARepeatABadIdAndTooMany(): void
    {
        $tooMany = array_map(static fn (int $i): string => \sprintf('0192f0c4-7c1a-7c4e-9a6e-%012d', $i), range(1, FeaturedCategories::MAX + 1));

        foreach ([[self::CATEGORY, self::CATEGORY], ['not-a-uuid'], [self::CATEGORY, strtoupper(self::CATEGORY)], $tooMany] as $ids) {
            $featured = FeaturedCategories::none();
            try {
                $featured->replace($ids);
                self::fail('The list must be refused.');
            } catch (InvalidContent $e) {
                self::assertSame('categoryIds', $e->field);
                self::assertSame(0, $featured->version());
            }
        }
    }

    public function testAnInformationPageChecksItsSectionsAtTheirIndex(): void
    {
        $page = InfoPageContent::of(' Kontakt ', '', [['heading' => 'Adres', 'body' => "Pierwszy akapit\n\nDrugi akapit"]]);
        self::assertSame('Kontakt', $page->title);
        self::assertSame('', $page->lead);

        try {
            InfoPageContent::of('Kontakt', '', [['heading' => 'Adres', 'body' => 'ok'], ['heading' => ' ', 'body' => 'x']]);
            self::fail('The page must be refused.');
        } catch (InvalidContent $e) {
            self::assertSame('sections[1].heading', $e->field);
        }
        try {
            InfoPageContent::of('Kontakt', '', [['heading' => 'Adres', 'body' => "a\u{0}b"]]);
            self::fail('The page must be refused.');
        } catch (InvalidContent $e) {
            self::assertSame('sections[0].body', $e->field);
        }
    }

    public function testTheSixPagesAreFixed(): void
    {
        self::assertSame(['kontakt', 'dostawa-i-platnosci', 'zwroty-i-reklamacje', 'regulamin', 'o-demo', 'polityka-prywatnosci'], InfoPageSlug::values());
    }
}
