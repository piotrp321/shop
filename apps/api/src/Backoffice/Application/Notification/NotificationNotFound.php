<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Notification;

use App\Shared\Domain\Exception\NotFound;

/** Unknown, expired, or not one the staff member sees: the same 404. */
final class NotificationNotFound extends \DomainException implements NotFound
{
    public function __construct()
    {
        parent::__construct('Nie ma takiego powiadomienia.');
    }
}
