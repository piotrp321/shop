<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Persistence\Doctrine;

use App\Content\Domain\ContentModifiedConcurrently;
use App\Content\Domain\HomeSection;
use App\Content\Domain\HomeSectionContent;
use App\Content\Domain\HomeSectionKind;
use App\Content\Domain\HomeSectionRepository;
use App\Content\Infrastructure\Persistence\Doctrine\Record\HomeSectionRecord;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\Query;
use Symfony\Component\Uid\Uuid;

/**
 * Sections of the home page through their records, without locks (see DoctrineBannerRepository).
 */
final readonly class DoctrineHomeSectionRepository implements HomeSectionRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function find(string $id): ?HomeSection
    {
        if (!Uuid::isValid($id)) {
            return null;
        }
        $records = $this->records('s.id = :id', ['id' => $id]);

        return [] === $records ? null : self::toDomain($records[0]);
    }

    public function all(): array
    {
        return array_map(self::toDomain(...), $this->records(null, []));
    }

    /** Serializes the creations (a transaction advisory lock, bigint key above 2^32), so the limit holds. */
    private const int LOCK_KEY = 0x434F4E5345; // "CONSE"

    public function count(): int
    {
        $connection = $this->entityManager->getConnection();
        if (!$connection->isTransactionActive()) {
            throw new \LogicException('The count under the lock needs the transaction of the command.');
        }
        $connection->executeStatement('SELECT pg_advisory_xact_lock(CAST(? AS bigint))', [self::LOCK_KEY]);

        return (int) $this->entityManager->createQueryBuilder()
            ->select('COUNT(s.id)')
            ->from(HomeSectionRecord::class, 's')
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function save(HomeSection $section): void
    {
        $content = $section->content();
        if (1 === $section->version()) {
            $record = new HomeSectionRecord($section->id());
            $record->createdAt = $section->createdAt();
            $this->entityManager->persist($record);
        } else {
            $record = $this->entityManager->find(HomeSectionRecord::class, $section->id()) ?? throw new ContentModifiedConcurrently();
            $record->version = $section->version() - 1;
        }

        $record->kind = $content->kind->value;
        $record->title = $content->title;
        $record->categoryId = $content->categoryId;
        $record->position = $content->position;
        $record->active = $content->active;
        $record->updatedAt = $section->updatedAt();

        try {
            $this->entityManager->flush();
        } catch (OptimisticLockException) {
            throw new ContentModifiedConcurrently();
        }
    }

    public function delete(HomeSection $section): void
    {
        // A DELETE by id and version (the ORM does not check the version of a removed record); the identity map forgets the record.
        $deleted = $this->entityManager->getConnection()->executeStatement('DELETE FROM content_home_section WHERE id = ? AND version = ?', [$section->id(), $section->version()]);
        $record = $this->entityManager->getUnitOfWork()->tryGetById($section->id(), HomeSectionRecord::class);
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
     * @return list<HomeSectionRecord>
     */
    private function records(?string $condition, array $parameters): array
    {
        $builder = $this->entityManager->createQueryBuilder()
            ->select('s')
            ->from(HomeSectionRecord::class, 's')
            ->orderBy('s.position')
            ->addOrderBy('s.id');
        if (null !== $condition) {
            $builder->where($condition);
        }
        foreach ($parameters as $name => $value) {
            $builder->setParameter($name, $value);
        }

        /** @var list<HomeSectionRecord> */
        return $builder->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
    }

    private static function toDomain(HomeSectionRecord $record): HomeSection
    {
        return HomeSection::reconstitute(
            $record->id,
            HomeSectionContent::stored(HomeSectionKind::from($record->kind), $record->title, $record->categoryId, $record->position, $record->active),
            $record->createdAt,
            $record->updatedAt,
            $record->version,
        );
    }
}
