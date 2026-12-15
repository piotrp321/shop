<?php

declare(strict_types=1);

namespace App\Configuration\Application\Command;

/**
 * Replaces the business settings of the shop as the administrator `actorId` wants them, based on the version they saw.
 */
final readonly class ReviseShopSettings
{
    public function __construct(
        public string $actorId,
        public int $expectedVersion,
        public string $sellerName,
        public string $sellerNip,
        public string $sellerStreet,
        public string $sellerPostalCode,
        public string $sellerCity,
        public bool $ksefEnabled,
        public bool $ksefSimulateRejections,
    ) {
    }
}
