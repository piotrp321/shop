<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Shared\Domain\Text;
use App\Shared\UI\Http\Validation\MailerAcceptsEmail;
use App\Shared\UI\Http\Validation\TextCharacters;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(description: 'The names and the e-mail address of a staff account as they should be; the username never changes.', required: ['firstName', 'lastName', 'email'])]
final readonly class StaffAccountUpdateRequest
{
    public const string NAME = '1 to 100 characters once trimmed, Polish letters allowed, without control characters and without `<>&"$%!#?§;*~/\|^=[]{}()`.';
    public const string EMAIL = 'Unique without regard to case among the staff accounts, up to 254 characters, stored in lower case.';

    public function __construct(
        #[OA\Property(type: 'string', description: self::NAME, maxLength: StaffAccountBodyRules::NAME_MAX, minLength: 1, example: 'Jan')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: StaffAccountBodyRules::FIRST_NAME_REQUIRED),
            new Assert\Type('string', message: StaffAccountBodyRules::FIRST_NAME_REQUIRED),
            new TextCharacters(message: StaffAccountBodyRules::FIRST_NAME_INVALID),
            new Assert\NotBlank(message: StaffAccountBodyRules::FIRST_NAME_REQUIRED, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: StaffAccountBodyRules::NAME_MAX, maxMessage: StaffAccountBodyRules::FIRST_NAME_LENGTH, charsetMessage: StaffAccountBodyRules::FIRST_NAME_INVALID, normalizer: [Text::class, 'normalize']),
            new Assert\Callback(StaffAccountBodyRules::PERSON_NAME),
        ])]
        public mixed $firstName,
        #[OA\Property(type: 'string', description: self::NAME, maxLength: StaffAccountBodyRules::NAME_MAX, minLength: 1, example: 'Nowak')]
        #[Assert\Sequentially([
            new Assert\NotNull(message: StaffAccountBodyRules::LAST_NAME_REQUIRED),
            new Assert\Type('string', message: StaffAccountBodyRules::LAST_NAME_REQUIRED),
            new TextCharacters(message: StaffAccountBodyRules::LAST_NAME_INVALID),
            new Assert\NotBlank(message: StaffAccountBodyRules::LAST_NAME_REQUIRED, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: StaffAccountBodyRules::NAME_MAX, maxMessage: StaffAccountBodyRules::LAST_NAME_LENGTH, charsetMessage: StaffAccountBodyRules::LAST_NAME_INVALID, normalizer: [Text::class, 'normalize']),
            new Assert\Callback(StaffAccountBodyRules::PERSON_NAME),
        ])]
        public mixed $lastName,
        #[OA\Property(type: 'string', format: 'email', nullable: true, description: self::EMAIL.' `null` removes the address (the account gets no invitation then).', maxLength: StaffAccountBodyRules::EMAIL_MAX, example: 'jan.nowak@example.com')]
        #[Assert\Sequentially([
            new Assert\Type('string', message: StaffAccountBodyRules::EMAIL_INVALID),
            new TextCharacters(message: StaffAccountBodyRules::EMAIL_INVALID),
            new Assert\NotBlank(message: StaffAccountBodyRules::EMAIL_REQUIRED, allowNull: true, normalizer: [Text::class, 'normalize']),
            new Assert\Length(max: StaffAccountBodyRules::EMAIL_MAX, maxMessage: StaffAccountBodyRules::EMAIL_INVALID, charsetMessage: StaffAccountBodyRules::EMAIL_INVALID, normalizer: [Text::class, 'normalize']),
            new Assert\Email(message: StaffAccountBodyRules::EMAIL_INVALID, normalizer: [Text::class, 'normalize']),
            new MailerAcceptsEmail(message: StaffAccountBodyRules::EMAIL_INVALID),
        ])]
        public mixed $email,
    ) {
    }

    public function firstName(): string
    {
        return StaffAccountBodyRules::normalizedName($this->firstName);
    }

    public function lastName(): string
    {
        return StaffAccountBodyRules::normalizedName($this->lastName);
    }

    public function email(): ?string
    {
        return null === $this->email ? null : StaffAccountBodyRules::normalizedEmail($this->email);
    }
}
