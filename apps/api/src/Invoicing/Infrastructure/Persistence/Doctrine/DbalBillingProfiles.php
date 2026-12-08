<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Persistence\Doctrine;

use App\Invoicing\Domain\BillingProfile;
use App\Invoicing\Domain\BillingProfileRepository;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * invoicing_billing_profile through DBAL (BillingProfileRecord only defines the schema): each write is one
 * `INSERT … ON CONFLICT … DO UPDATE … WHERE updated_at <= :at` (`<` for an order, so the account wins a tie of the
 * same second), so concurrent writes of one customer wait for each other's row instead of failing on its key, and a
 * write older than the row changes nothing. A removal is the row without its details.
 */
final readonly class DbalBillingProfiles implements BillingProfileRepository
{
    public function __construct(private Connection $connection)
    {
    }

    public function find(string $customerId): ?BillingProfile
    {
        $row = $this->connection->fetchAssociative(
            'SELECT type, name, nip, street, postal_code, city FROM invoicing_billing_profile WHERE customer_id = ? AND type IS NOT NULL',
            [$customerId],
        );
        if (false === $row) {
            return null;
        }
        \assert(\is_string($row['type']) && \is_string($row['name']) && (null === $row['nip'] || \is_string($row['nip'])) && \is_string($row['street']) && \is_string($row['postal_code']) && \is_string($row['city']));

        return BillingProfile::stored($row['type'], $row['name'], $row['nip'], $row['street'], $row['postal_code'], $row['city']);
    }

    public function remember(string $customerId, BillingProfile $profile, \DateTimeImmutable $at): void
    {
        $this->write($customerId, $profile, $at, '<=');
    }

    public function rememberOrder(string $customerId, BillingProfile $profile, \DateTimeImmutable $placedAt): void
    {
        $this->write($customerId, $profile, $placedAt, '<');
    }

    public function forget(string $customerId, \DateTimeImmutable $at): void
    {
        $this->write($customerId, null, $at, '<=');
    }

    public function leastRecentlyChecked(int $limit): array
    {
        /** @var list<string> $ids */
        $ids = $this->connection->fetchFirstColumn('SELECT customer_id FROM invoicing_billing_profile WHERE type IS NOT NULL ORDER BY checked_at, customer_id LIMIT ?', [$limit]);

        return $ids;
    }

    public function markChecked(string $customerId, \DateTimeImmutable $at): void
    {
        $this->connection->executeStatement('UPDATE invoicing_billing_profile SET checked_at = :at WHERE customer_id = :customer', ['at' => $at, 'customer' => $customerId], ['at' => Types::DATETIMETZ_IMMUTABLE]);
    }

    /**
     * @param '<'|'<=' $older how the moment of the row compares to the write that replaces it
     */
    private function write(string $customerId, ?BillingProfile $profile, \DateTimeImmutable $at, string $older): void
    {
        $this->connection->executeStatement(
            'INSERT INTO invoicing_billing_profile AS p (customer_id, type, name, nip, street, postal_code, city, updated_at, checked_at)
             VALUES (:customer, :type, :name, :nip, :street, :postal_code, :city, :at, :at)
             ON CONFLICT (customer_id) DO UPDATE SET type = EXCLUDED.type, name = EXCLUDED.name, nip = EXCLUDED.nip, street = EXCLUDED.street,
                 postal_code = EXCLUDED.postal_code, city = EXCLUDED.city, updated_at = EXCLUDED.updated_at
             WHERE p.updated_at '.$older.' EXCLUDED.updated_at',
            [
                'customer' => $customerId,
                'type' => $profile?->type,
                'name' => $profile?->name,
                'nip' => $profile?->nip,
                'street' => $profile?->street,
                'postal_code' => $profile?->postalCode,
                'city' => $profile?->city,
                'at' => $at,
            ],
            ['at' => Types::DATETIMETZ_IMMUTABLE],
        );
    }
}
