<?php

declare(strict_types=1);

namespace App\Configuration\Domain;

/**
 * The business settings of the shop an administrator edits in the panel (docs/features/invoicing/spec.md,
 * "Configuration"): one of them, created by the migration, never deleted. A revision replaces every group at once and
 * raises the version, which a concurrent revision based on the same version fails on. A revision that changes no value
 * stores nothing (the stored version stays), and its answer is the settings as stored.
 */
final class ShopSettings
{
    private function __construct(
        private SellerDetails $seller,
        private KsefSettings $ksef,
        private int $version,
    ) {
    }

    public static function reconstitute(SellerDetails $seller, KsefSettings $ksef, int $version): self
    {
        return new self($seller, $ksef, $version);
    }

    public function revise(SellerDetails $seller, KsefSettings $ksef): void
    {
        $this->seller = $seller;
        $this->ksef = $ksef;
        ++$this->version;
    }

    public function seller(): SellerDetails
    {
        return $this->seller;
    }

    public function ksef(): KsefSettings
    {
        return $this->ksef;
    }

    public function version(): int
    {
        return $this->version;
    }
}
