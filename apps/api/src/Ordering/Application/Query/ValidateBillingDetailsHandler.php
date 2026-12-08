<?php

declare(strict_types=1);

namespace App\Ordering\Application\Query;

use App\Ordering\Domain\BillingDetails;
use App\Ordering\Domain\InvalidBillingDetails;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler(bus: 'query.bus')]
final readonly class ValidateBillingDetailsHandler
{
    /**
     * @throws InvalidBillingDetails
     */
    public function __invoke(ValidateBillingDetails $query): BillingDetailsView
    {
        $details = BillingDetails::of($query->type, $query->name, $query->nip, $query->street, $query->postalCode, $query->city);

        return new BillingDetailsView($details->type(), $details->name(), $details->nip(), $details->street(), $details->postalCode(), $details->city());
    }
}
