<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * Another account of the realm has the e-mail address, without regard to case. Nothing is changed and no existing account is taken over.
 */
final class StaffEmailTaken extends \DomainException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/staff-email-taken';

    public function __construct()
    {
        parent::__construct('Pracownik z tym adresem e-mail już istnieje.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
