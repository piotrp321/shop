<?php

declare(strict_types=1);

namespace App\Catalog\Application\Query;

use App\Catalog\Application\Command\ImportProduct;

/**
 * The validation of the products of a CSV import (I3): each command checked by the rules of its execution, nothing
 * saved. The result is a list in the order of the commands: the outcome, or the failure the execution would throw.
 */
final readonly class CheckProductImports
{
    /**
     * @param list<ImportProduct> $commands
     */
    public function __construct(public array $commands)
    {
    }
}
