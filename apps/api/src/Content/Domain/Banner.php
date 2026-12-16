<?php

declare(strict_types=1);

namespace App\Content\Domain;

/**
 * A banner of the hero of the home page (docs/features/content/spec.md): a photo, a label, a title, a text and a link
 * of the store with a button, shown when it is active and its window of display covers the moment. There are at
 * most MAX of them, counted under a lock, so a concurrent creation cannot
 * exceed the limit. The version is the one the state will have once saved: 1 for a new banner,
 * one more after a revise.
 */
final class Banner
{
    public const int MAX = 10;

    private function __construct(
        private readonly string $id,
        private BannerContent $content,
        private readonly \DateTimeImmutable $createdAt,
        private \DateTimeImmutable $updatedAt,
        private int $version,
    ) {
    }

    /**
     * @param int $banners the banners stored now
     *
     * @throws ContentLimitReached
     */
    public static function create(string $id, BannerContent $content, int $banners, \DateTimeImmutable $now): self
    {
        if ($banners >= self::MAX) {
            throw ContentLimitReached::banners();
        }

        return new self($id, $content, $now, $now, 1);
    }

    public static function reconstitute(string $id, BannerContent $content, \DateTimeImmutable $createdAt, \DateTimeImmutable $updatedAt, int $version): self
    {
        return new self($id, $content, $createdAt, $updatedAt, $version);
    }

    /**
     * The whole banner as it should be; every revise raises the version.
     */
    public function revise(BannerContent $content, \DateTimeImmutable $now): void
    {
        $this->content = $content;
        $this->updatedAt = $now;
        ++$this->version;
    }

    public function isVisibleAt(\DateTimeImmutable $moment): bool
    {
        return BannerDisplay::Visible === $this->displayAt($moment);
    }

    public function displayAt(\DateTimeImmutable $moment): BannerDisplay
    {
        $content = $this->content;

        return match (true) {
            !$content->active => BannerDisplay::Inactive,
            null !== $content->visibleFrom && $moment < $content->visibleFrom => BannerDisplay::Scheduled,
            null !== $content->visibleUntil && $moment >= $content->visibleUntil => BannerDisplay::Ended,
            default => BannerDisplay::Visible,
        };
    }

    public function id(): string
    {
        return $this->id;
    }

    public function content(): BannerContent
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
