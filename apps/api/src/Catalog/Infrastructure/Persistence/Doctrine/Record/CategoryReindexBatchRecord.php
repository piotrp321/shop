<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A batch of a reindexing run that the workers of the index wrote and the run counted, once: the key makes a repeated
 * delivery count nothing. Only defines the schema (DbalCategoryReindexRuns writes it with INSERT … ON CONFLICT DO
 * NOTHING).
 */
#[ORM\Entity]
#[ORM\Table(name: 'catalog_category_reindex_batch')]
class CategoryReindexBatchRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\ManyToOne(targetEntity: CategoryReindexRunRecord::class)]
        #[ORM\JoinColumn(name: 'run_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
        public readonly CategoryReindexRunRecord $run,
        #[ORM\Id]
        #[ORM\Column(type: Types::INTEGER)]
        public readonly int $batch,
    ) {
    }
}
