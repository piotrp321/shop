<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http;

use App\Invoicing\Application\Query\BillingDetailsView;
use App\Invoicing\Domain\BillingProfile;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The remembered billing details of the customer, which the checkout fills its other billing details with.', required: ['type', 'name', 'nip', 'street', 'postalCode', 'city', 'country'])]
final readonly class BillingDetailsResponse
{
    public function __construct(
        #[OA\Property(enum: [BillingProfile::COMPANY, BillingProfile::PERSON], example: 'company')]
        public string $type,
        #[OA\Property(example: 'Firma Żółw sp. z o.o.')]
        public string $name,
        #[OA\Property(description: 'Ten digits for a company, null for a person.', nullable: true, example: '5260250274')]
        public ?string $nip,
        #[OA\Property(example: 'ul. Długa 5/3')]
        public string $street,
        #[OA\Property(example: '00-950')]
        public string $postalCode,
        #[OA\Property(example: 'Warszawa')]
        public string $city,
        #[OA\Property(description: 'Always PL.', example: 'PL')]
        public string $country,
    ) {
    }

    public static function of(BillingDetailsView $view): self
    {
        return new self($view->type, $view->name, $view->nip, $view->street, $view->postalCode, $view->city, $view->country);
    }
}
