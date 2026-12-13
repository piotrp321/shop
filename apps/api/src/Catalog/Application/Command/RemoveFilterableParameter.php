<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

/**
 * Takes a parameter off the list of filterable parameters and starts the reindexing of the products with it.
 */
final readonly class RemoveFilterableParameter
{
    public function __construct(public string $name)
    {
    }
}
