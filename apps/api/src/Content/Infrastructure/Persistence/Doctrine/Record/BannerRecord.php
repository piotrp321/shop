<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Persistence model of the Banner aggregate; only DoctrineBannerRepository maps it to and from the domain. The migration
 * adds the CHECK constraint of the range of the position.
 */
#[ORM\Entity]
#[ORM\Table(name: 'content_banner')]
#[ORM\Index(name: 'content_banner_position_idx', columns: ['position', 'id'])]
class BannerRecord
{
    #[ORM\Column(type: Types::SMALLINT)]
    public int $position;

    #[ORM\Column(length: 100)]
    public string $imageKey;

    #[ORM\Column(length: 200)]
    public string $imageAlt;

    #[ORM\Column(length: 60, nullable: true)]
    public ?string $eyebrow = null;

    #[ORM\Column(length: 80)]
    public string $title;

    #[ORM\Column(length: 200, nullable: true)]
    public ?string $text = null;

    #[ORM\Column(length: 200, nullable: true)]
    public ?string $linkPath = null;

    #[ORM\Column(length: 40, nullable: true)]
    public ?string $linkLabel = null;

    #[ORM\Column]
    public bool $active;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $visibleFrom = null;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    public ?\DateTimeImmutable $visibleUntil = null;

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
