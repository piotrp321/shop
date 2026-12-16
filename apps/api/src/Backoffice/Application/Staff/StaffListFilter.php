<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Staff;

/**
 * The search, the filters and the order of the list of the staff accounts, validated (docs/features/staff-admin/spec.md,
 * "Lista").
 */
final readonly class StaffListFilter
{
    public const string STATUS_ACTIVE = 'active';
    public const string STATUS_INACTIVE = 'inactive';
    public const array STATUSES = [self::STATUS_ACTIVE, self::STATUS_INACTIVE];

    public const string TOTP_CONFIGURED = 'configured';
    public const string TOTP_MISSING = 'missing';
    public const string TOTP_EXEMPT = 'exempt';
    public const array TOTP_STATES = [self::TOTP_CONFIGURED, self::TOTP_MISSING, self::TOTP_EXEMPT];

    public const string SORT_LAST_NAME = 'lastName';
    public const string SORT_USERNAME = 'username';
    /** The sort keys; a leading minus reverses the order. */
    public const array SORTS = [self::SORT_LAST_NAME, '-'.self::SORT_LAST_NAME, self::SORT_USERNAME, '-'.self::SORT_USERNAME];

    public function __construct(
        public ?string $search = null,
        public ?string $roleId = null,
        public ?string $status = null,
        public ?string $totp = null,
        public string $sort = self::SORT_LAST_NAME,
    ) {
    }

    /**
     * The state of TOTP of the account for the filter: an exemption wins over a credential.
     */
    public static function totpOf(StaffAccount $account): string
    {
        return match (true) {
            $account->totpExempt => self::TOTP_EXEMPT,
            $account->totpConfigured => self::TOTP_CONFIGURED,
            default => self::TOTP_MISSING,
        };
    }
}
