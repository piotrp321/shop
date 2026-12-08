<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

use App\Shared\Domain\Exception\TypedProblem;
use App\Shared\Domain\Exception\Unavailable;

/**
 * The pinned login flow of the realm backoffice is not browser-totp of the shape of the repository (a change in the
 * console, a run of the Job keycloak-config cut short), so the global requirement of TOTP has no known state: a 503 of
 * its own type, so the panel shows an error instead of the switch; the message names the difference for the log.
 */
final class LoginPolicyUnknown extends \RuntimeException implements Unavailable, TypedProblem
{
    public const string TYPE = 'tag:piotrp321.github.io,2026:shop/problems/login-policy-unknown';

    public function problemType(): string
    {
        return self::TYPE;
    }
}
