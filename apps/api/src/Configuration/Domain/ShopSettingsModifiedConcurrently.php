<?php

declare(strict_types=1);

namespace App\Configuration\Domain;

use App\Shared\Domain\Exception\Conflict;

/**
 * The settings are not at the version the change is based on.
 */
final class ShopSettingsModifiedConcurrently extends \DomainException implements Conflict
{
    public function __construct()
    {
        parent::__construct('Ustawienia sklepu zostały w międzyczasie zmienione. Odśwież je i spróbuj ponownie.');
    }
}
