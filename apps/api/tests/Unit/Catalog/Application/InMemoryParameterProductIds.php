<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Application;

use App\Catalog\Application\Port\ParameterProductIds;

final class InMemoryParameterProductIds implements ParameterProductIds
{
    /**
     * @param array<string, list<string>> $keysById the parameter keys of every product, by its id
     */
    public function __construct(public array $keysById = [])
    {
    }

    public function after(string $parameterKey, ?string $afterId, int $scan, int $limit): array
    {
        $ids = array_keys($this->keysById);
        sort($ids);
        $page = \array_slice(array_values(array_filter($ids, static fn (string $id): bool => null === $afterId || $id > $afterId)), 0, $scan);
        if ([] === $page) {
            return [[], null];
        }

        $matching = [];
        $last = $afterId;
        foreach ($page as $id) {
            if (\in_array($parameterKey, $this->keysById[$id], true)) {
                if (\count($matching) >= $limit) {
                    break;
                }
                $matching[] = $id;
            }
            $last = $id;
        }

        return [$matching, $last];
    }
}
