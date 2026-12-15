<?php

declare(strict_types=1);

namespace App\Configuration\Application\Command;

use App\Configuration\Domain\InvalidShopSettings;
use App\Configuration\Domain\KsefSettings;
use App\Configuration\Domain\SellerDetails;
use App\Configuration\Domain\ShopSettingsModifiedConcurrently;
use App\Configuration\Domain\ShopSettingsRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Revises the settings in the transaction of command.bus, without a lock: the values (422), the version the revision
 * is based on (409), then the save, whose versioned UPDATE checks the version once more. A revision that changes
 * something is logged: who and which fields, never the values (the NIP and the address are data of the seller).
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class ReviseShopSettingsHandler
{
    public const string LOG_MESSAGE = 'shop_settings_revised';

    public function __construct(private ShopSettingsRepository $settings, private LoggerInterface $logger)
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
        $ksef = new KsefSettings($command->ksefEnabled, $command->ksefSimulateRejections);
        $changed = $this->changedFields($settings->seller(), $settings->ksef(), $seller, $ksef);
        $settings->revise($seller, $ksef);
        $this->settings->save($settings);
        if ([] !== $changed) {
            $this->logger->info(self::LOG_MESSAGE, ['actor' => $command->actorId, 'fields' => $changed, 'version' => $command->expectedVersion + 1]);
        }
    }

    /**
     * @return list<string>
     */
    private function changedFields(SellerDetails $oldSeller, KsefSettings $oldKsef, SellerDetails $seller, KsefSettings $ksef): array
    {
        $fields = [
            'sellerName' => $oldSeller->name() !== $seller->name(),
            'sellerNip' => $oldSeller->nip() !== $seller->nip(),
            'sellerStreet' => $oldSeller->street() !== $seller->street(),
            'sellerPostalCode' => $oldSeller->postalCode() !== $seller->postalCode(),
            'sellerCity' => $oldSeller->city() !== $seller->city(),
            'ksefEnabled' => $oldKsef->enabled !== $ksef->enabled,
            'ksefSimulateRejections' => $oldKsef->simulateRejections !== $ksef->simulateRejections,
        ];

        return array_keys(array_filter($fields));
    }
}
