<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Access\RoleMember;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A member of a role: a staff account of Keycloak.')]
final readonly class RoleMemberResponse
{
    public function __construct(
        #[OA\Property(format: 'uuid')]
        public string $id,
        #[OA\Property(example: 'j.nowak')]
        public string $username,
        #[OA\Property(nullable: true, example: 'Jan')]
        public ?string $firstName,
        #[OA\Property(nullable: true, example: 'Nowak')]
        public ?string $lastName,
        #[OA\Property(nullable: true, example: 'jan.nowak@example.com')]
        public ?string $email,
        #[OA\Property(description: 'The account may log in.')]
        public bool $enabled,
        #[OA\Property(description: 'The staff member of the request may take the role off this member.')]
        public bool $canManage,
    ) {
    }

    public static function of(RoleMember $member): self
    {
        $person = $member->person;

        return new self($person->id, $person->username, $person->firstName, $person->lastName, $person->email, $person->enabled, $member->canManage);
    }
}
