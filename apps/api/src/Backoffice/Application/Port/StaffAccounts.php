<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Port;

use App\Backoffice\Application\Staff\NewStaffAccount;
use App\Backoffice\Application\Staff\StaffAccount;
use App\Backoffice\Application\Staff\StaffAccountNotFound;
use App\Backoffice\Application\Staff\StaffDirectoryUnavailable;
use App\Backoffice\Application\Staff\StaffEmailTaken;
use App\Backoffice\Application\Staff\StaffPerson;
use App\Backoffice\Application\Staff\StaffUsernameTaken;

/**
 * The staff accounts of the realm backoffice, their TOTP and their life cycle (docs/features/admin-totp/spec.md, T7, T8;
 * docs/features/staff-admin/spec.md). Every change is idempotent, so a retry after a failure is safe. Every method throws StaffDirectoryUnavailable when Keycloak cannot
 * answer, and those with an account StaffAccountNotFound for an unknown one.
 */
interface StaffAccounts
{
    /**
     * Every staff account of the realm, the service accounts of the clients left out, in no order, read in pages with a
     * fixed number of requests per page (never one per account); for the list, filtered and sorted in memory at the
     * scale of the staff (docs/features/staff-admin/spec.md, "Lista pracowników").
     *
     * @return list<StaffAccount>
     *
     * @throws StaffDirectoryUnavailable
     */
    public function all(): array;

    /**
     * The id of the account with the username, compared as Keycloak does (without regard to case).
     *
     * @throws StaffDirectoryUnavailable
     */
    public function idByUsername(string $username): ?string;

    /**
     * The id of the account with the e-mail address, compared as Keycloak does (without regard to case).
     *
     * @throws StaffDirectoryUnavailable
     */
    public function idByEmail(string $email): ?string;

    /**
     * Creates the account with its id, enabled, without credentials and with the stored action UPDATE_PASSWORD. Never
     * changes an existing account: a taken id, username or e-mail address refuses the whole creation.
     *
     * @throws StaffUsernameTaken|StaffEmailTaken|StaffDirectoryUnavailable
     */
    public function create(NewStaffAccount $account): void;

    /**
     * Sets the names and the e-mail address (null: none) of the account; a changed address is no longer verified.
     *
     * @throws StaffAccountNotFound|StaffEmailTaken|StaffDirectoryUnavailable
     */
    public function update(string $id, string $firstName, string $lastName, ?string $email): void;

    /**
     * Enables or disables the account; its sessions are ended by endSessionsOf().
     *
     * @throws StaffAccountNotFound|StaffDirectoryUnavailable
     */
    public function setEnabled(string $id, bool $enabled): void;

    /**
     * Sends the e-mail of Keycloak with the link to set the password (UPDATE_PASSWORD), valid 12 hours; the caller checked
     * that the account is enabled and has an address.
     *
     * @throws StaffAccountNotFound|StaffDirectoryUnavailable
     */
    public function sendInvitation(string $id): void;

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
