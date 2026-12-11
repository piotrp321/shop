<?php

declare(strict_types=1);

namespace App\Customer\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A saved address of a customer (docs/features/checkout-delivery/spec.md, D1), written by DoctrineAddressBookRepository
 * under the lock of the customer. At most one default per customer (partial unique index); `checked_at` is the last
 * time customer:forget-deleted-accounts found the account in Keycloak.
 */
#[ORM\Entity]
#[ORM\Table(name: 'customer_address')]
#[ORM\Index(name: 'customer_address_customer_idx', columns: ['customer_id', 'created_at'])]
#[ORM\Index(name: 'customer_address_checked_idx', columns: ['checked_at', 'customer_id'])]
#[ORM\UniqueConstraint(name: 'customer_address_default_key', columns: ['customer_id'], options: ['where' => 'is_default'])]
class CustomerAddressRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public readonly string $id,
        #[ORM\Column(length: 255)]
        public readonly string $customerId,
        #[ORM\Column(length: 100)]
        public string $fullName,
        #[ORM\Column(length: 12)]
        public string $phone,
        #[ORM\Column(length: 100)]
        public string $street,
        #[ORM\Column(length: 6)]
        public string $postalCode,
        #[ORM\Column(length: 60)]
        public string $city,
        #[ORM\Column(type: Types::BOOLEAN)]
        public bool $isDefault,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $createdAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $checkedAt,
    ) {
    }
}
