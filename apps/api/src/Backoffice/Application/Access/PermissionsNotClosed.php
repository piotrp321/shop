<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use App\Shared\Domain\Exception\InvalidInput;

/**
 * A set of permissions with an unknown key or without a permission another one requires; the request validation
 * reports it first with a violation, so this is the guard of the command.
 */
final class PermissionsNotClosed extends \RuntimeException implements InvalidInput
{
    public function __construct()
    {
        parent::__construct('Uprawnienia zawierają nieznany klucz albo brakuje uprawnienia, którego wymaga inne.');
    }
}
