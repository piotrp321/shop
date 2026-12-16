<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Shared\Domain\Text;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The fields of a staff account (docs/features/staff-admin/spec.md, "Walidacja"). The account is created through the
 * partial import of Keycloak, which skips its user profile, so these rules are not weaker than the profile's.
 */
final class StaffAccountBodyRules
{
    public const int USERNAME_MIN = 3;
    public const int USERNAME_MAX = 50;
    public const int NAME_MAX = 100;
    public const int EMAIL_MAX = 254;
    public const string USERNAME_PATTERN = '^[A-Za-z0-9][A-Za-z0-9._-]{2,49}$';
    /** The characters the user profile of Keycloak refuses in a name (its person-name-prohibited-characters). */
    public const string NAME_FORBIDDEN = '/[<>&"$%!#?§;*~\/\\\\|^=\[\]{}()]/u';
    public const array USERNAME = [self::class, 'username'];
    public const array FIRST_NAME = [self::class, 'firstName'];
    public const array LAST_NAME = [self::class, 'lastName'];

    public const string USERNAME_REQUIRED = 'Login jest wymagany.';
    public const string USERNAME_FORMAT = 'Login ma od 3 do 50 znaków: litery bez polskich znaków, cyfry, kropka, podkreślnik i myślnik, i zaczyna się literą albo cyfrą.';
    public const string USERNAME_RESERVED = 'Login nie może zaczynać się od „service-account-”.';
    public const string FIRST_NAME_REQUIRED = 'Imię jest wymagane.';
    public const string FIRST_NAME_INVALID = 'Imię zawiera niedozwolone znaki.';
    public const string FIRST_NAME_LENGTH = 'Imię może mieć najwyżej 100 znaków.';
    public const string LAST_NAME_REQUIRED = 'Nazwisko jest wymagane.';
    public const string LAST_NAME_INVALID = 'Nazwisko zawiera niedozwolone znaki.';
    public const string LAST_NAME_LENGTH = 'Nazwisko może mieć najwyżej 100 znaków.';
    public const string EMAIL_REQUIRED = 'Adres e-mail jest wymagany.';
    public const string EMAIL_INVALID = 'Podaj poprawny adres e-mail.';

    private function __construct()
    {
    }

    public static function username(mixed $value, ExecutionContextInterface $context): void
    {
        if (!\is_string($value) || 1 !== preg_match('/'.self::USERNAME_PATTERN.'/D', $value)) {
            $context->buildViolation(self::USERNAME_FORMAT)->addViolation();

            return;
        }
        if (str_starts_with(strtolower($value), 'service-account-')) {
            $context->buildViolation(self::USERNAME_RESERVED)->addViolation();
        }
    }

    public static function firstName(mixed $value, ExecutionContextInterface $context): void
    {
        self::personName($value, $context, self::FIRST_NAME_INVALID);
    }

    public static function lastName(mixed $value, ExecutionContextInterface $context): void
    {
        self::personName($value, $context, self::LAST_NAME_INVALID);
    }

    /**
     * A name without the characters the user profile of Keycloak refuses; the other rules are the constraints of the field.
     */
    private static function personName(mixed $value, ExecutionContextInterface $context, string $message): void
    {
        if (\is_string($value) && 1 === preg_match(self::NAME_FORBIDDEN, $value)) {
            $context->buildViolation($message)->addViolation();
        }
    }

    public static function normalizedName(mixed $value): string
    {
        \assert(\is_string($value));

        return Text::normalize($value);
    }

    public static function normalizedEmail(mixed $value): string
    {
        \assert(\is_string($value));

        return mb_strtolower(Text::normalize($value));
    }
}
