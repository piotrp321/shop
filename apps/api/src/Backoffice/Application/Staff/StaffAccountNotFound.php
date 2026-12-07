<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Shared\Domain\Exception\NotFound;

final class StaffAccountNotFound extends \DomainException implements NotFound
{
    public function __construct()
    {
        parent::__construct('Nie ma takiego pracownika.');
    }
}
