<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Port;

use App\Backoffice\Application\Staff\StaffAccount;
use App\Backoffice\Application\Staff\StaffAccountNotFound;
use App\Backoffice\Application\Staff\StaffAccountPage;
use App\Backoffice\Application\Staff\StaffDirectoryUnavailable;

/**
 * The staff accounts of the realm backoffice and their TOTP (docs/features/admin-totp/spec.md, T7, T8). Every change is
 * idempotent, so a retry after a failure is safe. Every method throws StaffDirectoryUnavailable when Keycloak cannot
 * answer, and those with an account StaffAccountNotFound for an unknown one.
 */
interface StaffAccounts
{
    /**
     * A page of the accounts by username, the service accounts of the clients left out.
     *
     * @throws StaffDirectoryUnavailable
     */
    public function page(?string $search, int $first, int $max): StaffAccountPage;

    /**
     * @throws StaffAccountNotFound|StaffDirectoryUnavailable
     */
    public function find(string $id): StaffAccount;

    /**
     * Gives the account the role totp-exempt directly and takes the stored action CONFIGURE_TOTP off it; its
     * credentials stay.
     *
     * @throws StaffAccountNotFound|StaffDirectoryUnavailable
     */
    public function grantTotpExemption(string $id): void;

    /**
     * Takes the role totp-exempt off the account; its credentials stay.
     *
     * @throws StaffAccountNotFound|StaffDirectoryUnavailable
     */
    public function revokeTotpExemption(string $id): void;

    /**
     * Removes every OTP credential of the account; its exemption stays.
     *
     * @throws StaffAccountNotFound|StaffDirectoryUnavailable
     */
    public function removeTotp(string $id): void;

    /**
     * Ends every session of the account: its refresh tokens stop working, an access token lasts until it expires.
     *
     * @throws StaffAccountNotFound|StaffDirectoryUnavailable
     */
    public function endSessionsOf(string $id): void;

    /**
     * Takes the stored action CONFIGURE_TOTP off every account of the realm, so that a switched-off requirement does not
     * still make an account set up TOTP at its login; the credentials stay.
     *
     * @throws StaffDirectoryUnavailable
     */
    public function clearPendingTotpSetup(): void;
}
