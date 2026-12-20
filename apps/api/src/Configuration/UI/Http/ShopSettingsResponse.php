<?php

declare(strict_types=1);

namespace App\Configuration\UI\Http;

use App\Configuration\Application\Query\ShopSettingsView;

final readonly class ShopSettingsResponse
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
