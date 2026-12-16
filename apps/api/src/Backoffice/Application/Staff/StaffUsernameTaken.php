<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * Another account of the realm has the username, without regard to case. Nothing is changed and no existing account is taken over.
 */
final class StaffUsernameTaken extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/staff-username-taken';

    public function __construct()
    {
        parent::__construct('Pracownik o tym loginie już istnieje.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
