<?php

declare(strict_types=1);

namespace App\Customer\Application\Port;

/**
 * The products of the catalog a customer can see in the store: the ones that exist and are published.
 */
interface PublishedProducts
{
    /**
     * @param list<string> $productIds lower-case UUIDs
     *
     * @return list<string> the given ids that are published, in the given order
     */
    public function among(array $productIds): array;
}
