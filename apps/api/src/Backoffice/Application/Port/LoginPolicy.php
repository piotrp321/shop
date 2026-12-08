<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Port;

use App\Backoffice\Application\Staff\LoginPolicyUnknown;
use App\Backoffice\Application\Staff\StaffDirectoryUnavailable;

/**
 * The global requirement of TOTP of the realm backoffice: the requirement of the TOTP form of the pinned login flow
 * browser-totp, kept by Keycloak only (docs/features/admin-totp/spec.md, T1).
 */
interface LoginPolicy
{
    /**
     * @throws LoginPolicyUnknown        when the pinned flow is not browser-totp of the expected shape
     * @throws StaffDirectoryUnavailable
     */
    public function totpRequired(): bool;

    /**
     * @throws LoginPolicyUnknown|StaffDirectoryUnavailable
     */
    public function requireTotp(bool $required): void;

    /**
     * Ends every session of the realm: refresh tokens stop working, access tokens last until they expire.
     *
     * @throws StaffDirectoryUnavailable
     */
    public function endAllSessions(): void;
}
