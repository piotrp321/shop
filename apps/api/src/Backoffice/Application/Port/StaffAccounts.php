<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Port;

use App\Backoffice\Application\Staff\StaffAccount;
use App\Backoffice\Application\Staff\StaffAccountNotFound;
use App\Backoffice\Application\Staff\StaffAccountPage;
use App\Backoffice\Application\Staff\StaffDirectoryUnavailable;
use App\Backoffice\Application\Staff\StaffPerson;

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
     * Every staff account of the realm, the service accounts of the clients left out, read in pages; for the members of
     * a role (docs/features/staff-rbac/spec.md, "Kontrakt API"), at the scale of the staff (hundreds).
     *
     * @return list<StaffPerson>
     *
     * @throws StaffDirectoryUnavailable
     */
    public function directory(): array;

    /**
     * The ids of the accounts with the realm role of the superadministrator given directly.
     *
     * @return list<string>
     *
     * @throws StaffDirectoryUnavailable
     */
    public function superAdminIds(): array;

    /**
     * Gives the account the role totp-exempt directly; its credentials stay. The stored action CONFIGURE_TOTP is taken
     * off by clearPendingTotpSetup().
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
     * Takes the stored action CONFIGURE_TOTP off one account, or off every account of the realm without `$id`, so that
     * an exemption or a switched-off requirement does not still make an account set up TOTP at its login; the
     * credentials stay.
     *
     * @throws StaffAccountNotFound|StaffDirectoryUnavailable
     */
    public function clearPendingTotpSetup(?string $id): void;
}
