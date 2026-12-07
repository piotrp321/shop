<?php

declare(strict_types=1);

namespace App\Configuration\Infrastructure\Persistence\Doctrine;

use App\Configuration\Domain\KsefSettings;
use App\Configuration\Domain\SellerDetails;
use App\Configuration\Domain\ShopSettings;
use App\Configuration\Domain\ShopSettingsModifiedConcurrently;
use App\Configuration\Domain\ShopSettingsRepository;
use App\Configuration\Infrastructure\Persistence\Doctrine\Record\ShopSettingsRecord;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;

/**
 * The settings through their record, without locks: a revision is checked by the versioned UPDATE. Every read
 * refreshes a record already in the identity map, so the settings are always read as stored. The texts are read as
 * stored, without the rule of texts (spec api-input-contract, E7).
 */
final readonly class DoctrineShopSettingsRepository implements ShopSettingsRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function get(): ShopSettings
    {
        $record = $this->record() ?? throw new \LogicException('The shop settings are missing: the migration creates them.');

        return ShopSettings::reconstitute(
            SellerDetails::stored($record->sellerName, $record->sellerNip, $record->sellerStreet, $record->sellerPostalCode, $record->sellerCity),
            new KsefSettings($record->ksefEnabled, $record->ksefSimulateRejections),
            $record->version,
        );
    }

    /**
     * The revised settings were read at their version − 1, which the versioned UPDATE checks.
     */
    public function save(ShopSettings $settings): void
    {
        $record = $this->record() ?? throw new ShopSettingsModifiedConcurrently();
        // The versioned UPDATE compares with this value, so a record cached with a newer version cannot make a stale
        // write pass.
        $record->version = $settings->version() - 1;
        $seller = $settings->seller();
        $record->sellerName = $seller->name();
        $record->sellerNip = $seller->nip();
        $record->sellerStreet = $seller->street();
        $record->sellerPostalCode = $seller->postalCode();
        $record->sellerCity = $seller->city();
        $record->ksefEnabled = $settings->ksef()->enabled;
        $record->ksefSimulateRejections = $settings->ksef()->simulateRejections;
        try {
            $this->entityManager->flush();
        } catch (OptimisticLockException) {
            throw new ShopSettingsModifiedConcurrently();
        }
    }

    private function record(): ?ShopSettingsRecord
    {
        $record = $this->entityManager->find(ShopSettingsRecord::class, ShopSettingsRecord::ID);
        if (null !== $record) {
            $this->entityManager->refresh($record);
        }

        return $record;
    }
}
