<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Persistence model of the HomeSection aggregate; only DoctrineHomeSectionRepository maps it to and from the domain.
 * The category has no foreign key: it belongs to another context, and a section of a vanished category is skipped by
 * the store.
 */
#[ORM\Entity]
#[ORM\Table(name: 'content_home_section')]
#[ORM\Index(name: 'content_home_section_position_idx', columns: ['position', 'id'])]
class HomeSectionRecord
{
    #[ORM\Column(length: 20)]
    public string $kind;

    #[ORM\Column(length: 80)]
    public string $title;

    #[ORM\Column(type: 'guid', nullable: true)]
    public ?string $categoryId = null;

    #[ORM\Column(type: Types::SMALLINT)]
    public int $position;

    #[ORM\Column]
    public bool $active;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public \DateTimeImmutable $updatedAt;

    /** Optimistic locking: the versioned UPDATE compares with the value set here before the flush. */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    public int $version = 1;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: 'guid')]
        public readonly string $id,
    ) {
    }
}
