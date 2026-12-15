<?php

declare(strict_types=1);

namespace App\Backoffice\UI\Http\Staff;

use App\Backoffice\Application\Security\PermissionCatalog;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * The checks of the bodies of roles and access that the constraints of one field cannot express
 * (docs/features/staff-rbac/spec.md, "Semantyka").
 */
final class AccessBodyRules
{
    public const int NAME_MAX = 80;
    public const int DESCRIPTION_MAX = 500;
    public const array PERMISSION_SET = [self::class, 'permissions'];
    public const array UUID_LIST = [self::class, 'uuids'];
    public const array VERSION = [self::class, 'version'];

    public const string PERMISSIONS = 'Uprawnienia muszą być listą kluczy.';
    public const string ROLE_IDS = 'Role muszą być listą identyfikatorów.';
    public const string EXPECTED_VERSION = 'Wersja musi być liczbą całkowitą od 0.';

    private function __construct()
    {
    }

    /**
     * A list of known keys, closed: every permission a key requires is in it.
     */
    public static function permissions(mixed $value, ExecutionContextInterface $context): void
    {
        if (!\is_array($value) || !array_is_list($value) || [] !== array_filter($value, static fn (mixed $key): bool => !\is_string($key))) {
            $context->buildViolation(self::PERMISSIONS)->addViolation();

            return;
        }
        /** @var list<string> $value */
        if ([] !== PermissionCatalog::unknown($value)) {
            $context->buildViolation('Lista zawiera nieznane uprawnienie. Odśwież widok i spróbuj ponownie.')->addViolation();

            return;
        }
        $missing = PermissionCatalog::missing($value);
        if ([] !== $missing) {
            $labels = array_map(PermissionCatalog::label(...), $missing);
            $context->buildViolation('Brakuje uprawnień, których wymagają wybrane: '.implode(', ', $labels).'.')->addViolation();
        }
    }

    public static function uuids(mixed $value, ExecutionContextInterface $context): void
    {
        $uuid = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
        if (!\is_array($value) || !array_is_list($value) || \count($value) > 100
            || [] !== array_filter($value, static fn (mixed $id): bool => !\is_string($id) || 1 !== preg_match($uuid, $id))) {
            $context->buildViolation(self::ROLE_IDS)->addViolation();
        }
    }

    public static function version(mixed $value, ExecutionContextInterface $context): void
    {
        if (\is_int($value) && $value < 0) {
            $context->buildViolation(self::EXPECTED_VERSION)->addViolation();
        }
    }
}
