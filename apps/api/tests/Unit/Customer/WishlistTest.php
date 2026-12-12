<?php

declare(strict_types=1);

namespace App\Tests\Unit\Customer;

use App\Customer\Domain\Wishlist;
use App\Customer\Domain\WishlistLimitReached;
use PHPUnit\Framework\TestCase;

final class WishlistTest extends TestCase
{
    public function testAnAdditionGoesFirstAndARepeatChangesNothing(): void
    {
        $list = Wishlist::reconstitute('c', ['a']);
        $list->add('b');
        $list->add('a');

        self::assertSame(['b', 'a'], $list->productIds());
    }

    public function testTheLimitStopsAnAdditionButNotARepeat(): void
    {
        $list = Wishlist::reconstitute('c', $this->ids(Wishlist::LIMIT));
        $list->add('p0');

        $this->expectException(WishlistLimitReached::class);
        $list->add('new');
    }

    public function testAMergeKeepsTheAccountFirstWithoutRepeatsAndStopsAtTheLimit(): void
    {
        $list = Wishlist::reconstitute('c', ['a', 'b']);
        $list->merge(['b', 'x', 'a', 'y']);
        self::assertSame(['a', 'b', 'x', 'y'], $list->productIds());

        $full = Wishlist::reconstitute('c', $this->ids(Wishlist::LIMIT - 1));
        $full->merge(['g1', 'g2']);
        self::assertCount(Wishlist::LIMIT, $full->productIds());
        self::assertSame('g1', $full->productIds()[Wishlist::LIMIT - 1]);
    }

    /**
     * @return list<string>
     */
    private function ids(int $count): array
    {
        return array_map(static fn (int $i): string => 'p'.$i, range(0, $count - 1));
    }
}
