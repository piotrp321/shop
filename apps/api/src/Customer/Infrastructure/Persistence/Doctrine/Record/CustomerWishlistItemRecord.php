<?php

declare(strict_types=1);

namespace App\Customer\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A favourite product of a customer (docs/features/wishlist/spec.md, D1), written by DoctrineWishlistRepository under
 * the lock of the customer. `checked_at` is the last time customer:forget-deleted-accounts found the account in Keycloak.
 */
#[ORM\Entity]
#[ORM\Table(name: 'customer_wishlist_item')]
#[ORM\Index(name: 'customer_wishlist_item_checked_idx', columns: ['checked_at', 'customer_id'])]
class CustomerWishlistItemRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        public readonly string $customerId,
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public readonly string $productId,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $createdAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $checkedAt,
    ) {
    }
}
