<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Profile\AvatarView;
use App\Backoffice\Application\Security\AuthenticatedStaffMember;

final readonly class StaffMeResponse
{
    /**
     * @param list<StaffRoleRefResponse> $roles
     * @param list<string>               $permissions
     */
    public function __construct(
        public string $id,
        public string $username,
        public ?string $name,
        public ?string $email,
        public ?AvatarResponse $avatar,
        public bool $superAdmin,
        public array $roles,
        public array $permissions,
    ) {
    }

    public static function of(AuthenticatedStaffMember $staffMember, ?AvatarView $avatar): self
    {
        return new self(
            $staffMember->id(),
            $staffMember->username(),
            $staffMember->name(),
            $staffMember->email(),
            null === $avatar ? null : AvatarResponse::of($avatar),
            $staffMember->isSuperAdmin(),
            StaffRoleRefResponse::list($staffMember->roles()),
            $staffMember->permissions(),
        );
    }
}
