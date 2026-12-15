<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(description: 'A role: a name, a description and a closed set of permissions.', required: ['name', 'description', 'permissions'])]
final readonly class RoleRequest
{
    public const string NAME = 'Nazwa roli jest wymagana.';
    public const string NAME_TYPE = 'Nazwa roli musi być tekstem.';
    public const string NAME_CHARACTERS = 'Nazwa roli zawiera niedozwolone znaki.';
    public const string NAME_LENGTH = 'Nazwa roli może mieć najwyżej 80 znaków.';
    public const string DESCRIPTION_TYPE = 'Opis roli musi być tekstem.';
    public const string DESCRIPTION_CHARACTERS = 'Opis roli zawiera niedozwolone znaki.';
    public const string DESCRIPTION_LENGTH = 'Opis roli może mieć najwyżej 500 znaków.';

    public function __construct(
        #[OA\Property(type: 'string', description: 'Unique without regard to case: 1 to 80 characters once trimmed, without control characters.', maxLength: AccessBodyRules::NAME_MAX, minLength: 1, example: 'Obsługa klienta')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: self::NAME),
            new Assert\Type('string', message: self::NAME_TYPE),
            new TextCharacters(message: self::NAME_CHARACTERS),
            new Assert\NotBlank(message: self::NAME, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: AccessBodyRules::NAME_MAX, maxMessage: self::NAME_LENGTH, charsetMessage: self::NAME_CHARACTERS, normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $name,
        #[OA\Property(type: 'string', description: 'Up to 500 characters once trimmed, line breaks allowed; empty for none.', maxLength: AccessBodyRules::DESCRIPTION_MAX, example: 'Zamówienia, zwroty i klienci.')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: self::DESCRIPTION_TYPE),
            new Assert\Type('string', message: self::DESCRIPTION_TYPE),
            new TextCharacters(message: self::DESCRIPTION_CHARACTERS, allowed: "\n"),
            new Assert\Length(max: AccessBodyRules::DESCRIPTION_MAX, maxMessage: self::DESCRIPTION_LENGTH, charsetMessage: self::DESCRIPTION_CHARACTERS, normalizer: [Text::class, 'normalize']),
        ])]
        public mixed $description,
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string'), description: 'Keys of `GET /permissions`; every permission a chosen one requires must be in the list (422 otherwise).', example: ['orders.view', 'inventory.stock.view', 'orders.fulfil'])]
        #[Assert\Sequentially([
            new Assert\NotNull(message: AccessBodyRules::PERMISSIONS),
            new Assert\Callback(AccessBodyRules::PERMISSION_SET),
        ])]
        public mixed $permissions,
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

    /**
     * @return list<string>
     */
    public function permissions(): array
    {
        /** @var list<string> */
        return $this->permissions;
    }
}
