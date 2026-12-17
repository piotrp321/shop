<?php

declare(strict_types=1);

namespace App\Tests\Functional\Backoffice;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Tests\Support\Security\GrantsStaffAccess;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The four default roles that replace the realm roles admin, support, warehouse and marketing keep their access:
 * on every route of the panel that existed with the realm roles, each one is forbidden (403) exactly where its former
 * role was (docs/features/staff-rbac/spec.md, "Role domyślne"). The fixture is the matrix of the former roles, taken
 * with the same requests: no body, every path parameter the same UUID. Two differences are on purpose: the login policy
 * of the panel has a permission no default role holds (LOGIN_POLICY), so Administrator is forbidden there; and a new
 * import needs the permission to import some type before its body is read (docs/features/csv-transfer/spec.md, U2), so
 * Obsługa klienta, which imports nothing, is forbidden there instead of being told the body is wrong (NO_IMPORT).
 */
final class FormerStaffRolesEquivalenceTest extends WebTestCase
{
    use GrantsStaffAccess;

    private const string FIXTURE = __DIR__.'/../../Fixtures/Security/former-staff-roles-forbidden.json';

    private const string UUID = '00000000-0000-4000-8000-000000000000';

    private const array LOGIN_POLICY = ['GET /api/v1/admin/settings/login', 'PUT /api/v1/admin/settings/login'];

    /** The former roles whose default role may import no type, forbidden a new import without a body. */
    private const array NO_IMPORT = ['POST /api/v1/admin/imports' => ['support']];

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function formerRoles(): iterable
    {
        yield 'admin as Administrator' => ['admin', DefaultStaffRoles::ADMINISTRATOR];
        yield 'support as Obsługa klienta' => ['support', DefaultStaffRoles::CUSTOMER_SERVICE];
        yield 'warehouse as Magazyn' => ['warehouse', DefaultStaffRoles::WAREHOUSE];
        yield 'marketing as Marketing' => ['marketing', DefaultStaffRoles::MARKETING];
    }

    #[DataProvider('formerRoles')]
    public function testTheDefaultRoleIsForbiddenExactlyWhereTheFormerRoleWas(string $formerRole, string $roleId): void
    {
        $client = static::createClient();
        $token = self::staffWithRoles([$roleId]);

        $differences = [];
        foreach (self::formerForbidden() as $endpoint => $forbiddenTo) {
            [$method, $path] = explode(' ', $endpoint, 2);
            $client->request($method, (string) preg_replace('/\{[^}]+\}/', self::UUID, $path), server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
            $status = $client->getResponse()->getStatusCode();
            $wasForbidden = \in_array($endpoint, self::LOGIN_POLICY, true) || \in_array($formerRole, $forbiddenTo, true) || \in_array($formerRole, self::NO_IMPORT[$endpoint] ?? [], true);
            if ($wasForbidden !== (403 === $status)) {
                $differences[] = \sprintf('%s: %d, the former role %s', $endpoint, $status, $wasForbidden ? 'is to be forbidden' : 'was not forbidden');
            }
        }

        self::assertSame([], $differences);
    }

    /**
     * @return array<string, list<string>> method and path => the former roles forbidden there
     */
    private static function formerForbidden(): array
    {
        $matrix = json_decode((string) file_get_contents(self::FIXTURE), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($matrix);
        self::assertCount(128, $matrix);

        /** @var array<string, list<string>> $matrix */
        return $matrix;
    }
}
