<?php

declare(strict_types=1);

namespace App\Tests\Functional\Backoffice;

use App\Backoffice\Application\Security\PermissionCatalog as P;
use App\Backoffice\Infrastructure\Audit\AuditRequestSubscriber;
use App\Shared\Infrastructure\Observability\CorrelationIdSubscriber;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * The context of the audit trail taken from a panel request and the list of the writes without an entry
 * (docs/features/audit-log/spec.md, A2, A3). That every other write records an entry is checked by the functional test
 * of each route: AuditRequestSubscriber fails a successful write without one in `test`.
 */
final class AuditTrailEndpointTest extends WebTestCase
{
    public function testEveryWriteWithoutAnEntryIsAWriteRouteOfThePanel(): void
    {
        static::createClient();
        $router = static::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);

        $writes = [];
        foreach ($router->getRouteCollection()->all() as $name => $route) {
            if (str_starts_with($route->getPath(), '/api/v1/admin/') && [] !== array_diff($route->getMethods(), ['GET', 'HEAD'])) {
                $writes[] = $name;
            }
        }

        self::assertSame([], array_diff(array_keys(AuditRequestSubscriber::UNAUDITED), $writes));
    }

    public function testAnEntryCarriesTheStaffMemberThePermissionTheRouteTheAddressAndTheCorrelation(): void
    {
        $client = static::createClient();
        $client->request('POST', '/api/v1/admin/roles', server: [
            'HTTP_AUTHORIZATION' => 'Bearer '.TestTokenFactory::staff(['admin']),
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => '203.0.113.7',
        ], content: json_encode(['name' => 'Audyt', 'description' => '', 'permissions' => [P::ORDERS_VIEW]], \JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(201);
        $created = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($created);
        $id = $created['id'];
        self::assertIsString($id);
        $correlation = $client->getResponse()->headers->get(CorrelationIdSubscriber::HEADER);

        $client->request('GET', '/api/v1/admin/audit-entries?resourceType=role&resourceId='.$id, server: ['HTTP_AUTHORIZATION' => 'Bearer '.TestTokenFactory::staff(['admin'])]);
        self::assertResponseStatusCodeSame(200);
        $list = self::json($client);
        self::assertSame(['value' => 1, 'capped' => false], $list['total']);
        self::assertIsArray($list['items']);
        self::assertIsArray($list['items'][0]);
        $entryId = $list['items'][0]['id'];
        self::assertIsString($entryId);
        $client->request('GET', '/api/v1/admin/audit-entries/'.strtoupper($entryId), server: ['HTTP_AUTHORIZATION' => 'Bearer '.TestTokenFactory::staff(['admin'])]);
        self::assertResponseStatusCodeSame(200);
        $entry = self::json($client);
        unset($entry['id'], $entry['occurredAt']);

        self::assertSame([
            'actorType' => 'staff',
            'actorId' => TestTokenFactory::STAFF_ID,
            'actorName' => $entry['actorName'],
            'actorSuperAdmin' => true,
            'permission' => P::STAFF_ROLES_MANAGE,
            'route' => 'backoffice_create_role',
            'clientIp' => '203.0.113.7',
            'correlationId' => $correlation,
            'resourceType' => 'role',
            'resourceId' => $id,
            'resourceLabel' => 'Audyt',
            'action' => 'role_created',
            'before' => null,
            'after' => ['name' => 'Audyt', 'description' => '', 'permissions' => [P::ORDERS_VIEW]],
            'summary' => null,
        ], $entry);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badFilters(): iterable
    {
        yield 'an actor with a control character' => ['actorId=a%00b', 'actorId'];
        yield 'a type of resource of capitals' => ['resourceType=Role', 'resourceType'];
        yield 'a resource without its type' => ['resourceId=x', 'resourceId'];
        yield 'an action as a list' => ['action[]=deleted', 'action'];
        yield 'a day that does not exist' => ['from=2026-02-30', 'from'];
        yield 'the last day before the first' => ['from=2026-12-02&to=2026-12-01', 'to'];
        yield 'a cursor nobody issued' => ['after=eyJ0IjoxfQ', 'after'];
    }

    #[DataProvider('badFilters')]
    public function testABadFilterIsA400AtItsField(string $query, string $field): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/v1/admin/audit-entries?'.$query, server: ['HTTP_AUTHORIZATION' => 'Bearer '.TestTokenFactory::staff(['admin'])]);

        self::assertResponseStatusCodeSame(400);
        $violations = self::json($client)['violations'];
        self::assertIsArray($violations);
        self::assertContains($field, array_column($violations, 'propertyPath'));
    }

    public function testAnUnknownEntryIsA404(): void
    {
        $client = static::createClient();
        $client->request('GET', '/api/v1/admin/audit-entries/0193b5a0-0000-7000-8000-00000000ffff', server: ['HTTP_AUTHORIZATION' => 'Bearer '.TestTokenFactory::staff(['admin'])]);

        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(KernelBrowser $client): array
    {
        $data = json_decode((string) $client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }
}
