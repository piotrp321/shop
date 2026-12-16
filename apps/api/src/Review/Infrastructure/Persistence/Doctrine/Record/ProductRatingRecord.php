<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The published ratings of a product (D6): the number of approved reviews of each rating. Only the schema: DbalProductRatings
 * changes the counts with one atomic upsert in the transaction of the review (apps/api/CLAUDE.md, the exceptions to
 * the persistence by records). The migration adds the CHECK of non-negative counts.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'review_product_rating')]
class ProductRatingRecord
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public readonly string $productId,
        #[ORM\Column(name: 'stars_1', type: Types::INTEGER, options: ['default' => 0])]
        public readonly int $stars1 = 0,
        #[ORM\Column(name: 'stars_2', type: Types::INTEGER, options: ['default' => 0])]
        public readonly int $stars2 = 0,
        #[ORM\Column(name: 'stars_3', type: Types::INTEGER, options: ['default' => 0])]
        public readonly int $stars3 = 0,
        #[ORM\Column(name: 'stars_4', type: Types::INTEGER, options: ['default' => 0])]
        public readonly int $stars4 = 0,
        #[ORM\Column(name: 'stars_5', type: Types::INTEGER, options: ['default' => 0])]
        public readonly int $stars5 = 0,
    ) {
    }
}
