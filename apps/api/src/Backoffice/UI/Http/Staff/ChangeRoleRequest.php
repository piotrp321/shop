<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ChangeRoleRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: RoleRequest::NAME),
            new Assert\Type('string', message: RoleRequest::NAME_TYPE),
            new TextCharacters(message: RoleRequest::NAME_CHARACTERS),
            new Assert\NotBlank(message: RoleRequest::NAME, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: AccessBodyRules::NAME_MAX, maxMessage: RoleRequest::NAME_LENGTH, charsetMessage: RoleRequest::NAME_CHARACTERS, normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $name,
        #[Assert\Sequentially([
            new Assert\NotNull(message: RoleRequest::DESCRIPTION_TYPE),
            new Assert\Type('string', message: RoleRequest::DESCRIPTION_TYPE),
            new TextCharacters(message: RoleRequest::DESCRIPTION_CHARACTERS, allowed: "\n"),
            new Assert\Length(max: AccessBodyRules::DESCRIPTION_MAX, maxMessage: RoleRequest::DESCRIPTION_LENGTH, charsetMessage: RoleRequest::DESCRIPTION_CHARACTERS, normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $description,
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

    public function name(): string
    {
        \assert(\is_string($this->name));

        return Text::normalize($this->name);
    }

    public function description(): string
    {
        \assert(\is_string($this->description));

        return Text::normalize($this->description);
    }

    public function expectedVersion(): int
    {
        \assert(\is_int($this->expectedVersion));

        return $this->expectedVersion;
    }

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        /** @var list<string> */
        return $this->permissions;
    }
}
