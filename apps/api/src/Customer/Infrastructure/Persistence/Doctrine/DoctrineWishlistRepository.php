<?php

declare(strict_types=1);

namespace App\Customer\Infrastructure\Persistence\Doctrine;

use App\Customer\Domain\Wishlist;
use App\Customer\Domain\WishlistRepository;
use Doctrine\DBAL\Connection;

/**
 * The list as rows of customer_wishlist_item, written with DBAL. The lock is a transaction-level advisory lock on the
 * customer, so two writes of one customer run one after the other and the limit holds.
 */
final readonly class DoctrineWishlistRepository implements WishlistRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function lock(string $customerId): Wishlist
    {
        $this->connection->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('customer_wishlist_item:' || ?, 0))", [$customerId]);

        return $this->get($customerId);
    }

    public function get(string $customerId): Wishlist
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn(
            'SELECT product_id FROM customer_wishlist_item WHERE customer_id = ? ORDER BY created_at DESC, product_id DESC LIMIT ?',
            [$customerId, Wishlist::LIMIT],
        );

        return Wishlist::reconstitute($customerId, $ids);
    }

    public function save(Wishlist $wishlist, \DateTimeImmutable $now): void
    {
        $customerId = $wishlist->customerId();
        $wanted = $wishlist->productIds();
        /** @var list<string> $stored */
        $stored = $this->connection->fetchFirstColumn('SELECT product_id FROM customer_wishlist_item WHERE customer_id = ?', [$customerId]);

        $removed = array_values(array_diff($stored, $wanted));
        if ([] !== $removed) {
            $this->connection->executeStatement(
                'DELETE FROM customer_wishlist_item WHERE customer_id = ? AND product_id = ANY(CAST(? AS uuid[]))',
                [$customerId, '{'.implode(',', $removed).'}'],
            );
        }
        // Products added together share a second; the order among them is by product id, so the next read may order
        // them differently from the answer of the write (cosmetic).
        $stamp = $now->format(\DATE_ATOM);
        foreach (array_diff($wanted, $stored) as $productId) {
            $this->connection->executeStatement(
                'INSERT INTO customer_wishlist_item (customer_id, product_id, created_at, checked_at) VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING',
                [$customerId, $productId, $stamp, $stamp],
            );
        }
    }

    public function leastRecentlyChecked(int $limit): array
    {
        // Rows, not groups, so the index (checked_at, customer_id) reads only $limit of them; markChecked moves every
        // row of a checked customer to the end.
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn('SELECT customer_id FROM customer_wishlist_item ORDER BY checked_at, customer_id LIMIT ?', [$limit]);

        return array_values(array_unique($ids));
    }

    public function markChecked(string $customerId, \DateTimeImmutable $at): void
    {
        $this->connection->executeStatement('UPDATE customer_wishlist_item SET checked_at = ? WHERE customer_id = ?', [$at->format(\DATE_ATOM), $customerId]);
    }

    public function forget(string $customerId): void
    {
        $this->connection->executeStatement('DELETE FROM customer_wishlist_item WHERE customer_id = ?', [$customerId]);
    }
}
