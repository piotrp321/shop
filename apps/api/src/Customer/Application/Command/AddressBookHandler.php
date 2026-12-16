<?php

declare(strict_types=1);

namespace App\Customer\Application\Command;

use App\Customer\Application\Port\Clock;
use App\Customer\Application\Query\AddressView;
use App\Customer\Application\Query\ListAddresses;
use App\Customer\Domain\AddressBook;
use App\Customer\Domain\AddressBookRepository;
use App\Customer\Domain\AddressLimitReached;
use App\Customer\Domain\AddressNotFound;
use App\Customer\Domain\InvalidAddress;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Uid\Uuid;

/**
 * The address book of the customer (docs/features/checkout-delivery/spec.md, D1–D3). Every write locks the book of
 * the customer and answers with the whole list, the default first. SaveOrderAddress runs nested in the transaction
 * of PlaceOrder and never fails on a full book or an address already saved.
 */
final readonly class AddressBookHandler
{
    public function __construct(private AddressBookRepository $books, private Clock $clock)
    {
    }

    /**
     * @return list<AddressView>
     */
    #[AsMessageHandler(bus: 'query.bus')]
    public function list(ListAddresses $query): array
    {
        return AddressView::listOf($this->books->get($query->customerId));
    }

    /**
     * @return list<AddressView>
     *
     * @throws InvalidAddress|AddressLimitReached
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function add(AddAddress $command): array
    {
        $address = $command->fields->address();

        return $this->write($command->customerId, fn (AddressBook $book) => $book->add(self::newId(), $address, $this->clock->now()));
    }

    /**
     * @return list<AddressView>
     *
     * @throws InvalidAddress|AddressNotFound
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function change(ChangeAddress $command): array
    {
        $address = $command->fields->address();

        return $this->write($command->customerId, static fn (AddressBook $book) => $book->change($command->addressId, $address));
    }

    /**
     * @return list<AddressView>
     *
     * @throws AddressNotFound
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function remove(RemoveAddress $command): array
    {
        return $this->write($command->customerId, static fn (AddressBook $book) => $book->remove($command->addressId));
    }

    /**
     * @return list<AddressView>
     *
     * @throws AddressNotFound
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function makeDefault(MakeAddressDefault $command): array
    {
        return $this->write($command->customerId, static fn (AddressBook $book) => $book->makeDefault($command->addressId));
    }

    /**
     * @throws InvalidAddress the order already passed the same rules, so only a broken caller gets it
     */
    #[AsMessageHandler(bus: 'command.bus')]
    public function saveFromOrder(SaveOrderAddress $command): void
    {
        $address = $command->fields->address();
        $this->write($command->customerId, fn (AddressBook $book) => $book->addFromOrder(self::newId(), $address, $this->clock->now()));
    }

    /**
     * @param callable(AddressBook): mixed $change
     *
     * @return list<AddressView>
     */
    private function write(string $customerId, callable $change): array
    {
        $book = $this->books->lock($customerId);
        $change($book);
        $this->books->save($book);

        return AddressView::listOf($book);
    }

    private static function newId(): string
    {
        return Uuid::v7()->toRfc4122();
    }
}
