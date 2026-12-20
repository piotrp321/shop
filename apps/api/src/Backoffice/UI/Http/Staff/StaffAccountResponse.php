<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Staff\StaffAccountView;
use App\Backoffice\UI\Http\AvatarResponse;
use App\Backoffice\UI\Http\StaffRoleRefResponse;

final readonly class StaffAccountResponse
{
    /**
     * @param list<StaffRoleRefResponse> $roles
     */
    public function __construct(
        public string $id,
        public string $username,
        public ?string $firstName,
        public ?string $lastName,
        public ?string $email,
        public bool $enabled,
        public bool $superAdmin,
        public ?AvatarResponse $avatar,
        public array $roles,
        public bool $totpConfigured,
        public bool $totpExempt,
        public bool $testAccount,
        public bool $canManageSecurity,
        public bool $canManageAccess,
        public bool $canManageAccount,
    ) {
    }

    public static function of(StaffAccountView $view): self
    {
        $account = $view->account;

        return new self(
            $account->id,
            $account->username,
            $account->firstName,
            $account->lastName,
            $account->email,
            $account->enabled,
            $account->superAdmin,
            null === $view->avatar ? null : AvatarResponse::of($view->avatar),
            StaffRoleRefResponse::list($view->roles),
            $account->totpConfigured,
            $account->totpExempt,
            $account->testAccount,
            $view->canManageSecurity,
            $view->canManageAccess,
            $view->canManageAccount,
        );
    }
}
