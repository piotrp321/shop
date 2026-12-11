<?php

declare(strict_types=1);

namespace App\Content\Domain;

/**
 * A product section of the home page: a title over a grid of products chosen by its kind. A section is never deleted,
 * it is deactivated; there are at most MAX of them. The version is the one the state will have once saved.
 */
final class HomeSection
{
    public const int MAX = 8;

    private function __construct(
        private readonly string $id,
        private HomeSectionContent $content,
        private readonly \DateTimeImmutable $createdAt,
        private \DateTimeImmutable $updatedAt,
        private int $version,
    ) {
    }

    /**
     * @param int $sections the sections stored now
     *
     * @throws ContentLimitReached
     */
    public static function create(string $id, HomeSectionContent $content, int $sections, \DateTimeImmutable $now): self
    {
        if ($sections >= self::MAX) {
            throw ContentLimitReached::sections();
        }

        return new self($id, $content, $now, $now, 1);
    }

    public static function reconstitute(string $id, HomeSectionContent $content, \DateTimeImmutable $createdAt, \DateTimeImmutable $updatedAt, int $version): self
    {
        return new self($id, $content, $createdAt, $updatedAt, $version);
    }

    public function revise(HomeSectionContent $content, \DateTimeImmutable $now): void
    {
        $this->content = $content;
        $this->updatedAt = $now;
        ++$this->version;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function content(): HomeSectionContent
    {
        return $this->content;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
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
