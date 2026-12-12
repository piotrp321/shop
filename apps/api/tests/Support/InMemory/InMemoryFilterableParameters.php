<?php

declare(strict_types=1);

namespace App\Tests\Support\InMemory;

use App\Catalog\Application\Port\FilterableParameters;

final class InMemoryFilterableParameters implements FilterableParameters
{
    /** @var list<string> the names in the order of the calls, as given */
    public array $added = [];

    public function add(array $names): void
    {
        array_push($this->added, ...$names);
    }
}
