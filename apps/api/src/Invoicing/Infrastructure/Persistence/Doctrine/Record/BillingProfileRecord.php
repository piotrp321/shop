<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The remembered billing details of a customer (docs/features/invoicing/spec.md, "Dane", F4), keyed by the `sub` of
 * the token. A removal keeps the row without its details (type null), with the moment of the removal, so an order
 * processed later than the removal does not bring the details back. Only defines the schema: DbalBillingProfiles reads
 * and writes the rows by DBAL. `checkedAt` is the last time Keycloak was asked whether the account still exists
 * (BillingDetailsOfDeletedAccounts); a new row starts with the moment of its first write.
 */
#[ORM\Entity]
#[ORM\Table(name: 'invoicing_billing_profile')]
#[ORM\Index(name: 'invoicing_billing_profile_check_idx', columns: ['checked_at', 'customer_id'], options: ['where' => '(type IS NOT NULL)'])]
class BillingProfileRecord
{
    #[ORM\Column(length: 7, nullable: true)]
    public ?string $type = null;

    #[ORM\Column(length: 200, nullable: true)]
    public ?string $name = null;

    #[ORM\Column(length: 10, nullable: true)]
    public ?string $nip = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $street = null;

    #[ORM\Column(length: 6, nullable: true)]
    public ?string $postalCode = null;

    #[ORM\Column(length: 60, nullable: true)]
    public ?string $city = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        public readonly string $customerId,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $updatedAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $checkedAt,
    ) {
    }
}
