<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(description: 'The roles and the direct permissions of a staff member as they should be, based on the `expectedVersion` seen.', required: ['roleIds', 'permissions', 'expectedVersion'])]
final readonly class StaffAccessRequest
{
    public function __construct(
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string', format: 'uuid'), maxItems: 100, description: 'Ids of roles (`GET /roles`); one that does not exist is a 422.')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: AccessBodyRules::ROLE_IDS),
            new Assert\Callback(AccessBodyRules::UUID_LIST),
        ])]
        public mixed $roleIds,
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string'), description: 'Direct permissions, keys of `GET /permissions`; closed like the permissions of a role (422 otherwise).', example: ['customers.export'])]
        #[Assert\Sequentially([
            new Assert\NotNull(message: AccessBodyRules::PERMISSIONS),
            new Assert\Callback(AccessBodyRules::PERMISSION_SET),
        ])]
        public mixed $permissions,
        #[OA\Property(type: 'integer', minimum: 0, description: 'The `version` of `GET /staff/{id}/access` the change is based on; another one is a 409.', example: 0)]
        #[Assert\Sequentially([
            new Assert\NotNull(message: AccessBodyRules::EXPECTED_VERSION),
            new Assert\Type('integer', message: AccessBodyRules::EXPECTED_VERSION),
            new Assert\Callback(AccessBodyRules::VERSION),
        ])]
        public mixed $expectedVersion,
    ) {
    }

    /**
     * @return list<string>
     */
    public function roleIds(): array
    {
        /** @var list<string> */
        return $this->roleIds;
    }

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        /** @var list<string> */
        return $this->permissions;
    }

    public function expectedVersion(): int
    {
        \assert(\is_int($this->expectedVersion));

        return $this->expectedVersion;
    }
}
