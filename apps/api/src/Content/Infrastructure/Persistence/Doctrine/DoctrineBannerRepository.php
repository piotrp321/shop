<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Persistence\Doctrine;

use App\Content\Domain\Banner;
use App\Content\Domain\BannerContent;
use App\Content\Domain\BannerRepository;
use App\Content\Domain\ContentModifiedConcurrently;
use App\Content\Infrastructure\Persistence\Doctrine\Record\BannerRecord;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\Query;
use Symfony\Component\Uid\Uuid;

/**
 * Banners through their records, without locks: a change is checked by the versioned UPDATE. Every read refreshes a
 * record already in the identity map, so a banner is always read as stored. The texts are read as stored, without the
 * rules, so a banner stored before a stricter rule is still listed and shown.
 */
final readonly class DoctrineBannerRepository implements BannerRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function find(string $id): ?Banner
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $records = $this->records('b.id = :id', ['id' => $id]);

        return [] === $records ? null : self::toDomain($records[0]);
    }

    public function all(): array
    {
        return array_map(self::toDomain(...), $this->records(null, []));
    }

    /** Serializes the creations (a transaction advisory lock, bigint key above 2^32), so the limit holds. */
    private const int LOCK_KEY = 0x434F4E4241; // "CONBA"

    public function count(): int
    {
        $connection = $this->entityManager->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('The count under the lock needs the transaction of the command.');
        }
        $connection->executeStatement('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [self::LOCK_KEY]);

        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(b.id)')
            ->from(BannerRecord::class, 'b')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * A banner at version 1 is new; a revised one was read at its version − 1, which the versioned UPDATE checks.
     */
    public function save(Banner $banner): void
    {
        $content = $banner->content();
        if (1 === $banner->version()) {
            $record = new BannerRecord($banner->id());
            $record->createdAt = $banner->createdAt();
            $this->entityManager->persist($record);
        } else {
            $record = $this->entityManager->find(BannerRecord::class, $banner->id()) ?? throw new ContentModifiedConcurrently();
            // The versioned UPDATE compares with this value, so a record cached with a newer version cannot make a
            // stale write pass.
            $record->version = $banner->version() - 1;
        }

        $record->position = $content->position;
        $record->imageKey = $content->imageKey;
        $record->imageAlt = $content->imageAlt;
        $record->eyebrow = $content->eyebrow;
        $record->title = $content->title;
        $record->text = $content->text;
        $record->linkPath = $content->linkPath;
        $record->linkLabel = $content->linkLabel;
        $record->active = $content->active;
        $record->visibleFrom = $content->visibleFrom;
        $record->visibleUntil = $content->visibleUntil;
        $record->updatedAt = $banner->updatedAt();

        try {
            $this->entityManager->flush();
        } catch (OptimisticLockException) {
            throw new ContentModifiedConcurrently();
        }
    }

    public function delete(Banner $banner): void
    {
        // A DELETE by id and version (the ORM does not check the version of a removed record); the identity map forgets the record.
        $deleted = $this->entityManager->getConnection()->executeStatement('DELETE FROM content_banner WHERE id = ? AND version = ?', [$banner->id(), $banner->version()]);
        $record = $this->entityManager->getUnitOfWork()->tryGetById($banner->id(), BannerRecord::class);
        if (\is_object($record)) {
            $this->entityManager->detach($record);
        }
        if (1 !== $deleted) {
            throw new ContentModifiedConcurrently();
        }
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<BannerRecord>
     */
    private function records(?string $condition, array $parameters): array
    {
        $builder = $this->entityManager->createQueryBuilder()
            ->select('b')
            ->from(BannerRecord::class, 'b')
            ->orderBy('b.position')
            ->addOrderBy('b.id');
        if (null !== $condition) {
            $builder->where($condition);
        }
        foreach ($parameters as $name => $value) {
            $builder->setParameter($name, $value);
        }

        /** @var list<BannerRecord> */
        return $builder->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
    }

    private static function toDomain(BannerRecord $record): Banner
    {
        return Banner::reconstitute(
            $record->id,
            BannerContent::stored(
                $record->position,
                $record->imageKey,
                $record->imageAlt,
                $record->eyebrow,
                $record->title,
                $record->text,
                $record->linkPath,
                $record->linkLabel,
                $record->active,
                $record->visibleFrom,
                $record->visibleUntil,
            ),
            $record->createdAt,
            $record->updatedAt,
            $record->version,
        );
    }
}
