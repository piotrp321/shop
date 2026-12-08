<?php

declare(strict_types=1);

namespace App\Configuration\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Persistence model of the ShopSettings aggregate: one row with typed columns, never a key-value table. Only
 * DoctrineShopSettingsRepository maps it. The migration creates the row (id 1, the only one its CHECK allows); a new
 * business setting is a new column.
 */
#[ORM\Entity]
#[ORM\Table(name: 'configuration_shop_settings')]
class ShopSettingsRecord
{
    public const int ID = 1;

    #[ORM\Column(length: 200)]
    public string $sellerName;

    #[ORM\Column(length: 10)]
    public string $sellerNip;

    #[ORM\Column(length: 100)]
    public string $sellerStreet;

    #[ORM\Column(length: 6)]
    public string $sellerPostalCode;

    #[ORM\Column(length: 60)]
    public string $sellerCity;

    #[ORM\Column]
    public bool $ksefEnabled;

    #[ORM\Column]
    public bool $ksefSimulateRejections;

    /** Optimistic locking: the versioned UPDATE compares with the value set here before the flush. */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    public int $version = 1;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::SMALLINT)]
        public readonly int $id = self::ID,
    ) {
    }
}
