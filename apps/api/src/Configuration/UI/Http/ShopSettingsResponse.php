<?php

declare(strict_types=1);

namespace App\Configuration\UI\Http;

use App\Configuration\Application\Query\ShopSettingsView;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The business settings of the shop: the seller of the invoices and the KSeF fake.', required: ['sellerName', 'sellerNip', 'sellerStreet', 'sellerPostalCode', 'sellerCity', 'sellerCountry', 'ksefEnabled', 'ksefSimulateRejections', 'version'])]
final readonly class ShopSettingsResponse
{
    public function __construct(
        #[OA\Property(example: 'Sklep Demo sp. z o.o.')]
        public string $sellerName,
        #[OA\Property(description: 'Ten digits.', example: '1234563218')]
        public string $sellerNip,
        #[OA\Property(example: 'ul. Prosta 1')]
        public string $sellerStreet,
        #[OA\Property(example: '00-001')]
        public string $sellerPostalCode,
        #[OA\Property(example: 'Warszawa')]
        public string $sellerCity,
        #[OA\Property(description: 'Always PL.', example: 'PL')]
        public string $sellerCountry,
        #[OA\Property(description: 'New documents are sent to the KSeF fake.', example: true)]
        public bool $ksefEnabled,
        #[OA\Property(description: 'The KSeF fake refuses the documents sent to it.', example: false)]
        public bool $ksefSimulateRejections,
        #[OA\Property(description: 'Version of the settings, for the optimistic locking of changes.', example: 1)]
        public int $version,
    ) {
    }

    public static function of(ShopSettingsView $settings): self
    {
        return new self(
            $settings->sellerName,
            $settings->sellerNip,
            $settings->sellerStreet,
            $settings->sellerPostalCode,
            $settings->sellerCity,
            $settings->sellerCountry,
            $settings->ksefEnabled,
            $settings->ksefSimulateRejections,
            $settings->version,
        );
    }
}
