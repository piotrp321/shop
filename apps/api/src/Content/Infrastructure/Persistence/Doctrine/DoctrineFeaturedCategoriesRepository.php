<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Persistence\Doctrine;

use App\Content\Domain\ContentModifiedConcurrently;
use App\Content\Domain\FeaturedCategories;
use App\Content\Domain\FeaturedCategoriesRepository;
use App\Content\Infrastructure\Persistence\Doctrine\Record\FeaturedCategoriesRecord;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\Query;

/**
 * The one list of featured categories through its record, without locks (see DoctrineBannerRepository). Two first
 * lists written at once end with one of them and ContentModifiedConcurrently, through the primary key of the row.
 */
final readonly class DoctrineFeaturedCategoriesRepository implements FeaturedCategoriesRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function get(): FeaturedCategories
    {
        /** @var list<FeaturedCategoriesRecord> $records */
        $records = $this->entityManager->createQueryBuilder()
            ->select('f')
            ->from(FeaturedCategoriesRecord::class, 'f')
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
        $record = $records[0] ?? null;

        return null === $record ? FeaturedCategories::none() : FeaturedCategories::reconstitute($record->categoryIds, $record->version);
    }

    public function save(FeaturedCategories $categories): void
    {
        if (1 === $categories->version()) {
            $record = new FeaturedCategoriesRecord();
            $this->entityManager->persist($record);
        } else {
            $record = $this->entityManager->find(FeaturedCategoriesRecord::class, FeaturedCategoriesRecord::ID) ?? throw new ContentModifiedConcurrently();
            $record->version = $categories->version() - 1;
        }
        $record->categoryIds = $categories->categoryIds();

        try {
            $this->entityManager->flush();
        } catch (OptimisticLockException|UniqueConstraintViolationException) {
            throw new ContentModifiedConcurrently();
        }
    }
}
