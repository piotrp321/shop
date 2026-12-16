<?php

declare(strict_types=1);

namespace App\Configuration\Application\Command;

use App\Configuration\Application\Audit\ConfigurationAudit;
use App\Configuration\Domain\InvalidShopSettings;
use App\Configuration\Domain\KsefSettings;
use App\Configuration\Domain\SellerDetails;
use App\Configuration\Domain\ShopSettingsModifiedConcurrently;
use App\Configuration\Domain\ShopSettingsRepository;
use App\Shared\Application\Audit\AuditChange;
use App\Shared\Application\Audit\AuditTrail;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Revises the settings in the transaction of command.bus, without a lock: the values (422), the version the revision
 * is based on (409), then the save, whose versioned UPDATE checks the version once more. It returns the names of the
 * fields that changed (none: nothing changed), for the log of the caller after the transaction has committed.
 */
#[AsMessageHandler(bus: 'command.bus')]
final readonly class ReviseShopSettingsHandler
{
    public function __construct(private ShopSettingsRepository $settings, private AuditTrail $audit)
    {
    }

    /**
     * @return list<string>
     *
     * @throws InvalidShopSettings
     * @throws ShopSettingsModifiedConcurrently
     */
    public function __invoke(ReviseShopSettings $command): array
    {
        $seller = SellerDetails::of($command->sellerName, $command->sellerNip, $command->sellerStreet, $command->sellerPostalCode, $command->sellerCity);
        $settings = $this->settings->get();
        if ($settings->version() !== $command->expectedVersion) {
            throw new ShopSettingsModifiedConcurrently();
        }
        $ksef = new KsefSettings($command->ksefEnabled, $command->ksefSimulateRejections);
        $changed = $this->changedFields($settings->seller(), $settings->ksef(), $seller, $ksef);
        $before = ConfigurationAudit::state($settings);
        $settings->revise($seller, $ksef);
        $this->settings->save($settings);
        if ([] === $changed) {
            $this->audit->noChange();
        } else {
            $this->audit->record(AuditChange::updated(ConfigurationAudit::shopSettings(), ConfigurationAudit::SETTINGS_ID, 'Ustawienia sklepu', $before, ConfigurationAudit::state($settings)));
        }

        return $changed;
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
