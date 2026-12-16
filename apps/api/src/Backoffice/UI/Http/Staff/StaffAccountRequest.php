<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\MailerAcceptsEmail;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(description: 'A new staff account: it gets an invitation e-mail to set its password, and the roles and the direct permissions given.', required: ['username', 'firstName', 'lastName', 'email', 'roleIds', 'permissions'])]
final readonly class StaffAccountRequest
{
    public function __construct(
        #[OA\Property(type: 'string', description: 'Unique without regard to case, never changed: 3 to 50 characters `A-Za-z0-9._-`, beginning with a letter or a digit, not `service-account-…`; stored in lower case.', minLength: StaffAccountBodyRules::USERNAME_MIN, maxLength: StaffAccountBodyRules::USERNAME_MAX, pattern: StaffAccountBodyRules::USERNAME_PATTERN, example: 'jan.nowak')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: StaffAccountBodyRules::USERNAME_REQUIRED),
            new Assert\Callback(StaffAccountBodyRules::USERNAME),
        ])]
        public mixed $username,
        #[OA\Property(type: 'string', description: StaffAccountUpdateRequest::NAME, maxLength: StaffAccountBodyRules::NAME_MAX, minLength: 1, example: 'Jan')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: StaffAccountBodyRules::FIRST_NAME_REQUIRED),
            new Assert\Type('string', message: StaffAccountBodyRules::FIRST_NAME_REQUIRED),
            new TextCharacters(message: StaffAccountBodyRules::FIRST_NAME_INVALID),
            new Assert\NotBlank(message: StaffAccountBodyRules::FIRST_NAME_REQUIRED, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: StaffAccountBodyRules::NAME_MAX, maxMessage: StaffAccountBodyRules::FIRST_NAME_LENGTH, charsetMessage: StaffAccountBodyRules::FIRST_NAME_INVALID, normalizer: [Text::class, 'normalize']),
            new Assert\Callback(StaffAccountBodyRules::PERSON_NAME),
        ])]
        public mixed $firstName,
        #[OA\Property(type: 'string', description: StaffAccountUpdateRequest::NAME, maxLength: StaffAccountBodyRules::NAME_MAX, minLength: 1, example: 'Nowak')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: StaffAccountBodyRules::LAST_NAME_REQUIRED),
            new Assert\Type('string', message: StaffAccountBodyRules::LAST_NAME_REQUIRED),
            new TextCharacters(message: StaffAccountBodyRules::LAST_NAME_INVALID),
            new Assert\NotBlank(message: StaffAccountBodyRules::LAST_NAME_REQUIRED, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: StaffAccountBodyRules::NAME_MAX, maxMessage: StaffAccountBodyRules::LAST_NAME_LENGTH, charsetMessage: StaffAccountBodyRules::LAST_NAME_INVALID, normalizer: [Text::class, 'normalize']),
            new Assert\Callback(StaffAccountBodyRules::PERSON_NAME),
        ])]
        public mixed $lastName,
        #[OA\Property(type: 'string', format: 'email', description: StaffAccountUpdateRequest::EMAIL.' The invitation goes to it.', maxLength: StaffAccountBodyRules::EMAIL_MAX, example: 'jan.nowak@example.com')]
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
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string', format: 'uuid'), maxItems: 100, description: 'Ids of roles (`GET /roles`); one that does not exist is a 422. Not empty only with `staff.roles.manage`.')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: AccessBodyRules::ROLE_IDS),
            new Assert\Callback(AccessBodyRules::UUID_LIST),
        ])]
        public mixed $roleIds,
        #[OA\Property(type: 'array', items: new OA\Items(type: 'string'), description: 'Direct permissions, keys of `GET /permissions`, closed like the permissions of a role (422 otherwise). Not empty only with `staff.roles.manage`.', example: [])]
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
