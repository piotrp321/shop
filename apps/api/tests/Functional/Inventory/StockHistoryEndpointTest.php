<?php

declare(strict_types=1);

namespace App\Tests\Functional\Inventory;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Inventory\Domain\Warehouse\Warehouse;
use App\Tests\Support\InputConformance\InputValues;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * GET /api/v1/admin/variants/{variantId}/stock-history on PostgreSQL (shop_test, rolled back after each test).
 */
final class StockHistoryEndpointTest extends WebTestCase
{
    use Factories;
    use GrantsStaffAccess;
    use StockEndpointTestTrait;

    private const string UNKNOWN_VARIANT = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60';

    public function testListsTheEntriesNewestFirstWithTheirDetails(): void
    {
        $variantId = $this->variant();
        $this->entry($variantId, '2026-10-01 10:00:00+00:00', 20, ['source' => 'seed', 'reference' => 'seed:'.$variantId, 'physical_after' => 20]);
        $this->entry($variantId, '2026-10-03 12:30:00+02:00', -3, ['type' => 'correction', 'reason' => 'damage', 'note' => 'Zalane', 'physical_after' => 17, 'source' => 'staff', 'actor_id' => 'sub-123', 'actor_name' => 'Anna Admin', 'warehouse_id' => Warehouse::MAIN_ID]);
        $this->entry($variantId, '2026-10-02 10:00:00+00:00', 0, ['type' => 'reservation', 'reserved_delta' => 4, 'physical_after' => 20, 'reserved_after' => 4, 'reference' => 'order-1', 'source' => 'system']);
        $this->entry($this->variant(), '2026-10-04 10:00:00+00:00', 99);

        $body = $this->get($variantId);

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('application/json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertNull($body['next']);
        $items = $this->items($body);
        self::assertSame(
            [
                ['occurredAt' => '2026-10-03T10:30:00+00:00', 'type' => 'correction', 'physicalDelta' => -3, 'reservedDelta' => 0, 'physicalAfter' => 17, 'reservedAfter' => 0, 'reason' => 'damage', 'note' => 'Zalane', 'reference' => null, 'source' => 'staff', 'actorName' => 'Anna Admin', 'warehouse' => ['warehouseId' => Warehouse::MAIN_ID, 'code' => 'GLOWNY', 'name' => 'Magazyn główny']],
                ['occurredAt' => '2026-10-02T10:00:00+00:00', 'type' => 'reservation', 'physicalDelta' => 0, 'reservedDelta' => 4, 'physicalAfter' => 20, 'reservedAfter' => 4, 'reason' => null, 'note' => null, 'reference' => 'order-1', 'source' => 'system', 'actorName' => null, 'warehouse' => null],
                ['occurredAt' => '2026-10-01T10:00:00+00:00', 'type' => 'receipt', 'physicalDelta' => 20, 'reservedDelta' => 0, 'physicalAfter' => 20, 'reservedAfter' => 0, 'reason' => null, 'note' => null, 'reference' => 'seed:'.$variantId, 'source' => 'seed', 'actorName' => null, 'warehouse' => null],
            ],
            $items,
        );
        $this->assertKeysMatchSchema($body, 'StockHistoryResponse');
        $this->assertKeysMatchSchema($items[0], 'StockHistoryItemResponse');
        $this->assertKeysMatchSchema($items[0]['warehouse'], 'WarehouseRefResponse');
        self::assertStringNotContainsString('sub-123', (string) $this->client->getResponse()->getContent());
        $this->assertPrivateAndNotStored();
    }

    public function testAnotherNotationOfTheVariantIdGivesTheSameHistory(): void
    {
        $variantId = $this->variant();
        $this->entry($variantId, '2026-10-01 10:00:00+00:00', 20);
        $canonical = $this->get($variantId);
        self::assertCount(1, $this->items($canonical));

        foreach (InputValues::equivalentUuidForms($variantId) as [$notation]) {
            self::assertSame($canonical, $this->get($notation));
            self::assertResponseStatusCodeSame(200);
        }
    }

    public function testAVariantWithoutAStockRecordHasAnEmptyHistory(): void
    {
        self::assertSame(['items' => [], 'next' => null], $this->get($this->variant()));
        self::assertResponseStatusCodeSame(200);
    }

    public function testDefaultPageHoldsTwentyFiveEntriesAndTheCursorLeadsToTheRest(): void
    {
        $variantId = $this->variant();
        for ($n = 1; $n <= 26; ++$n) {
            $this->entry($variantId, \sprintf('2026-10-01 10:%02d:00+00:00', $n), $n);
        }

        $first = $this->get($variantId);
        $second = $this->get($variantId, 'after='.$this->next($first));

        self::assertCount(25, $this->items($first));
        self::assertSame(26, $this->items($first)[0]['physicalDelta']);
        self::assertIsString($first['next']);
        self::assertSame([1], array_column($this->items($second), 'physicalDelta'));
        self::assertNull($second['next']);
    }

    public function testPagesWithPerPageWithoutRepeatingOrSkippingEntries(): void
    {
        $variantId = $this->variant();
        foreach ([1, 2, 3, 4, 5] as $n) {
            // Entries within one second: the later one has the greater, time-ordered id and comes first.
            $this->entry($variantId, '2026-10-01 10:00:00+00:00', $n);
        }

        $seen = [];
        $query = 'perPage=2';
        for ($page = 0; $page < 5; ++$page) {
            $body = $this->get($variantId, $query);
            array_push($seen, ...array_column($this->items($body), 'physicalDelta'));
            if (null === $body['next']) {
                break;
            }
            $query = 'perPage=2&after='.$this->next($body);
        }

        self::assertSame([5, 4, 3, 2, 1], $seen);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function staffRoles(): iterable
    {
        yield 'marketing' => [[DefaultStaffRoles::MARKETING]];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('staffRoles')]
    public function testEveryStaffRoleCanReadTheHistory(array $roles): void
    {
        $variantId = $this->variant();
        $this->entry($variantId, '2026-10-01 10:00:00+00:00', 5);

        $body = $this->get($variantId, '', self::staffWithRoles($roles));

        self::assertResponseStatusCodeSame(200);
        self::assertCount(1, $this->items($body));
    }

    public function testTheIdOfAProductIsNoVariantAndIsNotFound(): void
    {
        [$productId, $variantId] = $this->productWithVariant();
        $this->entry($variantId, '2026-10-01 10:00:00+00:00', 5);

        $this->get($productId);

        $problem = $this->assertProblem(404);
        self::assertSame('Wariant produktu nie istnieje.', $problem['detail']);
    }

    public function testAnUnknownVariantIsNotFoundEvenWithHistoryLeftBehind(): void
    {
        $this->entry(self::UNKNOWN_VARIANT, '2026-10-01 10:00:00+00:00', 5);

        $this->get(self::UNKNOWN_VARIANT);

        $problem = $this->assertProblem(404);
        self::assertSame('Wariant produktu nie istnieje.', $problem['detail']);
        self::assertStringNotContainsString(self::UNKNOWN_VARIANT, (string) $this->client->getResponse()->getContent());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function idsThatAreNotUuids(): iterable
    {
        yield 'a word' => ['shoes'];
        yield 'a uuid with a suffix' => [self::UNKNOWN_VARIANT.'x'];
        yield 'a uuid without dashes' => [str_replace('-', '', self::UNKNOWN_VARIANT)];
        yield from InputValues::uuidsOutsideTheVersions();
    }

    #[DataProvider('idsThatAreNotUuids')]
    public function testAVariantIdThatIsNotAUuidIsNotFound(string $variantId): void
    {
        $this->get($variantId);

        $this->assertProblem(404);
    }

    public function testBoundariesOfThePageSizeAreAccepted(): void
    {
        $variantId = $this->variant();

        foreach (['perPage=1', 'perPage=100'] as $query) {
            $this->get($variantId, $query);

            self::assertResponseStatusCodeSame(200, $query);
        }
    }

    /**
     * @param array<string, mixed> $columns more columns of the movement row
     */
    private function entry(string $variantId, string $occurredAt, int $physicalDelta, array $columns = []): void
    {
        $columns += [
            'type' => 'receipt', 'reserved_delta' => 0, 'physical_after' => $physicalDelta, 'reserved_after' => 0,
            'reason' => null, 'note' => null, 'reference' => null, 'source' => 'seed', 'actor_id' => null, 'actor_name' => null, 'warehouse_id' => null,
        ];
        $this->connection->executeStatement(
            'INSERT INTO inventory_stock_movement (id, variant_id, type, physical_delta, reserved_delta, physical_after, reserved_after, reason, note, reference, source, actor_id, actor_name, warehouse_id, occurred_at) '
            .'VALUES (:id, :variant_id, :type, :physical_delta, :reserved_delta, :physical_after, :reserved_after, :reason, :note, :reference, :source, :actor_id, :actor_name, :warehouse_id, :occurred_at)',
            ['id' => (string) Uuid::v7(), 'variant_id' => $variantId, 'physical_delta' => $physicalDelta, 'occurred_at' => $occurredAt] + $columns,
        );
    }

    /**
     * Requests the history as a staff member (an administrator unless the token says otherwise).
     *
     * @return array<mixed>
     */
    private function get(string $variantId, string $query = '', ?string $token = null): array
    {
        return $this->request($variantId, $query, 'Bearer '.($token ?? TestTokenFactory::staff(['admin'])));
    }

    /**
     * @return array<mixed>
     */
    private function request(string $variantId, string $query, ?string $authorization): array
    {
        $server = null === $authorization ? [] : ['HTTP_AUTHORIZATION' => $authorization];
        $this->client->request('GET', '/api/v1/admin/variants/'.$variantId.'/stock-history'.('' === $query ? '' : '?'.$query), server: $server);

        $decoded = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param array<mixed> $body
     */
    private function next(array $body): string
    {
        self::assertIsString($body['next']);

        return $body['next'];
    }

    /**
     * @param array<mixed> $body
     *
     * @return list<array<string, mixed>>
     */
    private function items(array $body): array
    {
        self::assertIsArray($body['items']);
        self::assertTrue(array_is_list($body['items']));

        /** @var list<array<string, mixed>> $items */
        $items = $body['items'];

        return $items;
    }
}
