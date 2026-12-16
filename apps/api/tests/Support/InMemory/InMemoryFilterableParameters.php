<?php

declare(strict_types=1);

namespace App\Tests\Support\InMemory;

use App\Catalog\Application\Port\FilterableParameters;
use App\Catalog\Domain\Product\ProductParameter;

final class InMemoryFilterableParameters implements FilterableParameters
{
    /** @var list<string> the names in the order of the calls, as given */
    public array $added = [];

    public function add(array $names): void
    {
        array_push($this->added, ...$names);
    }

    public function all(): array
    {
        $names = [];
        foreach ($this->added as $name) {
            $names[ProductParameter::keyOfName($name)] ??= $name;
        }
        ksort($names, \SORT_STRING);

        return array_values($names);
    }

    public function lock(): void
    {
    }

    public function insert(string $name): bool
    {
        if (\in_array(ProductParameter::keyOfName($name), array_map(ProductParameter::keyOfName(...), $this->added), true)) {
            return false;
        }
        $this->added[] = $name;

        return true;
    }

    public function remove(string $name): bool
    {
        $key = ProductParameter::keyOfName($name);
        $before = \count($this->added);
        $this->added = array_values(array_filter($this->added, static fn (string $added): bool => ProductParameter::keyOfName($added) !== $key));

        return \count($this->added) < $before;
    }
}
