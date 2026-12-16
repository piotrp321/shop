<?php

declare(strict_types=1);

namespace App\Pricing\Infrastructure\Catalog;

use App\Catalog\Application\Query\CategoryMembershipHistory;
use App\Catalog\Application\Query\GetCategoryIdsBySlugPaths;
use App\Catalog\Application\Query\GetCategoryMembershipHistory;
use App\Catalog\Application\Query\GetCategoryNames;
use App\Catalog\Application\Query\GetVariantCategories;
use App\Catalog\Application\Query\VariantCategoriesView;
use App\Pricing\Application\Port\CatalogCategories;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Promotion\CategoryId;
use App\Pricing\Domain\Promotion\CategoryMembership;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

final class QueryBusCatalogCategories implements CatalogCategories
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function ofVariants(array $variantIds): array
    {
        if ([] === $variantIds) {
            return [];
        }
        $views = $this->handle(new GetVariantCategories(array_map(static fn (VariantId $id): string => $id->toString(), $variantIds)));
        \assert(\is_array($views));
        $categories = [];
        foreach ($views as $view) {
            \assert($view instanceof VariantCategoriesView);
            $categories[$view->variantId] = ['productId' => $view->productId, 'categoryIds' => $view->categoryIds];
        }

        return $categories;
    }

    public function membershipSince(array $productIds, \DateTimeImmutable $since): CategoryMembership
    {
        $history = $this->handle(new GetCategoryMembershipHistory($productIds, $since));
        \assert($history instanceof CategoryMembershipHistory);

        return new CategoryMembership($history->productCategories, $history->productChanges, $history->parents, $history->parentChanges);
    }

    public function idsBySlugPath(array $slugPaths): array
    {
        $ids = $this->handle(new GetCategoryIdsBySlugPaths($slugPaths));
        \assert(\is_array($ids));

        /** @var array<string, string> $ids */
        return $ids;
    }

    public function namesOf(array $categoryIds): array
    {
        $names = $this->handle(new GetCategoryNames(array_map(static fn (CategoryId $id): string => $id->toString(), $categoryIds)));
        \assert(\is_array($names));

        $result = [];
        foreach ($names as $id => $name) {
            if (\is_string($id) && \is_string($name)) {
                $result[$id] = $name;
            }
        }

        return $result;
    }
}
