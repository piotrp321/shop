<?php

declare(strict_types=1);

namespace App\Configuration\Application\Audit;

use App\Configuration\Domain\ShopSettings;
use App\Shared\Application\Audit\AuditResource;

/**
 * The audit resource of the business settings of the shop (docs/features/audit-log/spec.md, "Zawartość wpisu (D4)"):
 * the details of the seller (the company, not a customer) and the switches of KSeF.
 */
final class ConfigurationAudit
{
    /** The id of the one settings record. */
    public const string SETTINGS_ID = 'shop';

    public static function shopSettings(): AuditResource
    {
        return new AuditResource('shop_settings', [
            'sellerName', 'sellerNip', 'sellerStreet', 'sellerPostalCode', 'sellerCity', 'ksefEnabled', 'ksefSimulateRejections',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function state(ShopSettings $settings): array
    {
        return [
            'sellerName' => $settings->seller()->name(),
            'sellerNip' => $settings->seller()->nip(),
            'sellerStreet' => $settings->seller()->street(),
            'sellerPostalCode' => $settings->seller()->postalCode(),
            'sellerCity' => $settings->seller()->city(),
            'ksefEnabled' => $settings->ksef()->enabled,
            'ksefSimulateRejections' => $settings->ksef()->simulateRejections,
        ];
    }
}
