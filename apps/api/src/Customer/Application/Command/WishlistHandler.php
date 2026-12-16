<?php

declare(strict_types=1);

namespace App\Customer\Application\Command;

use App\Customer\Application\Port\Clock;
use App\Customer\Application\Port\PublishedProducts;
use App\Customer\Application\Query\ListWishlist;
use App\Customer\Domain\Wishlist;
use App\Customer\Domain\WishlistLimitReached;
use App\Customer\Domain\WishlistRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The favourite products of the customer (docs/features/wishlist/spec.md). Every write locks the list of the customer
 * and answers with the whole list of product ids, the newest first.
 */
final readonly class WishlistHandler
{
    public function __construct(private WishlistRepository $lists, private Clock $clock, private PublishedProducts $products)
    {
    }

    /**
     * @return list<string>
     */
    #[AsMessageHandler(bus: 'query.bus')]
    public function list(ListWishlist $query): array
    {
        return $this->lists->get($query->customerId)->productIds();
    }

    /**
     * @return list<string>
     *
     * @throws WishlistLimitReached
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function add(AddToWishlist $command): array
    {
        return $this->write($command->customerId, static fn (Wishlist $list) => $list->add(strtolower($command->productId)));
    }

    /**
     * @return list<string>
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function remove(RemoveFromWishlist $command): array
    {
        return $this->write($command->customerId, static fn (Wishlist $list) => $list->remove(strtolower($command->productId)));
    }

    /**
     * @return list<string>
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function merge(MergeWishlist $command): array
    {
        // A guest list may hold products that are gone or hidden (an old browser, a regenerated catalog): they would take
        // a place of the limit that the customer can neither see nor free.
        $ids = $this->products->among(array_values(array_unique(array_map(strtolower(...), $command->productIds))));
        $this->write($command->customerId, static fn (Wishlist $list) => $list->merge($ids));

        // Read back in the order of a later GET: the products of the guest are the newest, so they come first.
        return $this->lists->get($command->customerId)->productIds();
    }

    /**
     * @param callable(Wishlist): void $change
     *
     * @return list<string>
     */
    private function write(string $customerId, callable $change): array
    {
        $list = $this->lists->lock($customerId);
        $change($list);
        $this->lists->save($list, $this->clock->now());

        return $list->productIds();
    }
}
