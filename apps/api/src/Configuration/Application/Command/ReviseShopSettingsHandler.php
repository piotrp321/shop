<?php

declare(strict_types=1);

namespace App\Configuration\Application\Command;

use App\Configuration\Domain\InvalidShopSettings;
use App\Configuration\Domain\KsefSettings;
use App\Configuration\Domain\SellerDetails;
use App\Configuration\Domain\ShopSettingsModifiedConcurrently;
use App\Configuration\Domain\ShopSettingsRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Revises the settings in the transaction of command.bus, without a lock: the values (422), the version the revision
 * is based on (409), then the save, whose versioned UPDATE checks the version once more.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class ReviseShopSettingsHandler
{
    public function __construct(private ShopSettingsRepository $settings)
    {
    }

    /**
     * @throws InvalidShopSettings
     * @throws ShopSettingsModifiedConcurrently
     */
    public function __invoke(ReviseShopSettings $command): void
    {
        $seller = SellerDetails::of($command->sellerName, $command->sellerNip, $command->sellerStreet, $command->sellerPostalCode, $command->sellerCity);
        $settings = $this->settings->get();
        if ($settings->version() !== $command->expectedVersion) {
            throw new ShopSettingsModifiedConcurrently();
        }
        $settings->revise($seller, new KsefSettings($command->ksefEnabled, $command->ksefSimulateRejections));
        $this->settings->save($settings);
    }
}
