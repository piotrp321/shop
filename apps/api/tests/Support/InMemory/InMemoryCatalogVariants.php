<?php

declare(strict_types=1);

namespace App\Tests\Support\InMemory;

use App\Catalog\Application\Query\GetVariants;
use App\Catalog\Application\Query\VariantInfo;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;

/**
 * A query bus that answers Catalog's GetVariants from a map of variant id => product id, and records the queries.
 */
final class InMemoryCatalogVariants
{
    /** @var list<list<string>> the variant ids of every query */
    public array $asked = [];

    /**
     * @param array<string, string> $productOfVariant
     */
    public function __construct(private readonly array $productOfVariant = [])
    {
    }

    public function queryBus(): MessageBus
    {
        return new MessageBus([new HandleMessageMiddleware(new HandlersLocator([
            GetVariants::class => [function (GetVariants $query): array {
                $this->asked[] = $query->variantIds;
                $variants = [];
                foreach ($query->variantIds as $variantId) {
                    $productId = $this->productOfVariant[$variantId] ?? null;
                    if (null !== $productId) {
                        $variants[$variantId] = new VariantInfo($variantId, $productId, 'standard');
                    }
                }

                return $variants;
            }],
        ]))], unwrapExceptions: true);
    }
}
