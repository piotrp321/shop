<?php

declare(strict_types=1);

namespace App\Content\Infrastructure\Persistence\Doctrine\Record;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Persistence model of the InfoPage aggregate, keyed by the slug of the page; the sections are a JSON list of
 * `{heading, body}`.
 */
#[ORM\Entity]
#[ORM\Table(name: 'content_page')]
class InfoPageRecord
{
    #[ORM\Column(length: 120)]
    public string $title;

    #[ORM\Column(length: 400)]
    public string $lead;

    /** @var list<array{heading: string, body: string}> */
    #[ORM\Column(type: Types::JSONB)]
    public array $sections = [];

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    public \DateTimeImmutable $updatedAt;

    /** Optimistic locking: the versioned UPDATE compares with the value set here before the flush. */
    #[ORM\Version]
    #[ORM\Column(type: Types::INTEGER)]
    public int $version = 1;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 40)]
        public readonly string $slug,
    ) {
    }
}
