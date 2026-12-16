<?php

declare(strict_types=1);

namespace App\Ordering\Infrastructure\Customer;

use App\Customer\Application\Query\AddressView;
use App\Customer\Application\Query\ListAddresses;
use App\Ordering\Application\Port\SavedAddresses;
use App\Ordering\Application\View\SavedAddressView;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The address book of Customer through its query ListAddresses on query.bus.
 */
final class QueryBusSavedAddresses implements SavedAddresses
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function of(string $customerId): array
    {
        $addresses = $this->handle(new ListAddresses($customerId));
        \assert(\is_array($addresses));

        return array_values(array_map(static function (mixed $address): SavedAddressView {
            \assert($address instanceof AddressView);

            return new SavedAddressView($address->fullName, $address->phone, $address->street, $address->postalCode, $address->city, $address->isDefault);
        }, $addresses));
    }
}
