<?php

declare(strict_types=1);

namespace App\Customer\Domain;

/**
 * The favourite products of a customer (docs/features/wishlist/spec.md, D1–D5): product ids, the newest first, at most
 * LIMIT of them. Ids are UUIDs in lower case; the products themselves are not checked, the page of the list leaves out
 * the ones that no longer exist.
 */
final class Wishlist
{
    public const int LIMIT = 500;

    /**
     * @param list<string> $productIds
     */
    private function __construct(private readonly string $customerId, private array $productIds)
    {
    }

    /**
     * @param list<string> $productIds the newest first
     */
    public static function reconstitute(string $customerId, array $productIds): self
    {
        return new self($customerId, $productIds);
    }

    public function customerId(): string
    {
        return $this->customerId;
    }

    /**
     * @return list<string> the newest first
     */
    public function productIds(): array
    {
        return $this->productIds;
    }

    /**
     * A product already on the list stays where it is.
     *
     * @throws WishlistLimitReached
     */
    public function add(string $productId): void
    {
        if (\in_array($productId, $this->productIds, true)) {
            return;
        }
        if (\count($this->productIds) >= self::LIMIT) {
            throw new WishlistLimitReached();
        }
        array_unshift($this->productIds, $productId);
    }

    public function remove(string $productId): void
    {
        $this->productIds = array_values(array_filter($this->productIds, static fn (string $id): bool => $id !== $productId));
    }

    /**
     * The products of a guest join the list without repeats, behind the ones of the account (the products of the
     * account come first); what does not fit under the limit is left out.
     *
     * @param list<string> $productIds the list of the guest, the newest first
     */
    public function merge(array $productIds): void
    {
        $known = array_flip($this->productIds);
        foreach ($productIds as $productId) {
            if (\count($this->productIds) >= self::LIMIT) {
                return;
            }
            if (!isset($known[$productId])) {
                $known[$productId] = true;
                $this->productIds[] = $productId;
            }
        }
    }
}
