<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A key of an import file (I12), only while the import runs: the unique index of the keys, not a copy of the data.
 * Only defines the schema: DbalImportJobs inserts the keys by `INSERT … ON CONFLICT` (an exception listed in
 * apps/api/CLAUDE.md). The first unit that holds the key is described (the row of the key, the first row of the
 * unit, its number of rows, what its check found), so the end of the validation reports it too when another unit holds the key again.
 */
#[ORM\Entity]
#[ORM\Table(name: 'backoffice_import_key')]
class ImportKeyRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        public readonly string $importId,
        #[ORM\Id]
        #[ORM\Column(type: Types::TEXT)]
        public readonly string $key,
        #[ORM\Column(type: Types::STRING, length: 60)]
        public readonly string $columnName,
        #[ORM\Column(type: Types::TEXT)]
        public readonly string $value,
        #[ORM\Column(type: Types::BIGINT)]
        public readonly string $row,
        #[ORM\Column(type: Types::BIGINT)]
        public readonly string $firstRow,
        #[ORM\Column(type: Types::INTEGER)]
        public readonly int $rows,
        #[ORM\Column(type: Types::STRING, length: 20, nullable: true)]
        public readonly ?string $outcome,
        #[ORM\Column(type: Types::BIGINT, nullable: true)]
        public ?string $duplicateRow,
    ) {
    }
}
