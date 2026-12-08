<?php

declare(strict_types=1);

namespace App\Tests\Functional\Inventory;

use App\Inventory\Domain\Warehouse\Warehouse;
use App\Tests\Functional\Shared\RequiredKeyViolationsTrait;
use App\Tests\Integration\Inventory\StockFixture;
use App\Tests\Support\InputConformance\InputValues;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Zenstruck\Foundry\Test\Factories;

/**
 * POST /api/v1/admin/variants/{variantId}/stock/corrections on PostgreSQL (shop_test, rolled back after each test).
 */
final class CorrectStockEndpointTest extends WebTestCase
{
    use Factories;
    use RequiredKeyViolationsTrait;
    use StockEndpointTestTrait;

    private const string UNKNOWN_VARIANT = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c5a60';

    public function testSetsTheCountedStockAndAnswersWithIt(): void
    {
        $variantId = $this->stockedVariant(10, 3, 4);

        $stock = $this->correct($variantId, ['physical' => 7, 'version' => 4, 'reason' => 'damage', 'note' => ' Zalane ']);

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('application/json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        self::assertSame(
            ['variantId' => $variantId, 'physical' => 7, 'reserved' => 3, 'available' => 4, 'level' => 'low_stock', 'version' => 5, 'warehouse' => ['warehouseId' => Warehouse::MAIN_ID, 'physical' => 7]],
            array_diff_key($stock, ['updatedAt' => 1]),
        );
        self::assertUtcTimestamp($stock);
        $this->assertKeysMatchSchema($stock, 'StockStateResponse');
        $this->assertPrivateAndNotStored();
        self::assertSame(['physical' => 7, 'reserved' => 3, 'version' => 5], $this->storedStock($variantId));
        self::assertSame(
            [['type' => 'correction', 'physical_delta' => -3, 'physical_after' => 7, 'reason' => 'damage', 'note' => 'Zalane', 'reference' => null, 'source' => 'staff', 'actor_id' => TestTokenFactory::STAFF_ID, 'actor_name' => 'admin']],
            $this->movements($variantId),
        );
    }

    public function testAnotherNotationOfTheVariantIdCorrectsTheSameStock(): void
    {
        foreach (InputValues::equivalentUuidForms($this->stockedVariant(10, 3, 4)) as [$notation]) {
            $variantId = strtolower($notation);

            $this->correct($notation, ['physical' => 7, 'version' => 4, 'reason' => 'damage', 'note' => null]);

            self::assertResponseStatusCodeSame(200);
            self::assertSame(['physical' => 7, 'reserved' => 3, 'version' => 5], $this->storedStock($variantId));
            self::assertCount(1, $this->movements($variantId));
        }
    }

    public function testTheFirstCorrectionOfAVariantWithoutStockCreatesIt(): void
    {
        $variantId = $this->variant();

        $stock = $this->correct($variantId, ['physical' => 4, 'version' => null, 'reason' => 'inventory_count', 'note' => null]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([4, 0, 4, 'low_stock', 1], [$stock['physical'], $stock['reserved'], $stock['available'], $stock['level'], $stock['version']]);
        self::assertSame(['physical' => 4, 'reserved' => 0, 'version' => 1], $this->storedStock($variantId));
        self::assertCount(1, $this->movements($variantId));
    }

    public function testTheCurrentValueChangesNeitherTheVersionNorTheHistory(): void
    {
        $variantId = $this->stockedVariant(10, 3, 4);

        $stock = $this->correct($variantId, ['physical' => 10, 'version' => 4, 'reason' => 'inventory_count', 'note' => null]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([10, 3, 7, 'in_stock', 4], [$stock['physical'], $stock['reserved'], $stock['available'], $stock['level'], $stock['version']]);
        self::assertUtcTimestamp($stock);
        self::assertSame(['physical' => 10, 'reserved' => 3, 'version' => 4], $this->storedStock($variantId));
        self::assertSame([], $this->movements($variantId));
    }

    public function testAnEmptyStoredStockKeepsItsVersionWhenCountedAtZeroAndIsThenCorrectedFromIt(): void
    {
        $variantId = $this->variant();
        // The record that CreateEmptyStock stores: 0/0 at version 0, without a history entry.
        $this->connection->executeStatement(
            'INSERT INTO inventory_stock_item (variant_id, physical, reserved, version, updated_at) VALUES (?, 0, 0, 0, now())',
            [$variantId],
        );

        $stock = $this->correct($variantId, ['physical' => 0, 'version' => 0, 'reason' => 'loss', 'note' => null]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([0, 0, 0, 'out_of_stock', 0], [$stock['physical'], $stock['reserved'], $stock['available'], $stock['level'], $stock['version']]);
        self::assertUtcTimestamp($stock);
        self::assertSame([], $this->movements($variantId));

        $stock = $this->correct($variantId, ['physical' => 5, 'version' => $stock['version'], 'reason' => 'inventory_count', 'note' => null]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame([5, 1], [$stock['physical'], $stock['version']]);
        self::assertSame(['physical' => 5, 'reserved' => 0, 'version' => 1], $this->storedStock($variantId));
    }

    public function testCountingNothingForAVariantWithoutStockStoresNothing(): void
    {
        $variantId = $this->variant();

        $stock = $this->correct($variantId, ['physical' => 0, 'version' => null, 'reason' => 'loss', 'note' => null]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            ['variantId' => $variantId, 'physical' => 0, 'reserved' => 0, 'available' => 0, 'level' => 'out_of_stock', 'version' => null, 'updatedAt' => null, 'warehouse' => ['warehouseId' => Warehouse::MAIN_ID, 'physical' => 0]],
            $stock,
        );
        self::assertNull($this->storedStock($variantId));
    }

    /**
     * @return iterable<string, array{int|null}>
     */
    public static function staleVersions(): iterable
    {
        yield 'null for a stored stock' => [null];
        yield 'an older version' => [3];
        yield 'a newer version' => [5];
    }

    #[DataProvider('staleVersions')]
    public function testAStaleVersionIsAConflictAndOverwritesNothing(?int $version): void
    {
        $variantId = $this->stockedVariant(10, 0, 4);

        $this->correct($variantId, ['physical' => 8, 'version' => $version, 'reason' => 'loss', 'note' => null]);

        $problem = $this->assertProblem(409);
        self::assertSame('Stan został w międzyczasie zmieniony. Odśwież go i spróbuj ponownie.', $problem['detail']);
        self::assertSame('about:blank', $problem['type']);
        self::assertSame(['physical' => 10, 'reserved' => 0, 'version' => 4], $this->storedStock($variantId));
        self::assertSame([], $this->movements($variantId));
    }

    public function testRepeatingASuccessfulCorrectionIsAConflict(): void
    {
        $variantId = $this->stockedVariant(10, 0, 4);
        $body = ['physical' => 8, 'version' => 4, 'reason' => 'loss', 'note' => null];
        $this->correct($variantId, $body);
        self::assertResponseStatusCodeSame(200);

        $this->correct($variantId, $body);

        $this->assertProblem(409);
        self::assertSame(['physical' => 8, 'reserved' => 0, 'version' => 5], $this->storedStock($variantId));
        self::assertCount(1, $this->movements($variantId));
    }

    public function testAVersionForAVariantWithoutStockIsAConflict(): void
    {
        $variantId = $this->variant();

        $this->correct($variantId, ['physical' => 5, 'version' => 1, 'reason' => 'inventory_count', 'note' => null]);

        $this->assertProblem(409);
        self::assertNull($this->storedStock($variantId));
    }

    public function testCountingLessThanIsReservedIsAConflictNamingTheReservedQuantity(): void
    {
        $variantId = $this->stockedVariant(10, 6, 2);

        $this->correct($variantId, ['physical' => 5, 'version' => 2, 'reason' => 'loss', 'note' => null]);

        $problem = $this->assertProblem(409);
        self::assertSame('Stan fizyczny we wszystkich magazynach nie może być niższy niż zarezerwowany (6 szt.).', $problem['detail']);
        self::assertSame(['physical' => 10, 'reserved' => 6, 'version' => 2], $this->storedStock($variantId));
        self::assertSame([], $this->movements($variantId));
    }

    public function testAnotherReasonWithANoteIsAccepted(): void
    {
        $variantId = $this->stockedVariant(10, 0, 1);

        $this->correct($variantId, ['physical' => 9, 'version' => 1, 'reason' => 'other', 'note' => 'Zwrot do dostawcy']);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['other', 'Zwrot do dostawcy'], [$this->movements($variantId)[0]['reason'], $this->movements($variantId)[0]['note']]);
    }

    /**
     * @return iterable<string, array{list<string>, int}>
     */
    public static function rolesAndStatuses(): iterable
    {
        yield 'admin' => [['admin'], 200];
        yield 'warehouse' => [['warehouse'], 200];
        yield 'support' => [['support'], 403];
        yield 'marketing' => [['marketing'], 403];
        yield 'support and marketing' => [['support', 'marketing'], 403];
        yield 'no staff role' => [[], 403];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('rolesAndStatuses')]
    public function testOnlyAnAdministratorOrTheWarehouseCorrectsStock(array $roles, int $status): void
    {
        $variantId = $this->stockedVariant(10, 0, 1);

        $this->correct($variantId, ['physical' => 8, 'version' => 1, 'reason' => 'loss', 'note' => null], TestTokenFactory::staff($roles));

        if (403 === $status) {
            $this->assertProblem(403);
            self::assertSame(['physical' => 10, 'reserved' => 0, 'version' => 1], $this->storedStock($variantId));
        } else {
            self::assertResponseStatusCodeSame($status);
        }
    }

    public function testAuthorizationIsCheckedBeforeTheBodyAndTheVariant(): void
    {
        $this->post($this->path(self::UNKNOWN_VARIANT), '{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": "garbage"}', TestTokenFactory::staff(['marketing']));

        $this->assertProblem(403);
    }

    public function testWithoutATokenTheRequestIsUnauthorized(): void
    {
        $variantId = $this->stockedVariant(10, 0, 1);

        $this->post($this->path($variantId), '{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 8, "version": 1, "reason": "loss", "note": null}', null);

        $this->assertUnauthorized();
        self::assertSame(['physical' => 10, 'reserved' => 0, 'version' => 1], $this->storedStock($variantId));
    }

    public function testATokenOfTheShopRealmIsUnauthorized(): void
    {
        $variantId = $this->stockedVariant(10, 0, 1);

        $this->correct($variantId, ['physical' => 8, 'version' => 1, 'reason' => 'loss', 'note' => null], TestTokenFactory::customer());

        $this->assertUnauthorized();
        self::assertSame(['physical' => 10, 'reserved' => 0, 'version' => 1], $this->storedStock($variantId));
    }

    public function testTheIdOfAProductIsNoVariantAndIsNotFound(): void
    {
        [$productId] = $this->productWithVariant();

        $this->correct($productId, ['physical' => 5, 'version' => null, 'reason' => 'inventory_count', 'note' => null]);

        $problem = $this->assertProblem(404);
        self::assertSame('Wariant produktu nie istnieje.', $problem['detail']);
        self::assertNull($this->storedStock($productId));
    }

    public function testAnUnknownVariantIsNotFound(): void
    {
        $this->correct(self::UNKNOWN_VARIANT, ['physical' => 5, 'version' => null, 'reason' => 'inventory_count', 'note' => null]);

        $problem = $this->assertProblem(404);
        self::assertSame('Wariant produktu nie istnieje.', $problem['detail']);
        self::assertNull($this->storedStock(self::UNKNOWN_VARIANT));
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
        $this->correct($variantId, ['physical' => 5, 'version' => null, 'reason' => 'inventory_count', 'note' => null]);

        $this->assertProblem(404);
    }

    public function testTheActorComesFromTheTokenNeverFromTheBody(): void
    {
        $variantId = $this->stockedVariant(10, 0, 1);

        $this->correct(
            $variantId,
            ['physical' => 8, 'version' => 1, 'reason' => 'loss', 'note' => null, 'actorId' => 'forged-id', 'actorName' => 'Forged Name', 'source' => 'seed'],
            TestTokenFactory::staff(['warehouse'], ['preferred_username' => 'wanda.magazyn']),
        );

        self::assertResponseStatusCodeSame(200);
        $movement = $this->movements($variantId)[0];
        self::assertSame(['staff', TestTokenFactory::STAFF_ID, 'wanda.magazyn'], [$movement['source'], $movement['actor_id'], $movement['actor_name']]);
    }

    public function testTheLimitsOfTheCountAreAccepted(): void
    {
        $variantId = $this->stockedVariant(10, 0, 1);

        $this->correct($variantId, ['physical' => 1_000_000, 'version' => 1, 'reason' => 'inventory_count', 'note' => null]);
        self::assertResponseStatusCodeSame(200);
        $this->correct($variantId, ['physical' => 0, 'version' => 2, 'reason' => 'loss', 'note' => null]);
        self::assertResponseStatusCodeSame(200);

        self::assertSame(['physical' => 0, 'reserved' => 0, 'version' => 3], $this->storedStock($variantId));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function rejectedBodies(): iterable
    {
        yield 'a negative count' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": -1, "version": 1, "reason": "loss", "note": null}', ['physical']];
        yield 'over one million' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 1000001, "version": 1, "reason": "loss", "note": null}', ['physical']];
        yield 'a fractional count' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 1.5, "version": 1, "reason": "loss", "note": null}', ['physical']];
        yield 'a whole count as a float' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 5.0, "version": 1, "reason": "loss", "note": null}', ['physical']];
        yield 'a count in a string' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": "5", "version": 1, "reason": "loss", "note": null}', ['physical']];
        yield 'a null count' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": null, "version": 1, "reason": "loss", "note": null}', ['physical']];
        yield 'no count' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "version": 1, "reason": "loss", "note": null}', ['physical']];
        yield 'a version in a string' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 5, "version": "1", "reason": "loss", "note": null}', ['version']];
        yield 'a fractional version' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 5, "version": 1.5, "reason": "loss", "note": null}', ['version']];
        yield 'a boolean version' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 5, "version": false, "reason": "loss", "note": null}', ['version']];
        yield 'no version' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 5, "reason": "loss", "note": null}', ['version']];
        yield 'an unknown reason' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 5, "version": 1, "reason": "theft", "note": null}', ['reason']];
        yield 'a reason in another letter case' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 5, "version": 1, "reason": "LOSS", "note": null}', ['reason']];
        yield 'a null reason' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 5, "version": 1, "reason": null, "note": null}', ['reason']];
        yield 'a reason that is a number' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 5, "version": 1, "reason": 1, "note": null}', ['reason']];
        yield 'no reason' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 5, "version": 1, "note": null}', ['reason']];
        yield 'another reason without a note' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 5, "version": 1, "reason": "other", "note": null}', ['note']];
        yield 'another reason with a blank note' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 5, "version": 1, "reason": "other", "note": "   "}', ['note']];
        yield 'a note over 500 characters' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 5, "version": 1, "reason": "loss", "note": "'.str_repeat('n', 501).'"}', ['note']];
        yield 'a note that is a number' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 5, "version": 1, "reason": "loss", "note": 5}', ['note']];
        yield 'no note' => ['{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 5, "version": 1, "reason": "loss"}', ['note']];
        yield 'an empty object' => ['{}', ['warehouseId', 'physical', 'version', 'reason', 'note']];
        yield 'an empty body' => ['', ['warehouseId', 'physical', 'version', 'reason', 'note']];
        yield 'a list' => ['[5, 1, "loss", null]', ['warehouseId', 'physical', 'version', 'reason', 'note']];
        yield 'an unknown warehouse' => ['{"warehouseId": "0193a000-0000-7000-8000-0000000000ff", "physical": 5, "version": 1, "reason": "loss", "note": null}', ['warehouseId']];
    }

    /**
     * @param list<string> $paths
     */
    #[DataProvider('rejectedBodies')]
    public function testAnInvalidBodyIsUnprocessableAndChangesNothing(string $body, array $paths): void
    {
        $variantId = $this->stockedVariant(10, 0, 1);

        $this->post($this->path($variantId), $body, TestTokenFactory::staff(['admin']));

        self::assertEqualsCanonicalizing($paths, $this->violationPaths());
        self::assertSame(['physical' => 10, 'reserved' => 0, 'version' => 1], $this->storedStock($variantId));
        self::assertSame([], $this->movements($variantId));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function omittedBodyKeys(): iterable
    {
        return self::omittedKeys(['warehouseId', 'physical', 'version', 'reason', 'note']);
    }

    /**
     * Also for the keys that accept null: a missing `version` is no variant without a stock record.
     *
     * @param list<string> $omitted
     */
    #[DataProvider('omittedBodyKeys')]
    public function testAnOmittedKeyIsOnePolishRequiredViolationAtThatKey(array $omitted): void
    {
        $variantId = $this->stockedVariant(10, 0, 1);

        $problem = $this->post($this->path($variantId), json_encode(self::bodyWithout(['warehouseId' => Warehouse::MAIN_ID, 'physical' => 5, 'version' => 1, 'reason' => 'loss', 'note' => null], $omitted), \JSON_THROW_ON_ERROR), TestTokenFactory::staff(['admin']));

        self::assertSame(422, $problem['status'] ?? null);
        self::assertRequiredAt($omitted, $problem['violations'] ?? null);
        self::assertSame(['physical' => 10, 'reserved' => 0, 'version' => 1], $this->storedStock($variantId));
        self::assertSame([], $this->movements($variantId));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}> the changed keys, the key of the violation and its message
     */
    public static function nullsAndWrongTypes(): iterable
    {
        $physical = 'Stan policzony musi być liczbą całkowitą.';
        $version = 'Wersja stanu musi być liczbą całkowitą albo null.';
        $reason = 'Wybierz powód korekty: inwentaryzacja, uszkodzenie, zaginięcie albo inne.';
        $note = 'Notatka musi być tekstem.';

        yield 'a null count' => [['physical' => null], 'physical', 'Stan policzony jest wymagany.'];
        yield 'a count in a string' => [['physical' => '5'], 'physical', $physical];
        yield 'a fractional count' => [['physical' => 5.5], 'physical', $physical];
        yield 'a boolean count' => [['physical' => true], 'physical', $physical];
        yield 'a count that is a list' => [['physical' => [5]], 'physical', $physical];
        yield 'a count that is an object' => [['physical' => new \stdClass()], 'physical', $physical];
        yield 'a version in a string' => [['version' => '1'], 'version', $version];
        yield 'a fractional version' => [['version' => 1.5], 'version', $version];
        yield 'a boolean version' => [['version' => false], 'version', $version];
        yield 'a version that is a list' => [['version' => [1]], 'version', $version];
        yield 'a null reason' => [['reason' => null], 'reason', $reason];
        yield 'a reason that is a number' => [['reason' => 1], 'reason', $reason];
        yield 'a reason that is a boolean' => [['reason' => true], 'reason', $reason];
        yield 'a reason that is a list' => [['reason' => ['loss']], 'reason', $reason];
        yield 'an unknown reason' => [['reason' => 'theft'], 'reason', $reason];
        yield 'a note that is a number' => [['note' => 5], 'note', $note];
        yield 'a note that is a boolean' => [['note' => true], 'note', $note];
        yield 'a note that is a list' => [['note' => ['a']], 'note', $note];
        yield 'a note that is an object' => [['note' => new \stdClass()], 'note', $note];
        yield 'another reason with a note that is a number' => [['reason' => 'other', 'note' => 5], 'note', $note];
        yield 'another reason with a null note' => [['reason' => 'other', 'note' => null], 'note', 'Przy powodzie „inne” notatka jest wymagana.'];
    }

    /**
     * @param array<string, mixed> $changed
     */
    #[DataProvider('nullsAndWrongTypes')]
    public function testANullOrAWrongTypeIsExactlyOnePolishViolationAtItsKey(array $changed, string $key, string $message): void
    {
        $variantId = $this->stockedVariant(10, 0, 1);

        $problem = $this->correct($variantId, [...['physical' => 5, 'version' => 1, 'reason' => 'loss', 'note' => null], ...$changed]);

        self::assertSame(422, $problem['status'] ?? null);
        self::assertSame([[$key, $message]], self::pathsWithTitles($problem['violations'] ?? null));
        self::assertSame(['physical' => 10, 'reserved' => 0, 'version' => 1], $this->storedStock($variantId));
    }

    public function testTheViolationsShownAtTheFieldsAreInPolish(): void
    {
        $variantId = $this->stockedVariant(10, 0, 1);

        $this->correct($variantId, ['physical' => -1, 'version' => 1, 'reason' => 'theft', 'note' => str_repeat('n', 501)]);
        $problem = $this->assertProblem(422);
        self::assertIsArray($problem['violations']);
        self::assertSame(
            [
                'physical' => 'Stan policzony musi wynosić od 0 do 1 000 000 szt.',
                'reason' => 'Wybierz powód korekty: inwentaryzacja, uszkodzenie, zaginięcie albo inne.',
                'note' => 'Notatka może mieć najwyżej 500 znaków.',
            ],
            array_column($problem['violations'], 'title', 'propertyPath'),
        );

        $this->correct($variantId, ['physical' => 5, 'version' => 1, 'reason' => 'other', 'note' => null]);
        $problem = $this->assertProblem(422);
        self::assertIsArray($problem['violations']);
        self::assertSame(['note' => 'Przy powodzie „inne” notatka jest wymagana.'], array_column($problem['violations'], 'title', 'propertyPath'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notesWithControlCharacters(): iterable
    {
        yield 'NUL inside' => ["a\0b"];
        yield 'NUL at the end' => ["a\0"];
        yield 'escape' => ["a\x1Bb"];
        yield 'delete' => ["a\x7Fb"];
        yield 'next line (C1)' => ["a\u{85}b"];
        yield 'C1 control character inside' => ["a\u{9F}b"];
        yield 'C1 control character at the end' => ["a\u{9F}"];
        yield 'line separator inside' => ["a\u{2028}b"];
        yield 'line separator at the end' => ["a\u{2028}"];
        yield 'paragraph separator inside' => ["a\u{2029}b"];
        yield 'paragraph separator at the end' => ["a\u{2029}"];
    }

    /**
     * PostgreSQL's driver would cut the note at NUL without a word, so the history would not keep what was sent.
     */
    #[DataProvider('notesWithControlCharacters')]
    public function testANoteWithAControlCharacterIsUnprocessableAndChangesNothing(string $note): void
    {
        $variantId = $this->stockedVariant(10, 0, 1);

        $this->correct($variantId, ['physical' => 8, 'version' => 1, 'reason' => 'other', 'note' => $note]);

        $problem = $this->assertProblem(422);
        self::assertIsArray($problem['violations']);
        self::assertSame(['note' => 'Notatka nie może zawierać znaków sterujących (poza tabulatorem i końcem wiersza).'], array_column($problem['violations'], 'title', 'propertyPath'));
        self::assertSame(['physical' => 10, 'reserved' => 0, 'version' => 1], $this->storedStock($variantId));
        self::assertSame([], $this->movements($variantId));
    }

    public function testMalformedJsonIsABadRequest(): void
    {
        $variantId = $this->stockedVariant(10, 0, 1);

        $this->post($this->path($variantId), '{"warehouseId": "'.Warehouse::MAIN_ID.'", "physical": 5,', TestTokenFactory::staff(['admin']));

        $this->assertProblem(400);
        self::assertSame(['physical' => 10, 'reserved' => 0, 'version' => 1], $this->storedStock($variantId));
    }

    public function testAFormBodyIsNotAccepted(): void
    {
        $variantId = $this->stockedVariant(10, 0, 1);

        $this->post($this->path($variantId), 'physical=5&version=1&reason=loss', TestTokenFactory::staff(['admin']), contentType: 'application/x-www-form-urlencoded');

        $this->assertProblem(415);
        self::assertSame(['physical' => 10, 'reserved' => 0, 'version' => 1], $this->storedStock($variantId));
    }

    private function stockedVariant(int $physical, int $reserved, int $version): string
    {
        return StockFixture::stock($this->connection, $physical, $reserved, $version, $this->variant());
    }

    private function path(string $variantId): string
    {
        return '/api/v1/admin/variants/'.$variantId.'/stock/corrections';
    }

    /**
     * Corrects the stock as a staff member (an administrator unless the token says otherwise).
     *
     * @param array<string, mixed> $body
     *
     * @return array<mixed>
     */
    private function correct(string $variantId, array $body, ?string $token = null): array
    {
        return $this->post($this->path($variantId), json_encode(['warehouseId' => Warehouse::MAIN_ID] + $body, \JSON_THROW_ON_ERROR), $token ?? TestTokenFactory::staff(['admin']));
    }
}
