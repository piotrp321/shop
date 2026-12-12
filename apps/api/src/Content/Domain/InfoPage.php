<?php

declare(strict_types=1);

namespace App\Content\Domain;

/**
 * An information page of the store (docs/features/content/spec.md): a title, a lead and headed sections of plain text.
 * The pages are the fixed set of InfoPageSlug; the seed creates them and the staff member only revises them. The
 * version is the one the state will have once saved.
 */
final class InfoPage
{
    private function __construct(
        private readonly InfoPageSlug $slug,
        private InfoPageContent $content,
        private \DateTimeImmutable $updatedAt,
        private int $version,
    ) {
    }

    public static function create(InfoPageSlug $slug, InfoPageContent $content, \DateTimeImmutable $now): self
    {
        return new self($slug, $content, $now, 1);
    }

    public static function reconstitute(InfoPageSlug $slug, InfoPageContent $content, \DateTimeImmutable $updatedAt, int $version): self
    {
        return new self($slug, $content, $updatedAt, $version);
    }

    public function revise(InfoPageContent $content, \DateTimeImmutable $now): void
    {
        $this->content = $content;
        $this->updatedAt = $now;
        ++$this->version;
    }

    public function slug(): InfoPageSlug
    {
        return $this->slug;
    }

    public function content(): InfoPageContent
    {
        return $this->content;
    }

    public function updatedAt(): \DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function version(): int
    {
        return $this->version;
    }
}
