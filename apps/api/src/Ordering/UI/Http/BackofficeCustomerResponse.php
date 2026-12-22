<?php

declare(strict_types=1);

namespace App\Ordering\UI\Http;

use App\Ordering\Application\View\BackofficeCustomerView;

final readonly class BackofficeCustomerResponse
{
    /**
     * @param list<BackofficeCustomerSavedAddressResponse> $savedAddresses
     */
    public function __construct(
        public string $customerId,
        public BackofficeCustomerContactResponse $contact,
        public BackofficeCustomerSummaryResponse $summary,
        public array $savedAddresses,
    ) {
    }

    public static function of(BackofficeCustomerView $customer): self
    {
        return new self(
            $customer->customerId,
            new BackofficeCustomerContactResponse($customer->email, $customer->fullName, $customer->phone),
            new BackofficeCustomerSummaryResponse(
                $customer->orderCount,
                $customer->paidCount,
                $customer->paidGross,
                $customer->refundedGross,
                $customer->currency,
                BackofficeCustomerListItemResponse::utc($customer->firstOrderAt),
                BackofficeCustomerListItemResponse::utc($customer->lastOrderAt),
            ),
            array_map(BackofficeCustomerSavedAddressResponse::of(...), $customer->savedAddresses),
        );
    }
}
