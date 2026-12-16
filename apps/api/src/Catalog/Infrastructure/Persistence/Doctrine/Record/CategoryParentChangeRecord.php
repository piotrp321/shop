<?php

declare(strict_types=1);

namespace App\Catalog\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A change of the parent of a category (a move in the tree, or the deletion of the category): the parent before the
 * change (null for a root) and its moment. Append-only, written by DoctrineCategoryRepository in the transaction of
 * the change; the parent at a past moment is the parent before the first change after it, or the current one
 * (docs/features/promotions/spec.md, R7). No foreign key: the rows of a deleted category stay.
 */
#[ORM\Entity]
#[ORM\Table(name: 'catalog_category_parent_change')]
#[ORM\Index(name: 'catalog_category_parent_change_changed_at_idx', columns: ['changed_at'])]
class CategoryParentChangeRecord
{
    #[ORM\Id]
    #[ORM\GeneratedValue(strategy: 'IDENTITY')]
    #[ORM\Column(type: Types::BIGINT)]
    public ?string $id = null;

    public function __construct(
        #[ORM\Column(type: Types::GUID)]
        public readonly string $categoryId,
        #[ORM\Column(type: Types::GUID, nullable: true)]
        public readonly ?string $parentBefore,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public readonly \DateTimeImmutable $changedAt,
    ) {
    }
}
