<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use App\Shared\Domain\Exception\Conflict;
use App\Shared\Domain\Exception\TypedProblem;

/**
 * Another role has the same name without regard to case.
 */
final class RoleNameTaken extends \RuntimeException implements Conflict, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/role-name-taken';

    public function __construct()
    {
        parent::__construct('Rola o tej nazwie już istnieje.');
    }

    public function problemType(): string
    {
        return self::TYPE;
    }
}
