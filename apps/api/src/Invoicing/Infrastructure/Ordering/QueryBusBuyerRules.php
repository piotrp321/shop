<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Ordering;

use App\Invoicing\Application\Port\BuyerRules;
use App\Invoicing\Domain\Buyer;
use App\Ordering\Application\Query\BillingDetailsView;
use App\Ordering\Application\Query\ValidateBillingDetails;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The rules of the checkout through Ordering's query ValidateBillingDetails; its refusal (InvalidBillingDetails, 422
 * with the field) passes through. The shop sells in Poland, so the country is PL as in the copy of an order.
 */
final class QueryBusBuyerRules implements BuyerRules
{
    use HandleTrait;

    private const string COUNTRY = 'PL';

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function buyerOf(string $type, string $name, ?string $nip, string $street, string $postalCode, string $city): Buyer
    {
        /** @var BillingDetailsView $details */
        $details = $this->handle(new ValidateBillingDetails($type, $name, $nip, $street, $postalCode, $city));

        return null === $details->nip
            ? Buyer::person($details->name, $details->street, $details->postalCode, $details->city, self::COUNTRY)
            : Buyer::company($details->name, $details->nip, $details->street, $details->postalCode, $details->city, self::COUNTRY);
    }
}
