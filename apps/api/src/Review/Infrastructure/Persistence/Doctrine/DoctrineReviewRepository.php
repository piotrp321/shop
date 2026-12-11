<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Persistence\Doctrine;

use App\Review\Domain\ProductReview;
use App\Review\Domain\ReviewModifiedConcurrently;
use App\Review\Domain\ReviewNotFound;
use App\Review\Domain\ReviewRepository;
use App\Review\Domain\ReviewStatus;
use App\Review\Domain\ReviewUuid;
use App\Review\Infrastructure\Persistence\Doctrine\Record\ProductReviewRecord;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\Query;

/**
 * The reviews as ProductReviewRecord rows, changed against the version they were read at (#[ORM\Version]).
 */
final readonly class DoctrineReviewRepository implements ReviewRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function add(ProductReview $review): void
    {
        $this->entityManager->persist(new ProductReviewRecord(
            $review->id(),
            $review->productId(),
            $review->customerId(),
            $review->authorName(),
            $review->rating(),
            $review->body(),
            $review->status()->value,
            $review->submittedAt(),
        ));

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException) {
            throw new ReviewModifiedConcurrently();
        }
    }

    public function save(ProductReview $review): void
    {
        $record = $this->entityManager->find(ProductReviewRecord::class, $review->id()) ?? throw new ReviewNotFound();
        if ($record->version !== $review->version()) {
            throw new ReviewModifiedConcurrently();
        }
        $record->authorName = $review->authorName();
        $record->rating = $review->rating();
        $record->body = $review->body();
        $record->status = $review->status()->value;
        $record->submittedAt = $review->submittedAt();
        $record->moderatedAt = $review->moderatedAt();
        $record->moderatedBy = $review->moderatedBy();

        try {
            $this->entityManager->flush();
        } catch (OptimisticLockException) {
            throw new ReviewModifiedConcurrently();
        }
    }

    public function lockOf(string $productId, string $customerId): ?ProductReview
    {
        $record = $this->entityManager->createQueryBuilder()
            ->select('r')->from(ProductReviewRecord::class, 'r')
            ->where('r.productId = :productId AND r.customerId = :customerId')
            ->setParameter('productId', $productId)
            ->setParameter('customerId', $customerId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $record instanceof ProductReviewRecord ? self::toDomain($record) : null;
    }

    public function lock(string $id): ProductReview
    {
        if (!ReviewUuid::isValid($id)) {
            throw new ReviewNotFound();
        }
        $id = strtolower($id);
        $managed = $this->entityManager->getUnitOfWork()->tryGetById($id, ProductReviewRecord::class);
        if (!$managed instanceof ProductReviewRecord) {
            $record = $this->entityManager->find(ProductReviewRecord::class, $id, LockMode::PESSIMISTIC_WRITE);

            return null === $record ? throw new ReviewNotFound() : self::toDomain($record);
        }
        $this->entityManager->refresh($managed, LockMode::PESSIMISTIC_WRITE);

        return self::toDomain($managed);
    }

    private static function toDomain(ProductReviewRecord $record): ProductReview
    {
        return ProductReview::reconstitute(
            $record->id,
            $record->productId,
            $record->customerId,
            $record->authorName,
            $record->rating,
            $record->body,
            ReviewStatus::from($record->status),
            $record->submittedAt,
            $record->moderatedAt,
            $record->moderatedBy,
            $record->version,
        );
    }
}
