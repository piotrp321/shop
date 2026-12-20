<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\MailerAcceptsEmail;
use App\Shared\UI\Http\Validation\TextCharacters;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class StaffAccountRequest
{
    public function __construct(
        #[Assert\Sequentially([
            new Assert\NotNull(message: StaffAccountBodyRules::USERNAME_REQUIRED),
            new Assert\Callback(StaffAccountBodyRules::USERNAME),
        ])]
        public mixed $username,
        #[Assert\Sequentially([
            new Assert\NotNull(message: StaffAccountBodyRules::FIRST_NAME_REQUIRED),
            new Assert\Type('string', message: StaffAccountBodyRules::FIRST_NAME_REQUIRED),
            new TextCharacters(message: StaffAccountBodyRules::FIRST_NAME_INVALID),
            new Assert\NotBlank(message: StaffAccountBodyRules::FIRST_NAME_REQUIRED, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: StaffAccountBodyRules::NAME_MAX, maxMessage: StaffAccountBodyRules::FIRST_NAME_LENGTH, charsetMessage: StaffAccountBodyRules::FIRST_NAME_INVALID, normalizer: [Text::class, 'normalize']),
            new Assert\Callback(StaffAccountBodyRules::FIRST_NAME),
        ])]
        public mixed $firstName,
        #[Assert\Sequentially([
            new Assert\NotNull(message: StaffAccountBodyRules::LAST_NAME_REQUIRED),
            new Assert\Type('string', message: StaffAccountBodyRules::LAST_NAME_REQUIRED),
            new TextCharacters(message: StaffAccountBodyRules::LAST_NAME_INVALID),
            new Assert\NotBlank(message: StaffAccountBodyRules::LAST_NAME_REQUIRED, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: StaffAccountBodyRules::NAME_MAX, maxMessage: StaffAccountBodyRules::LAST_NAME_LENGTH, charsetMessage: StaffAccountBodyRules::LAST_NAME_INVALID, normalizer: [Text::class, 'normalize']),
            new Assert\Callback(StaffAccountBodyRules::LAST_NAME),
        ])]
        public mixed $lastName,
        #[Assert\Sequentially([
            new Assert\NotNull(message: StaffAccountBodyRules::EMAIL_REQUIRED),
            new Assert\Type('string', message: StaffAccountBodyRules::EMAIL_INVALID),
            new TextCharacters(message: StaffAccountBodyRules::EMAIL_INVALID),
            new Assert\NotBlank(message: StaffAccountBodyRules::EMAIL_REQUIRED, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: StaffAccountBodyRules::EMAIL_MAX, maxMessage: StaffAccountBodyRules::EMAIL_INVALID, charsetMessage: StaffAccountBodyRules::EMAIL_INVALID, normalizer: [Text::class, 'normalize']),
            new Assert\Email(message: StaffAccountBodyRules::EMAIL_INVALID, normalizer: [Text::class, 'normalize']),
            new MailerAcceptsEmail(message: StaffAccountBodyRules::EMAIL_INVALID),
        ])]
        public mixed $email,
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
    ) {
    }

    public function username(): string
    {
        \assert(\is_string($this->username));

        return strtolower($this->username);
    }

    public function firstName(): string
    {
        return StaffAccountBodyRules::normalizedName($this->firstName);
    }

    public function lastName(): string
    {
        return StaffAccountBodyRules::normalizedName($this->lastName);
    }

    public function email(): string
    {
        return StaffAccountBodyRules::normalizedEmail($this->email);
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
}
