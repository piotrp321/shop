<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * Keycloak sends no e-mail of actions to an inactive account or to one without an address.
 */
final class StaffInvitationImpossible extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/staff-invitation-impossible';

    public static function inactive(): self
    {
        return new self('Zaproszenia nie można wysłać na nieaktywne konto. Najpierw je aktywuj.');
    }

    public static function withoutEmail(): self
    {
        return new self('Konto nie ma adresu e-mail. Najpierw go dodaj.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
