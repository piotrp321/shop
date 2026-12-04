<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Sitemap;

use App\Catalog\Application\Port\Clock;
use App\Catalog\Application\Port\SitemapFiles;

final class InMemorySitemapFiles implements SitemapFiles
{
    /** @var array<string, array{xml: string, writtenAt: \DateTimeImmutable}> */
    public array $files = [];
    /** @var list<string> */
    public array $written = [];
    public ?string $failOn = null;

    public function __construct(private readonly Clock $clock)
    {
    }

    public function put(string $path, string $xml, \DateTimeImmutable $writtenAt): void
    {
        $this->files[$path] = ['xml' => $xml, 'writtenAt' => $writtenAt];
    }

    public function xml(string $path): string
    {
        return $this->files[$path]['xml'] ?? throw new \LogicException(\sprintf('No file %s.', $path));
    }

    public function write(string $path, string $xml): void
    {
        if ($path === $this->failOn) {
            throw new \RuntimeException('The storage failed.');
        }
        $this->files[$path] = ['xml' => $xml, 'writtenAt' => $this->clock->now()];
        $this->written[] = $path;
    }

    public function list(string $prefix): iterable
    {
        foreach ($this->files as $path => $file) {
            if (str_starts_with($path, $prefix)) {
                yield $path => $file['writtenAt'];
            }
        }
    }

    public function delete(string $path): void
    {
        unset($this->files[$path]);
    }
}
