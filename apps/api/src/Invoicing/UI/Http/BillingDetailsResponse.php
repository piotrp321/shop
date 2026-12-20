<?php

declare(strict_types=1);

namespace App\Invoicing\UI\Http;

use App\Invoicing\Application\Query\BillingDetailsView;

final readonly class BillingDetailsResponse
{
    public function __construct(
        public string $type,
        public string $name,
        public ?string $nip,
        public string $street,
        public string $postalCode,
        public string $city,
        public string $country,
    ) {
    }

    public static function of(BillingDetailsView $view): self
    {
        return new self($view->type, $view->name, $view->nip, $view->street, $view->postalCode, $view->city, $view->country);
    }
}
