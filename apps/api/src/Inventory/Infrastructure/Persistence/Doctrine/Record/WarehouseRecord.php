<?php

declare(strict_types=1);

namespace App\Inventory\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\ORM\Mapping as ORM;

/**
 * Schema definition of the Warehouse aggregate. DbalWarehouseRepository reads and writes the row with plain statements
 * (DBAL), not through this record; it is here for doctrine:schema and the migrations.
 *
 * The migration adds the unique index on upper(code) (`inventory_warehouse_code_key`, an expression the mapping
 * cannot express) and the CHECK of the priority (1 to Warehouse::MAX_PRIORITY). The index by (priority, code) gives
 * the order shipments take units in.
 */
#[ORM\Entity]
#[ORM\Table(name: 'inventory_warehouse')]
#[ORM\Index(name: 'inventory_warehouse_priority_idx', columns: ['priority', 'code'])]
class WarehouseRecord
{
    public const string CODE_KEY = 'inventory_warehouse_code_key';

    #[ORM\Column(length: 20)]
    public string $code;

    #[ORM\Column(length: 100)]
    public string $name;

    #[ORM\Column]
    public int $priority;

    #[ORM\Column(length: 200, nullable: true)]
    public ?string $street = null;

    #[ORM\Column(length: 20, nullable: true)]
    public ?string $postalCode = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $city = null;

    #[ORM\Column(length: 100, nullable: true)]
    public ?string $contactPerson = null;

    #[ORM\Column(length: 254, nullable: true)]
    public ?string $email = null;

    #[ORM\Column(length: 30, nullable: true)]
    public ?string $phone = null;

    #[ORM\Column]
    public int $version;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public readonly string $id,
    ) {
    }
}
