<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Staff\StaffAccountView;
use App\Backoffice\UI\Http\AvatarResponse;
use App\Backoffice\UI\Http\StaffRoleRefResponse;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A staff account of the panel with the state of its two-step login (TOTP).')]
final readonly class StaffAccountResponse
{
    /**
     * @param list<StaffRoleRefResponse> $roles
     */
    public function __construct(
        #[OA\Property(description: 'Account id (the `sub` of its tokens).', format: 'uuid', example: 'f05dcc92-3f9f-41ba-a905-5325ece4a239')]
        public string $id,
        #[OA\Property(example: 'jan.nowak')]
        public string $username,
        #[OA\Property(nullable: true, example: 'Jan')]
        public ?string $firstName,
        #[OA\Property(nullable: true, example: 'Nowak')]
        public ?string $lastName,
        #[OA\Property(nullable: true, example: 'jan.nowak@example.com')]
        public ?string $email,
        #[OA\Property(description: 'The account may log in.')]
        public bool $enabled,
        #[OA\Property(description: 'A superadministrator: every permission, managed outside the panel (docs/features/staff-rbac/spec.md, D4).')]
        public bool $superAdmin,
        #[OA\Property(description: 'The avatar of the account, or null for the default one.', nullable: true, oneOf: [new OA\Schema(ref: new Model(type: AvatarResponse::class))])]
        public ?AvatarResponse $avatar,
        #[OA\Property(description: 'The roles of the account, by name; empty for a superadministrator.', type: 'array', items: new OA\Items(ref: new Model(type: StaffRoleRefResponse::class)))]
        public array $roles,
        #[OA\Property(description: 'The account has a TOTP credential (an authenticator application).')]
        public bool $totpConfigured,
        #[OA\Property(description: 'The account is exempt from TOTP: it logs in with its password only, also when TOTP is required.')]
        public bool $totpExempt,
        #[OA\Property(description: 'A test account of the panel (the tests, the load tests and the measurements log in with it).')]
        public bool $testAccount,
        #[OA\Property(description: 'The staff member of the request may reset the TOTP of the account and change its exemption.')]
        public bool $canManageSecurity,
        #[OA\Property(description: 'The staff member of the request may change the roles and the direct permissions of the account.')]
        public bool $canManageAccess,
        #[OA\Property(description: 'The staff member of the request may change the names and the e-mail address of the account, (de)activate it and send its invitation again.')]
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
