<?php

declare(strict_types=1);

namespace App\Content\Application\Demo;

/**
 * The ids of the categories a demo content names, by slug path.
 */
final readonly class DemoCategoryIds
{
    /**
     * @param array<string, string> $ids
     */
    public function __construct(private array $ids)
    {
    }

    public function of(string $slugPath): string
    {
        return $this->ids[$slugPath] ?? throw new \LogicException(\sprintf('No id of the category "%s".', $slugPath));
    }
}
