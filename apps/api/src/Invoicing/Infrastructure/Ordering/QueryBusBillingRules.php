<?php

declare(strict_types=1);

namespace App\Invoicing\Infrastructure\Ordering;

use App\Invoicing\Application\Port\BillingRules;
use App\Invoicing\Domain\BillingProfile;
use App\Invoicing\Domain\InvalidBillingProfile;
use App\Ordering\Application\Query\BillingDetailsView;
use App\Ordering\Application\Query\ValidateBillingDetails;
use App\Ordering\Domain\InvalidBillingDetails;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\HandleTrait;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The rules of the checkout through Ordering's query ValidateBillingDetails; its refusal keeps the field and the
 * message, so the API answers with a violation at the field.
 */
final class QueryBusBillingRules implements BillingRules
{
    use HandleTrait;

    public function __construct(#[Autowire(service: 'query.bus')] MessageBusInterface $queryBus)
    {
        $this->messageBus = $queryBus;
    }

    public function profileOf(string $type, string $name, ?string $nip, string $street, string $postalCode, string $city): BillingProfile
    {
        try {
            /** @var BillingDetailsView $details */
            $details = $this->handle(new ValidateBillingDetails($type, $name, $nip, $street, $postalCode, $city));
        } catch (InvalidBillingDetails $refused) {
            throw InvalidBillingProfile::at($refused->field, $refused->getMessage());
        }

        return BillingProfile::stored($details->type, $details->name, $details->nip, $details->street, $details->postalCode, $details->city);
    }
}
