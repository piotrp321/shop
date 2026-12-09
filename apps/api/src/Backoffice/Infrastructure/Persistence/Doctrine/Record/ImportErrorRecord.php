<?php

declare(strict_types=1);

namespace App\Backoffice\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An error of a row of an import file (I13), kept only until the report of the phase is written. Only defines the
 * schema: DbalImportJobs writes the rows by DBAL. The column is empty for an error of the whole row.
 */
#[ORM\Entity]
#[ORM\Table(name: 'backoffice_import_error')]
class ImportErrorRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::GUID)]
        public readonly string $importId,
        #[ORM\Id]
        #[ORM\Column(type: Types::BIGINT)]
        public readonly string $row,
        #[ORM\Id]
        #[ORM\Column(type: Types::STRING, length: 60)]
        public readonly string $columnName,
        #[ORM\Column(type: Types::TEXT)]
        public readonly string $reason,
    ) {
    }
}
