<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class StaffAccessRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: AccessBodyRules::ROLE_IDS),
            new Assert\Callback(AccessBodyRules::UUID_LIST),
        ])]
        public mixed $roleIds,
        #[Assert\Sequentially([
            new Assert\NotNull(message: AccessBodyRules::PERMISSIONS),
            new Assert\Callback(AccessBodyRules::PERMISSION_SET),
        ])]
        public mixed $permissions,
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
