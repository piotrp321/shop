<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use App\Shared\Domain\Exception\NotFound;

final class RoleNotFound extends \RuntimeException implements NotFound
{
    public function __construct()
    {
        parent::__construct('Rola nie istnieje.');
    }
}
