<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http;

use App\Backoffice\Application\Profile\AvatarView;
use App\Backoffice\Application\Security\AuthenticatedStaffMember;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'The staff member identified by the access token.')]
final readonly class StaffMeResponse
{
    /**
     * @param list<StaffRoleRefResponse> $roles
     * @param list<string>               $permissions
     */
    public function __construct(
        #[OA\Property(description: 'Staff member id, the `sub` of the token.', example: 'f05dcc92-3f9f-41ba-a905-5325ece4a239')]
        public string $id,
        #[OA\Property(example: 'admin')]
        public string $username,
        #[OA\Property(description: 'Full name of the account in Keycloak, null when it has none.', example: 'Adam Administrator')]
        public ?string $name,
        #[OA\Property(description: 'E-mail of the account in Keycloak, null when it has none.', example: 'admin@example.com')]
        public ?string $email,
        #[OA\Property(description: 'The own avatar; null: the panel shows the default avatar.', nullable: true, oneOf: [new OA\Schema(ref: new Model(type: AvatarResponse::class))])]
        public ?AvatarResponse $avatar,
        #[OA\Property(description: 'The superadministrator (the realm role `admin`): every permission, managed outside the panel.')]
        public bool $superAdmin,
        #[OA\Property(description: 'The roles of the staff member, by name; empty for the superadministrator.', type: 'array', items: new OA\Items(ref: new Model(type: StaffRoleRefResponse::class)))]
        public array $roles,
        #[OA\Property(
            description: 'The effective permissions (keys of the catalog, GET /admin/permissions), in the order of the catalog. Empty: the staff member may only read who they are.',
            type: 'array',
            items: new OA\Items(type: 'string'),
            example: ['orders.view', 'inventory.stock.view', 'orders.fulfil'],
        )]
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
