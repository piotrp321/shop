<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Access\RoleMember;

final readonly class RoleMemberResponse
{
    public function __construct(
        public string $id,
        public string $username,
        public ?string $firstName,
        public ?string $lastName,
        public ?string $email,
        public bool $enabled,
        public bool $canManage,
    ) {
    }

    public static function of(RoleMember $member): self
    {
        $person = $member->person;

        return new self($person->id, $person->username, $person->firstName, $person->lastName, $person->email, $person->enabled, $member->canManage);
    }
}
