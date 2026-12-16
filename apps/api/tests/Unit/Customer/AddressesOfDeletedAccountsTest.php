<?php

declare(strict_types=1);

namespace App\Tests\Unit\Customer;

use App\Customer\Application\AddressesOfDeletedAccounts;
use App\Customer\Application\Port\Clock;
use App\Customer\Application\Port\CustomerAccounts;
use App\Customer\Domain\AddressBook;
use App\Customer\Domain\AddressBookRepository;
use App\Customer\Domain\Wishlist;
use App\Customer\Domain\WishlistRepository;
use PHPUnit\Framework\TestCase;

/**
 * The favourite products end with the account like the addresses do (docs/features/wishlist/spec.md): a customer that
 * Keycloak no longer has loses them, one that remains is marked as checked, and Keycloak is asked once per customer.
 */
final class AddressesOfDeletedAccountsTest extends TestCase
{
    public function testTheFavouritesOfADeletedAccountAreRemovedAndTheOthersAreMarkedChecked(): void
    {
        $wishlists = new RecordingWishlists(['alive', 'gone']);
        $accounts = new ExistingAccounts(['alive']);

        self::assertSame(1, $this->cleanup(new RecordingBooks([]), $wishlists, $accounts)->forgetDeleted(10));

        self::assertSame(['gone'], $wishlists->forgotten);
        self::assertSame(['alive'], $wishlists->checked);
    }

    public function testACustomerWithAddressesAndFavouritesIsAskedAboutOnceAndLosesBoth(): void
    {
        $books = new RecordingBooks(['gone']);
        $wishlists = new RecordingWishlists(['gone']);
        $accounts = new ExistingAccounts([]);

        self::assertSame(1, $this->cleanup($books, $wishlists, $accounts)->forgetDeleted(10));

        self::assertSame(['gone'], $accounts->asked);
        self::assertSame(['gone'], $books->forgotten);
        self::assertSame(['gone'], $wishlists->forgotten);
    }

    private function cleanup(RecordingBooks $books, RecordingWishlists $wishlists, ExistingAccounts $accounts): AddressesOfDeletedAccounts
    {
        return new AddressesOfDeletedAccounts($books, $wishlists, $accounts, new class implements Clock {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable('2026-12-12T10:00:00+00:00');
            }
        });
    }
}

final class ExistingAccounts implements CustomerAccounts
{
    /** @var list<string> */
    public array $asked = [];

    /**
     * @param list<string> $existing
     */
    public function __construct(private readonly array $existing)
    {
    }

    public function exists(string $customerId): bool
    {
        $this->asked[] = $customerId;

        return \in_array($customerId, $this->existing, true);
    }
}

final class RecordingBooks implements AddressBookRepository
{
    /** @var list<string> */
    public array $forgotten = [];

    /**
     * @param list<string> $customers
     */
    public function __construct(private readonly array $customers)
    {
    }

    public function lock(string $customerId): AddressBook
    {
        throw new \LogicException('Not used.');
    }

    public function get(string $customerId): AddressBook
    {
        throw new \LogicException('Not used.');
    }

    public function save(AddressBook $book): void
    {
    }

    public function leastRecentlyChecked(int $limit): array
    {
        return \array_slice($this->customers, 0, $limit);
    }

    public function markChecked(string $customerId, \DateTimeImmutable $at): void
    {
    }

    public function forget(string $customerId): void
    {
        $this->forgotten[] = $customerId;
    }
}

final class RecordingWishlists implements WishlistRepository
{
    /** @var list<string> */
    public array $forgotten = [];
    /** @var list<string> */
    public array $checked = [];

    /**
     * @param list<string> $customers
     */
    public function __construct(private readonly array $customers)
    {
    }

    public function lock(string $customerId): Wishlist
    {
        throw new \LogicException('Not used.');
    }

    public function get(string $customerId): Wishlist
    {
        throw new \LogicException('Not used.');
    }

    public function save(Wishlist $wishlist, \DateTimeImmutable $now): void
    {
    }

    public function leastRecentlyChecked(int $limit): array
    {
        return \array_slice(array_values(array_diff($this->customers, $this->forgotten)), 0, $limit);
    }

    public function markChecked(string $customerId, \DateTimeImmutable $at): void
    {
        $this->checked[] = $customerId;
    }

    public function forget(string $customerId): void
    {
        $this->forgotten[] = $customerId;
    }
}
