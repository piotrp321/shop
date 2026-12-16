<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A change of the categories of a product (its main and additional ones): the set before the change and the moment
 * of the change. Append-only, written by DoctrineProductRepository in the transaction of the change. The set at a
 * past moment is the set before the first change after it, or the current set (docs/features/promotions/spec.md,
 * R7): a product without a row has had its categories since it was created. No foreign key: the rows of a deleted
 * product stay harmless.
 */
#[ORM\Entity]
#[ORM\Table(name: 'catalog_product_category_change')]
#[ORM\Index(name: 'catalog_product_category_change_product_idx', columns: ['product_id', 'changed_at'])]
class ProductCategoryChangeRecord
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::BIGINT)]
    public ?string $id = null;

    /**
     * @param list<string> $categoriesBefore
     */
    public function __construct(
        #[ORM\Column(type: Types::GUID)]
        public readonly string $productId,
        #[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
        public readonly array $categoriesBefore,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $changedAt,
    ) {
    }
}
