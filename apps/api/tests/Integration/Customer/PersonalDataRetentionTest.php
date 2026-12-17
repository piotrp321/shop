<?php

declare(strict_types=1);

namespace App\Tests\Integration\Customer;

use App\Customer\Infrastructure\Persistence\Doctrine\DoctrineAddressBookRepository;
use App\Customer\Infrastructure\Persistence\Doctrine\DoctrineWishlistRepository;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The queries behind customer:forget-deleted-accounts on shop_test, rolled back after each test (the same as
 * RememberBillingDetailsTest for the billing details): the accounts are asked about oldest check first, a checked
 * account goes to the end, and forgetting one account removes every row of it and no row of another. The command
 * itself is tested on doubles (AddressesOfDeletedAccountsTest); these are the queries it relies on.
 */
final class PersonalDataRetentionTest extends KernelTestCase
{
    private const string OLD = 'kc-retention-old';
    private const string NEW = 'kc-retention-new';

    /**
     * @return iterable<string, array{string}>
     */
    public static function stores(): iterable
    {
        yield 'addresses' => ['addresses'];
        yield 'favourites' => ['favourites'];
    }

    #[DataProvider('stores')]
    public function testTheAccountCheckedLongestAgoIsAskedAboutFirstAndACheckedOneGoesToTheEnd(string $store): void
    {
        $this->insert($store, self::NEW, 2, '2026-12-02 10:00:00+00');
        $this->insert($store, self::OLD, 2, '2026-12-01 10:00:00+00');

        self::assertSame([self::OLD, self::NEW], $this->ours($this->leastRecentlyChecked($store, 1000000)), 'an account with two rows is one account');

        $this->markChecked($store, self::OLD, new \DateTimeImmutable('2026-12-03 10:00:00+00'));

        self::assertSame([self::NEW, self::OLD], $this->ours($this->leastRecentlyChecked($store, 1000000)));
        self::assertSame(
            ['2026-12-03 10:00:00+00', '2026-12-03 10:00:00+00', '2026-12-02 10:00:00+00', '2026-12-02 10:00:00+00'],
            $this->checkedAtOfAllRows($store, [self::OLD, self::NEW]),
            'every row of the checked account has the new time and no row of the other is touched',
        );
    }

    #[DataProvider('stores')]
    public function testTheBatchIsCutToTheLimit(string $store): void
    {
        $this->connection()->executeStatement('DELETE FROM '.self::table($store));
        $this->insert($store, self::NEW, 1, '2026-12-02 10:00:00+00');
        $this->insert($store, self::OLD, 1, '2026-12-01 10:00:00+00');

        self::assertSame([self::OLD], $this->leastRecentlyChecked($store, 1));
    }

    #[DataProvider('stores')]
    public function testForgettingAnAccountRemovesEveryRowOfItAndNoRowOfAnother(string $store): void
    {
        $this->insert($store, self::OLD, 2, '2026-12-01 10:00:00+00');
        $this->insert($store, self::NEW, 2, '2026-12-02 10:00:00+00');

        $this->forget($store, self::OLD);

        self::assertSame(0, $this->rowCount($store, self::OLD));
        self::assertSame(2, $this->rowCount($store, self::NEW));
        self::assertSame([self::NEW], $this->ours($this->leastRecentlyChecked($store, 1000000)), 'a forgotten account is not asked about again');
    }

    private function insert(string $store, string $customerId, int $rows, string $checkedAt): void
    {
        for ($i = 1; $i <= $rows; ++$i) {
            if ('addresses' === $store) {
                $this->connection()->executeStatement(
                    'INSERT INTO customer_address (id, customer_id, full_name, phone, street, postal_code, city, is_default, created_at, checked_at) VALUES (gen_random_uuid(), ?, ?, ?, ?, ?, ?, '.(1 === $i ? 'true' : 'false').', now(), ?)',
                    [$customerId, 'Jan Kowalski', '600100200', 'Długa '.$i, '00-950', 'Warszawa', $checkedAt],
                );
            } else {
                $this->connection()->executeStatement(
                    'INSERT INTO customer_wishlist_item (customer_id, product_id, created_at, checked_at) VALUES (?, gen_random_uuid(), now(), ?)',
                    [$customerId, $checkedAt],
                );
            }
        }
    }

    /**
     * @return list<string>
     */
    private function leastRecentlyChecked(string $store, int $limit): array
    {
        return 'addresses' === $store ? $this->addresses()->leastRecentlyChecked($limit) : $this->wishlists()->leastRecentlyChecked($limit);
    }

    private function markChecked(string $store, string $customerId, \DateTimeImmutable $at): void
    {
        'addresses' === $store ? $this->addresses()->markChecked($customerId, $at) : $this->wishlists()->markChecked($customerId, $at);
    }

    private function forget(string $store, string $customerId): void
    {
        'addresses' === $store ? $this->addresses()->forget($customerId) : $this->wishlists()->forget($customerId);
    }

    private function rowCount(string $store, string $customerId): int
    {
        $count = $this->connection()->fetchOne('SELECT count(*) FROM '.self::table($store).' WHERE customer_id = ?', [$customerId]);
        \assert(\is_int($count));

        return $count;
    }

    /**
     * @param list<string> $customerIds
     *
     * @return list<string> the checked_at of every row of these accounts, UTC, newest first
     */
    private function checkedAtOfAllRows(string $store, array $customerIds): array
    {
        $rows = $this->connection()->fetchFirstColumn(
            "SELECT to_char(checked_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS\"+00\"') FROM ".self::table($store).' WHERE customer_id IN (?, ?) ORDER BY checked_at DESC, customer_id',
            $customerIds,
        );

        return array_map(static function (mixed $at): string {
            \assert(\is_string($at));

            return $at;
        }, $rows);
    }

    private static function table(string $store): string
    {
        return 'addresses' === $store ? 'customer_address' : 'customer_wishlist_item';
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string> the accounts of this test, in the order asked about
     */
    private function ours(array $ids): array
    {
        return array_values(array_filter($ids, static fn (string $id): bool => str_starts_with($id, 'kc-retention-')));
    }

    private function addresses(): DoctrineAddressBookRepository
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);

        return new DoctrineAddressBookRepository($entityManager);
    }

    private function wishlists(): DoctrineWishlistRepository
    {
        return new DoctrineWishlistRepository($this->connection());
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
