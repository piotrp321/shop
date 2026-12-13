<?php

declare(strict_types=1);

namespace App\Tests\Unit\Inventory;

use App\Inventory\Application\Port\CategoryNotFound;
use App\Inventory\Application\Port\DescribedProduct;
use App\Inventory\Application\Port\DirectoryPage;
use App\Inventory\Application\Port\DirectoryProduct;
use App\Inventory\Application\Port\DirectoryVariant;
use App\Inventory\Application\Port\InvalidStockListCursor;
use App\Inventory\Application\Port\ProductDirectory;
use App\Inventory\Domain\Stock\ProductId;
use App\Inventory\Domain\Stock\VariantId;

/**
 * Hands out the page and the variants it was given and remembers what it was asked for.
 */
final class InMemoryProductDirectory implements ProductDirectory
{
    /** @var list<array{?string, ?string, ?string, int}> term, category id, cursor and page size of every call */
    public array $requests = [];
    /** @var list<string|null> the sort key of every page() call, one per request */
    public array $sorts = [];
    /** @var list<list<string>> the product ids of every variantsOf() call */
    public array $variantRequests = [];
    public bool $categoryExists = true;
    public bool $cursorValid = true;
    /** @var array<string, list<DirectoryVariant>> */
    private array $variants = [];

    /**
     * @param list<DirectoryProduct> $products
     */
    public function __construct(private array $products = [], private ?string $next = null)
    {
    }

    /**
     * @param array<string, string> $labels variant id => label, in presentation order
     */
    public function withVariants(string $productId, array $labels): self
    {
        $this->variants[$productId] = array_map(
            static fn (string $id, string $label): DirectoryVariant => new DirectoryVariant(VariantId::fromString($id), $label),
            array_keys($labels),
            array_values($labels),
        );

        return $this;
    }

    public function page(?string $term, ?string $categoryId, ?string $after, int $perPage, ?string $sort = null): DirectoryPage
    {
        $this->requests[] = [$term, $categoryId, $after, $perPage];
        $this->sorts[] = $sort;
        if (!$this->categoryExists) {
            throw new CategoryNotFound();
        }
        if (!$this->cursorValid) {
            throw new InvalidStockListCursor();
        }

        return new DirectoryPage($this->products, $this->next);
    }

    public function variantsOf(array $productIds): array
    {
        $this->variantRequests[] = array_map(static fn (ProductId $id): string => $id->toString(), $productIds);
        $found = [];
        foreach ($productIds as $id) {
            if (isset($this->variants[$id->toString()])) {
                $found[$id->toString()] = $this->variants[$id->toString()];
            }
        }

        return $found;
    }

    public function describe(array $productIds, bool $withImages = false): array
    {
        $this->variantRequests[] = array_map(static fn (ProductId $id): string => $id->toString(), $productIds);
        $found = [];
        foreach ($productIds as $id) {
            foreach ($this->products as $product) {
                if ($product->id->toString() === $id->toString()) {
                    $found[$id->toString()] = new DescribedProduct($product, $this->variants[$id->toString()] ?? []);
                }
            }
        }

        return $found;
    }
}
