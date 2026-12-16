<?php

declare(strict_types=1);

namespace App\Content\Application\Query;

use App\Content\Domain\InfoPage;
use App\Content\Domain\PageSection;

final readonly class InfoPageView
{
    /**
     * @param list<array{heading: string, body: string}> $sections
     */
    public function __construct(
        public string $slug,
        public string $title,
        public string $lead,
        public array $sections,
        public \DateTimeImmutable $updatedAt,
        public int $version,
    ) {
    }

    public static function of(InfoPage $page): self
    {
        $content = $page->content();

        return new self(
            $page->slug()->value,
            $content->title,
            $content->lead,
            array_map(static fn (PageSection $section): array => ['heading' => $section->heading, 'body' => $section->body], $content->sections),
            $page->updatedAt(),
            $page->version(),
        );
    }
}
