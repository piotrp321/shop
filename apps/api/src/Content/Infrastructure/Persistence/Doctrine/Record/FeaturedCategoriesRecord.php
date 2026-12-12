<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Persistence model of FeaturedCategories: the one list of the store, a single row (its id is always 1, the migration
 * checks it), the category ids as a JSON list in their order. The categories have no foreign key (another context).
 */
#[ORM\Entity]
#[ORM\Table(name: 'content_featured_category')]
class FeaturedCategoriesRecord
{
    public const int ID = 1;

    /** @var list<string> */
    #[ORM\Column(type: Types::JSONB)]
    public array $categoryIds = [];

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
