<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * The actor lacks the dominance the change needs: a denial of access like that of a voter (403).
 */
final class AccessChangeForbidden extends AccessDeniedException
{
    public function __construct()
    {
        parent::__construct('The actor may not make this change of access.');
    }
}
