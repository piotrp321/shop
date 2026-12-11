<?php

declare(strict_types=1);

namespace App\Customer\Infrastructure\Persistence\Doctrine;

use App\Customer\Domain\Address;
use App\Customer\Domain\AddressBook;
use App\Customer\Domain\AddressBookRepository;
use App\Customer\Domain\SavedAddress;
use App\Customer\Infrastructure\Persistence\Doctrine\Record\CustomerAddressRecord;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The book as CustomerAddressRecord rows. The lock is a transaction-level advisory lock on the customer (a book
 * without rows has nothing to lock), so two writes of one customer run one after the other and the limit and the
 * one default hold.
 */
final readonly class DoctrineAddressBookRepository implements AddressBookRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function lock(string $customerId): AddressBook
    {
        $this->entityManager->getConnection()->executeQuery("SELECT pg_advisory_xact_lock(hashtextextended('customer_address:' || ?, 0))", [$customerId]);

        return $this->get($customerId);
    }

    public function get(string $customerId): AddressBook
    {
        $records = $this->records($customerId, refresh: true);

        $default = null;
        $addresses = [];
        foreach ($records as $record) {
            $addresses[] = new SavedAddress($record->id, Address::stored($record->fullName, $record->phone, $record->street, $record->postalCode, $record->city), $record->createdAt);
            if ($record->isDefault) {
                $default = $record->id;
            }
        }

        return AddressBook::reconstitute($customerId, $addresses, $default);
    }

    public function save(AddressBook $book): void
    {
        $records = [];
        foreach ($this->records($book->customerId(), refresh: false) as $record) {
            $records[$record->id] = $record;
        }
        $kept = [];
        foreach ($book->addresses() as $saved) {
            $address = $saved->address;
            $record = $records[$saved->id] ?? null;
            if (null === $record) {
                $record = new CustomerAddressRecord($saved->id, $book->customerId(), $address->fullName, $address->phone, $address->street, $address->postalCode, $address->city, false, $saved->createdAt, $saved->createdAt);
                $this->entityManager->persist($record);
            }
            $record->fullName = $address->fullName;
            $record->phone = $address->phone;
            $record->street = $address->street;
            $record->postalCode = $address->postalCode;
            $record->city = $address->city;
            $record->isDefault = false;
            $kept[$saved->id] = $record;
        }
        foreach (array_diff_key($records, $kept) as $removed) {
            $this->entityManager->remove($removed);
        }
        // Every default off first: the partial unique index is checked row by row.
        $this->entityManager->flush();

        $default = $book->defaultId();
        if (null !== $default && isset($kept[$default])) {
            $kept[$default]->isDefault = true;
            $this->entityManager->flush();
        }
    }

    public function leastRecentlyChecked(int $limit): array
    {
        // Rows, not groups, so the index (checked_at, customer_id) reads only $limit of them; markChecked moves every
        // row of a checked customer to the end, so a customer seen twice here is one customer fewer in this batch.
        /** @var list<string> $ids */
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT customer_id FROM customer_address ORDER BY checked_at, customer_id LIMIT ?',
            [$limit],
        );

        return array_values(array_unique($ids));
    }

    public function markChecked(string $customerId, \DateTimeImmutable $at): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE customer_address SET checked_at = ? WHERE customer_id = ?',
            [$at->format(\DATE_ATOM), $customerId],
        );
    }

    public function forget(string $customerId): void
    {
        $this->entityManager->getConnection()->executeStatement('DELETE FROM customer_address WHERE customer_id = ?', [$customerId]);
    }

    /**
     * @return list<CustomerAddressRecord> oldest first
     */
    private function records(string $customerId, bool $refresh): array
    {
        $query = $this->entityManager->createQueryBuilder()
            ->select('a')->from(CustomerAddressRecord::class, 'a')
            ->where('a.customerId = :customerId')
            ->orderBy('a.createdAt')->addOrderBy('a.id')
            ->setParameter('customerId', $customerId)
            ->getQuery();
        if ($refresh) {
            $query->setHint(\Doctrine\ORM\Query::HINT_REFRESH, true);
        }

        /** @var list<CustomerAddressRecord> */
        return $query->getResult();
    }
}
