<?php

declare(strict_types=1);

namespace App\Configuration\Application\Query;

use App\Configuration\Domain\ShopSettings;

final readonly class ShopSettingsView
{
    public function __construct(
        public string $sellerName,
        public string $sellerNip,
        public string $sellerStreet,
        public string $sellerPostalCode,
        public string $sellerCity,
        public string $sellerCountry,
        public bool $ksefEnabled,
        public bool $ksefSimulateRejections,
        public int $version,
    ) {
    }

    public static function of(ShopSettings $settings): self
    {
        $seller = $settings->seller();

        return new self(
            $seller->name(),
            $seller->nip(),
            $seller->street(),
            $seller->postalCode(),
            $seller->city(),
            $seller->country(),
            $settings->ksef()->enabled,
            $settings->ksef()->simulateRejections,
            $settings->version(),
        );
    }
}
