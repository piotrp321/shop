<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Persistence\Doctrine;

use App\Content\Domain\ContentModifiedConcurrently;
use App\Content\Domain\InfoPage;
use App\Content\Domain\InfoPageContent;
use App\Content\Domain\InfoPageRepository;
use App\Content\Domain\InfoPageSlug;
use App\Content\Domain\PageSection;
use App\Content\Infrastructure\Persistence\Doctrine\Record\InfoPageRecord;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\Query;

/**
 * The information pages through their records, without locks (see DoctrineBannerRepository). The texts are read as
 * stored, without the rules.
 */
final readonly class DoctrineInfoPageRepository implements InfoPageRepository
{
    public function __construct(private EntityManagerInterface $entityManager)
    {
    }

    public function find(InfoPageSlug $slug): ?InfoPage
    {
        $records = $this->records('p.slug = :slug', ['slug' => $slug->value]);

        return [] === $records ? null : self::toDomain($records[0]);
    }

    public function all(): array
    {
        $pages = array_map(self::toDomain(...), $this->records(null, []));
        $order = array_flip(InfoPageSlug::values());
        usort($pages, static fn (InfoPage $a, InfoPage $b): int => $order[$a->slug()->value] <=> $order[$b->slug()->value]);

        return $pages;
    }

    public function save(InfoPage $page): void
    {
        $slug = $page->slug()->value;
        if (1 === $page->version()) {
            $record = new InfoPageRecord($slug);
            $this->entityManager->persist($record);
        } else {
            $record = $this->entityManager->find(InfoPageRecord::class, $slug) ?? throw new ContentModifiedConcurrently();
            $record->version = $page->version() - 1;
        }

        $content = $page->content();
        $record->title = $content->title;
        $record->lead = $content->lead;
        $record->sections = array_map(static fn (PageSection $section): array => ['heading' => $section->heading, 'body' => $section->body], $content->sections);
        $record->updatedAt = $page->updatedAt();

        try {
            $this->entityManager->flush();
        } catch (OptimisticLockException|UniqueConstraintViolationException) {
            throw new ContentModifiedConcurrently();
        }
    }

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<InfoPageRecord>
     */
    private function records(?string $condition, array $parameters): array
    {
        $builder = $this->entityManager->createQueryBuilder()
            ->select('p')
            ->from(InfoPageRecord::class, 'p');
        if (null !== $condition) {
            $builder->where($condition);
        }
        foreach ($parameters as $name => $value) {
            $builder->setParameter($name, $value);
        }

        /** @var list<InfoPageRecord> */
        return $builder->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
    }

    private static function toDomain(InfoPageRecord $record): InfoPage
    {
        return InfoPage::reconstitute(
            InfoPageSlug::from($record->slug),
            InfoPageContent::stored($record->title, $record->lead, array_map(
                static fn (array $section): PageSection => PageSection::stored($section['heading'], $section['body']),
                $record->sections,
            )),
            $record->updatedAt,
            $record->version,
        );
    }
}
