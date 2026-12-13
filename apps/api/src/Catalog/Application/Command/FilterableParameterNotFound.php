<?php

declare(strict_types=1);

namespace App\Catalog\Application\Command;

use App\Shared\Domain\Exception\NotFound;

final class FilterableParameterNotFound extends \DomainException implements NotFound
{
    public function __construct()
    {
        parent::__construct('Tego parametru nie ma na liście filtrowalnych.');
    }
}
