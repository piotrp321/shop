<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

final readonly class CategoryMembershipHistory
{
    /**
     * @param array<string, list<string>>                                                  $productCategories the main and additional categories of each product now
     * @param list<array{productId: string, before: list<string>, at: \DateTimeImmutable}>  $productChanges    the changes since the moment, oldest first
     * @param array<string, string|null>                                                   $parents           the parent of each category now, for every category the changes and the
     *                                                                                                        products name and all their current ancestors; a deleted one is absent
     * @param list<array{categoryId: string, before: string|null, at: \DateTimeImmutable}> $parentChanges     the changes of a parent since the moment, oldest first
     */
    public function __construct(
        public array $productCategories,
        public array $productChanges,
        public array $parents,
        public array $parentChanges,
    ) {
    }
}
