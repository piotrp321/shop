<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The review of a product by a customer (docs/features/reviews/spec.md), written by DoctrineReviewRepository with
 * optimistic locking. The product and the customer are ids of other modules without foreign keys. The migration adds
 * the CHECK constraints: the rating 1–5, the status of its list, the moderation (moment and staff member together,
 * only for an approved or rejected review).
 */
#[ORM\Entity]
#[ORM\Table(name: 'review_product_review')]
#[ORM\UniqueConstraint(name: self::PRODUCT_CUSTOMER_KEY, columns: ['product_id', 'customer_id'])]
// The published reviews of a product, the latest published first (a backward scan).
#[ORM\Index(name: 'review_product_review_published_idx', columns: ['product_id', 'moderated_at', 'id'], options: ['where' => "((status)::text = 'approved'::text)"])]
// The list of the panel: of one status and of all, the latest written first, keyset on (submitted_at, id).
#[ORM\Index(name: 'review_product_review_status_submitted_idx', columns: ['status', 'submitted_at', 'id'])]
#[ORM\Index(name: 'review_product_review_submitted_idx', columns: ['submitted_at', 'id'])]
#[ORM\Index(name: 'review_product_review_product_submitted_idx', columns: ['product_id', 'submitted_at', 'id'])]
class ProductReviewRecord
{
    public const string PRODUCT_CUSTOMER_KEY = 'review_product_review_product_customer_key';

    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 1])]
    public int $version = 1;

    /**
     * Only the id is readonly: a refresh under the lock writes every other field again.
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public readonly string $id,
        #[ORM\Column(type: 'guid')]
        public string $productId,
        #[ORM\Column(length: 255)]
        public string $customerId,
        #[ORM\Column(length: 60)]
        public string $authorName,
        #[ORM\Column(type: Types::SMALLINT)]
        public int $rating,
        #[ORM\Column(type: Types::TEXT, nullable: true)]
        public ?string $body,
        #[ORM\Column(length: 20)]
        public string $status,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        public \DateTimeImmutable $submittedAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
        public ?\DateTimeImmutable $moderatedAt = null,
        #[ORM\Column(length: 255, nullable: true)]
        public ?string $moderatedBy = null,
    ) {
    }
}
