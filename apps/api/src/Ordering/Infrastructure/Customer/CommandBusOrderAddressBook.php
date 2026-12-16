<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Customer;

use App\Customer\Application\Command\AddressFields;
use App\Customer\Application\Command\SaveOrderAddress;
use App\Ordering\Application\Port\OrderAddressBook;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A nested dispatch on command.bus: the address is saved in the transaction of the placement (savepoint).
 */
final readonly class CommandBusOrderAddressBook implements OrderAddressBook
{
    public function __construct(#[Autowire(service: 'command.bus')] private MessageBusInterface $commandBus)
    {
    }

    public function save(string $customerId, string $fullName, string $phone, string $street, string $postalCode, string $city): void
    {
        $this->commandBus->dispatch(new SaveOrderAddress($customerId, new AddressFields($fullName, $phone, $street, $postalCode, $city)));
    }
}
