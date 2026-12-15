<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(description: 'A role as it should be, based on the `expectedVersion` seen.', required: ['name', 'description', 'permissions', 'expectedVersion'])]
final readonly class ChangeRoleRequest
{
    public function __construct(
        #[OA\Property(type: 'string', description: 'Unique without regard to case: 1 to 80 characters once trimmed, without control characters.', maxLength: AccessBodyRules::NAME_MAX, minLength: 1, example: 'Obsługa klienta')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: RoleRequest::NAME),
            new Assert\Type('string', message: RoleRequest::NAME_TYPE),
            new TextCharacters(message: RoleRequest::NAME_CHARACTERS),
            new Assert\NotBlank(message: RoleRequest::NAME, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: AccessBodyRules::NAME_MAX, maxMessage: RoleRequest::NAME_LENGTH, charsetMessage: RoleRequest::NAME_CHARACTERS, normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $name,
        #[OA\Property(type: 'string', description: 'Up to 500 characters once trimmed, line breaks allowed; empty for none.', maxLength: AccessBodyRules::DESCRIPTION_MAX, example: 'Zamówienia, zwroty i klienci.')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: RoleRequest::DESCRIPTION_TYPE),
            new Assert\Type('string', message: RoleRequest::DESCRIPTION_TYPE),
            new TextCharacters(message: RoleRequest::DESCRIPTION_CHARACTERS, allowed: "\n"),
            new Assert\Length(max: AccessBodyRules::DESCRIPTION_MAX, maxMessage: RoleRequest::DESCRIPTION_LENGTH, charsetMessage: RoleRequest::DESCRIPTION_CHARACTERS, normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $description,
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string'), description: 'Keys of `GET /permissions`; every permission a chosen one requires must be in the list (422 otherwise).', example: ['orders.view', 'inventory.stock.view', 'orders.fulfil'])]
        #[Assert\Sequentially([
            new Assert\NotNull(message: AccessBodyRules::PERMISSIONS),
            new Assert\Callback(AccessBodyRules::PERMISSION_SET),
        ])]
        public mixed $permissions,
        #[OA\Property(type: 'integer', minimum: 0, description: 'The `version` of the role the change is based on; another one is a 409.', example: 3)]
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
