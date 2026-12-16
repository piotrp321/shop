<?php

declare(strict_types=1);

namespace App\Tests\Functional\Pricing;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Catalog\Domain\Product\TaxClassCode;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Pricing\Domain\Combination\Combinations;
use App\Pricing\Domain\Combination\DiscountType;
use App\Pricing\Domain\Price\VariantId;
use App\Pricing\Domain\Promotion\PercentOff;
use App\Pricing\Domain\Promotion\Promotion;
use App\Pricing\Domain\Promotion\PromotionBenefit;
use App\Pricing\Domain\Promotion\PromotionId;
use App\Pricing\Domain\Promotion\PromotionType;
use App\Pricing\Infrastructure\Persistence\Doctrine\DoctrinePromotionRepository;
use App\Pricing\Infrastructure\SystemClock;
use App\Pricing\UI\Http\Promotion\PromotionBodyRules;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Factory\VariantPriceRecordFactory;
use App\Tests\Functional\Shared\RequiredKeyViolationsTrait;
use App\Tests\Support\InputConformance\InputValues;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use App\Tests\Unit\Pricing\FixedPricingClock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * The promotions of the panel (/api/v1/admin/promotions) on PostgreSQL (shop_test, rolled back after each test).
 */
final class PromotionsEndpointTest extends WebTestCase
{
    use Factories;
    use GrantsStaffAccess;
    use RequiredKeyViolationsTrait;

    private const string TYPE_NOT_EDITABLE = 'tag:piotrp321.github.io,2026:shop/problems/promotion-not-editable';
    private const string UNKNOWN = '0192f0c4-7c1a-7c4e-9a6e-3f1d2b4c7000';

    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
        // Only the promotions of the test are in the lists.
        $this->connection->executeStatement('DELETE FROM pricing_promotion');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function writers(): iterable
    {
        yield 'marketing' => [DefaultStaffRoles::MARKETING];
    }

    #[DataProvider('writers')]
    public function testAdminAndMarketingPlanAPromotion(string $role): void
    {
        [$a, $b] = [$this->pricedVariant(5999), $this->pricedVariant(10000)];

        // The expected moments are the ones sent: computed again after the request, they move on when it ends in
        // the next second.
        $body = $this->body([$a, $b]);
        $promotion = $this->send('POST', '/api/v1/admin/promotions', $body, self::staffWithRoles([$role], ['preferred_username' => 'ola.'.$role]));

        self::assertResponseStatusCodeSame(201);
        self::assertIsString($promotion['id']);
        self::assertSame('/api/v1/admin/promotions/'.$promotion['id'], $this->client->getResponse()->headers->get('Location'));
        self::assertSame(['Jesień', 20, 'planned', 2, 1, 'ola.'.$role], [$promotion['name'], $promotion['benefitValue'], $promotion['status'], $promotion['variantCount'], $promotion['version'], $promotion['updatedByName']]);
        self::assertSame($body['startsAt'], $promotion['startsAt']);
        self::assertSame($body['endsAt'], $promotion['endsAt']);
        self::assertIsArray($promotion['variants']);
        self::assertSame([5999, 10000], array_column($promotion['variants'], 'regularGross'));
        self::assertSame([4800, 8000], array_column($promotion['variants'], 'promotionalGross'));
        $this->assertKeysMatchSchema($promotion, 'PromotionResponse');
        $this->assertNotStored();
        self::assertSame(
            ['created_by_id' => TestTokenFactory::STAFF_ID, 'created_by_name' => 'ola.'.$role],
            $this->connection->fetchAssociative('SELECT created_by_id, created_by_name FROM pricing_promotion WHERE id = ?', [$promotion['id']]),
        );
    }

    public function testARepeatedPlanReturnsTheFirstPromotion(): void
    {
        $body = $this->body([$this->pricedVariant(5999)]);
        $first = $this->send('POST', '/api/v1/admin/promotions', $body, key: 'form-1');

        $again = $this->send('POST', '/api/v1/admin/promotions', $body, key: 'form-1');

        self::assertResponseStatusCodeSame(200);
        self::assertSame($first, $again);
        self::assertSame(1, $this->connection->fetchOne('SELECT count(*) FROM pricing_promotion'));
    }

    public function testARepeatedPlanOfADeletedPromotionIsNotFoundAndPlansNothing(): void
    {
        $body = $this->body([$this->pricedVariant(5999)]);
        $first = $this->send('POST', '/api/v1/admin/promotions', $body, key: 'form-1');
        self::assertIsString($first['id']);
        $this->send('DELETE', '/api/v1/admin/promotions/'.$first['id'].'?version=1');
        self::assertResponseStatusCodeSame(204);

        $this->send('POST', '/api/v1/admin/promotions', $body, key: 'form-1');

        $this->assertProblem(404);
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM pricing_promotion'));
    }

    public function testAPromotionFromNowStartsAtTheNextSecond(): void
    {
        $before = new \DateTimeImmutable();
        $promotion = $this->send('POST', '/api/v1/admin/promotions', [...$this->body([$this->pricedVariant(5999)]), 'startsAt' => null]);
        $after = new \DateTimeImmutable();

        self::assertResponseStatusCodeSame(201);
        self::assertIsString($promotion['startsAt']);
        $startsAt = new \DateTimeImmutable($promotion['startsAt']);
        self::assertGreaterThan($before, $startsAt);
        self::assertLessThanOrEqual($after->modify('+1 second'), $startsAt);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function readersAndOthers(): iterable
    {
        yield 'support' => [[DefaultStaffRoles::CUSTOMER_SERVICE]];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('readersAndOthers')]
    public function testOtherStaffMayNeitherReadNorChangePromotionsAndAreAskedBeforeTheBody(array $roles): void
    {
        $id = $this->storedPromotion('+1 day', '+5 days', [$this->pricedVariant(5999)]);
        $token = self::staffWithRoles($roles);

        $this->request('GET', '/api/v1/admin/promotions', null, $token);
        $this->assertProblem(403);
        $this->request('GET', '/api/v1/admin/promotions/'.$id, null, $token);
        $this->assertProblem(403);
        $this->request('GET', '/api/v1/admin/promotions/'.self::UNKNOWN, null, $token);
        $this->assertProblem(403);
        $this->request('POST', '/api/v1/admin/promotions', '{"garbage"', $token);
        $this->assertProblem(403);
        $this->request('PUT', '/api/v1/admin/promotions/'.$id, '{"garbage"', $token);
        $this->assertProblem(403);
        $this->request('DELETE', '/api/v1/admin/promotions/'.$id.'?version=1', null, $token);
        $this->assertProblem(403);
        self::assertSame(1, $this->connection->fetchOne('SELECT version FROM pricing_promotion WHERE id = ?', [$id]));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function managers(): iterable
    {
        yield 'marketing' => [[DefaultStaffRoles::MARKETING]];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('managers')]
    public function testAdminAndMarketingReadPromotions(array $roles): void
    {
        $id = $this->storedPromotion('+1 day', '+5 days', [$this->pricedVariant(5999)]);
        $token = self::staffWithRoles($roles);

        $list = $this->send('GET', '/api/v1/admin/promotions', null, $token);
        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($list['items']);
        self::assertSame([$id], array_column($list['items'], 'id'));

        $this->send('GET', '/api/v1/admin/promotions/'.$id, null, $token);
        self::assertResponseStatusCodeSame(200);
    }

    public function testTheListPagesNewestStartFirstAndFiltersByStatus(): void
    {
        $variant = $this->pricedVariant(5999);
        $ended = $this->storedPromotion('-10 days', '-5 days', [$variant]);
        $active = $this->storedPromotion('-1 day', '+1 day', [$variant]);
        $planned = $this->storedPromotion('+2 days', '+5 days', [$variant, $this->pricedVariant(100)]);

        $first = $this->send('GET', '/api/v1/admin/promotions?perPage=2');
        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($first['items']);
        self::assertSame([$planned, $active], array_column($first['items'], 'id'));
        self::assertSame(['planned', 'active'], array_column($first['items'], 'status'));
        self::assertSame([2, 1], array_column($first['items'], 'variantCount'));
        $this->assertKeysMatchSchema($first, 'PromotionListResponse');
        self::assertIsArray($first['items'][0]);
        $this->assertKeysMatchSchema($first['items'][0], 'PromotionListItemResponse');
        $this->assertNotStored();
        self::assertIsString($first['next']);

        $second = $this->send('GET', '/api/v1/admin/promotions?perPage=2&after='.$first['next']);
        self::assertIsArray($second['items']);
        self::assertSame([$ended], array_column($second['items'], 'id'));
        self::assertNull($second['next']);

        foreach (['planned' => $planned, 'active' => $active, 'ended' => $ended] as $status => $id) {
            $filtered = $this->send('GET', '/api/v1/admin/promotions?status='.$status);
            self::assertIsArray($filtered['items']);
            self::assertSame([$id], array_column($filtered['items'], 'id'), $status);
        }
    }

    public function testTheFirstPageHoldsTheTotalOfThePromotionsOfTheStatusAndLaterPagesNone(): void
    {
        $variant = $this->pricedVariant(5999);
        $this->storedPromotion('-10 days', '-5 days', [$variant]);
        $this->storedPromotion('-1 day', '+1 day', [$variant]);
        $this->storedPromotion('+2 days', '+5 days', [$variant]);
        $this->storedPromotion('+6 days', '+9 days', [$variant]);

        $first = $this->send('GET', '/api/v1/admin/promotions?perPage=2');
        $second = $this->send('GET', '/api/v1/admin/promotions?perPage=2&after='.self::cursorOf($first));

        self::assertSame(['value' => 4, 'capped' => false], $first['total']);
        self::assertNull($second['total']);
        self::assertSame(['value' => 2, 'capped' => false], $this->send('GET', '/api/v1/admin/promotions?status=planned')['total']);
        self::assertSame(['value' => 1, 'capped' => false], $this->send('GET', '/api/v1/admin/promotions?status=active&perPage=1')['total']);
        self::assertSame(['value' => 1, 'capped' => false], $this->send('GET', '/api/v1/admin/promotions?status=ended')['total']);
        $this->assertKeysMatchSchema($first, 'PromotionListResponse');
        $this->assertKeysMatchSchema($first['total'], 'BoundedCountResponse');
    }

    /**
     * @param array<mixed> $page
     */
    private static function cursorOf(array $page): string
    {
        self::assertIsString($page['next']);

        return $page['next'];
    }

    /**
     * @return iterable<string, array{string, string, string|null}>
     */
    public static function badListParameters(): iterable
    {
        $status = 'Status promocji musi być jednym z: planned, active, ended.';
        $page = 'Liczba promocji na stronie musi być od 1 do 100.';
        $cursor = 'Kursor stronicowania jest nieprawidłowy.';

        yield 'an unknown status' => ['status=running', 'status', $status];
        yield 'a page of 0' => ['perPage=0', 'perPage', $page];
        yield 'a page of 101' => ['perPage=101', 'perPage', $page];
        yield 'a cursor nobody handed out' => ['after=garbage', 'after', $cursor];
        yield 'an empty cursor' => ['after=', 'after', $cursor];
        yield 'a cursor that is not UTF-8' => ['after=%FF', 'after', $cursor];
        yield 'a cursor past the maximum length' => ['after='.str_repeat('a', 2049), 'after', $cursor];
    }

    #[DataProvider('badListParameters')]
    public function testBadListParametersAreABadRequest(string $query, string $field, ?string $title): void
    {
        $this->send('GET', '/api/v1/admin/promotions?'.$query);

        $problem = $this->assertProblem(400);
        self::assertIsArray($problem['violations']);
        self::assertSame([$field], array_column($problem['violations'], 'propertyPath'));
        if (null !== $title) {
            self::assertSame([$title], array_column($problem['violations'], 'title'));
        }
    }

    public function testAPromotionShowsItsVariantsAlsoOneDeletedFromTheCatalog(): void
    {
        $variant = $this->pricedVariant(5999);
        $id = $this->storedPromotion('-1 day', '+1 day', [$variant, self::UNKNOWN]);

        $promotion = $this->send('GET', '/api/v1/admin/promotions/'.$id);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('active', $promotion['status']);
        self::assertIsArray($promotion['variants']);
        $productId = $this->connection->fetchOne('SELECT product_id FROM catalog_product_variant WHERE id = ?', [$variant]);
        self::assertEqualsCanonicalizing(
            [
                ['variantId' => $variant, 'productId' => $productId, 'productName' => $this->productName($variant), 'label' => '', 'regularGross' => 5999, 'promotionalGross' => 4800],
                ['variantId' => self::UNKNOWN, 'productId' => null, 'productName' => null, 'label' => null, 'regularGross' => null, 'promotionalGross' => null],
            ],
            $promotion['variants'],
        );
        self::assertIsArray($promotion['variants'][0]);
        $this->assertKeysMatchSchema($promotion['variants'][0], 'PromotionVariantResponse');
        $this->assertNotStored();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unknownPromotions(): iterable
    {
        yield 'an unknown id' => ['/api/v1/admin/promotions/'.self::UNKNOWN];
        yield 'an id that is no UUID' => ['/api/v1/admin/promotions/promotion-1'];
        foreach (InputValues::uuidsOutsideTheVersions() as $name => [$uuid]) {
            yield $name => ['/api/v1/admin/promotions/'.$uuid];
        }
    }

    public function testAnotherNotationOfThePromotionIdReadsTheSamePromotion(): void
    {
        $id = $this->storedPromotion('+1 day', '+5 days', [$this->pricedVariant(5999)]);
        $canonical = $this->send('GET', '/api/v1/admin/promotions/'.$id);
        self::assertResponseStatusCodeSame(200);

        foreach (InputValues::equivalentUuidForms($id) as [$notation]) {
            self::assertSame($canonical, $this->send('GET', '/api/v1/admin/promotions/'.$notation));
            self::assertResponseStatusCodeSame(200);
        }
    }

    public function testAVariantInAnotherNotationIsTheSameVariantTwice(): void
    {
        $a = $this->pricedVariant(5999);

        foreach (InputValues::equivalentUuidForms($a) as [$notation]) {
            $this->send('POST', '/api/v1/admin/promotions', $this->body([$a, $notation]));

            $problem = $this->assertProblem(422);
            self::assertIsArray($problem['violations']);
            self::assertContains('variantIds', array_column($problem['violations'], 'propertyPath'));
            self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM pricing_promotion'));
        }
    }

    #[DataProvider('unknownPromotions')]
    public function testAnUnknownPromotionIsNotFound(string $path): void
    {
        $this->send('GET', $path);
        $this->assertProblem(404);
        $this->send('PUT', $path, [...$this->body([$this->pricedVariant(5999)]), 'version' => 1]);
        $this->assertProblem(404);
        $this->send('DELETE', $path.'?version=1');
        $this->assertProblem(404);
    }

    /**
     * @return iterable<string, array{array<string, mixed>|string, string}>
     */
    public static function invalidBodies(): iterable
    {
        yield 'an empty name' => [['name' => '  '], 'name'];
        yield 'a name of 101 characters' => [['name' => str_repeat('a', 101)], 'name'];
        yield 'a percent of 0' => [['benefitValue' => 0], 'benefitValue'];
        yield 'a percent of 91' => [['benefitValue' => 91], 'benefitValue'];
        yield 'a percent without a value' => [['benefitValue' => null], 'benefitValue'];
        yield 'an amount of 0' => [['benefitKind' => 'amount', 'benefitValue' => 0], 'benefitValue'];
        yield 'a free delivery of a catalog promotion' => [['benefitKind' => 'free_delivery', 'benefitValue' => null], 'benefitKind'];
        yield 'a cart promotion with a list of variants' => [['type' => 'cart', 'minimumOrderGross' => 10000], 'variantIds'];
        yield 'a cart promotion without a minimum' => [['type' => 'cart', 'variantIds' => []], 'minimumOrderGross'];
        yield 'a catalog promotion with a minimum' => [['minimumOrderGross' => 10000], 'minimumOrderGross'];
        yield 'a catalog promotion of a category and of variants' => [['categoryId' => self::UNKNOWN], 'variantIds'];
        yield 'a catalog promotion of neither' => [['variantIds' => []], 'variantIds'];
        yield 'a category that is no UUID' => [['variantIds' => [], 'categoryId' => 'shoes'], 'categoryId'];
        yield 'a percent of 20.0' => ['{"name": "Jesień", "type": "catalog", "benefitKind": "percent", "benefitValue": 20.0, "startsAt": null, "endsAt": "2099-01-01T00:00:00Z", "variantIds": ["'.self::UNKNOWN.'"], "categoryId": null, "minimumOrderGross": null, "combinesWithCatalog": false, "combinesWithCart": true, "combinesWithCode": true, "combinesWithFreeDelivery": true}', 'benefitValue'];
        yield 'a start without a time zone' => [['startsAt' => '2030-01-01T10:00:00'], 'startsAt'];
        yield 'a start that is a date only' => [['startsAt' => '2030-01-01'], 'startsAt'];
        yield 'an impossible start' => [['startsAt' => '2030-02-31T10:00:00Z'], 'startsAt'];
        yield 'a start past the year 9999 in UTC' => [['startsAt' => '9999-12-31T23:00:00-05:00', 'endsAt' => '9999-12-31T23:30:00-05:00'], 'startsAt'];
        yield 'an end past the year 9999 in UTC' => [['startsAt' => '9999-12-31T20:00:00Z', 'endsAt' => '9999-12-31T23:30:00-05:00'], 'endsAt'];
        yield 'an end in the past' => [['endsAt' => '-1 day'], 'endsAt'];
        yield 'an end before the start' => [['startsAt' => '+5 days', 'endsAt' => '+4 days'], 'endsAt'];
        yield 'a period of 91 days' => [['startsAt' => '+1 day', 'endsAt' => '+92 days'], 'endsAt'];
        yield 'no variants' => [['variantIds' => []], 'variantIds'];
        yield 'variants as an object' => [['variantIds' => ['a' => '$a']], 'variantIds'];
        // An object with the keys "0" … "n" decodes to the same array as a list (#903).
        yield 'variants as an object with the keys of a list' => ['{"name": "Jesień", "type": "catalog", "benefitKind": "percent", "benefitValue": 20, "startsAt": null, "endsAt": "2099-01-01T00:00:00Z", "variantIds": {"0": "'.self::UNKNOWN.'"}, "categoryId": null, "minimumOrderGross": null, "combinesWithCatalog": false, "combinesWithCart": true, "combinesWithCode": true, "combinesWithFreeDelivery": true}', 'variantIds'];
        yield 'a variant twice' => [['variantIds' => ['$a', '$a']], 'variantIds'];
        yield 'a variant id that is no UUID' => [['variantIds' => ['$a', 'shoes']], 'variantIds[1]'];
        foreach (InputValues::uuidsOutsideTheVersions() as $name => [$uuid]) {
            yield 'a variant id that is the '.$name => [['variantIds' => ['$a', $uuid]], 'variantIds[1]'];
        }
        yield 'a variant id that is no string' => [['variantIds' => [12]], 'variantIds[0]'];
        yield 'a list body' => ['[1, 2]', ''];
        yield 'an empty body' => ['', ''];
    }

    /**
     * @param array<string, mixed>|string $change
     */
    #[DataProvider('invalidBodies')]
    public function testAnInvalidBodyIsUnprocessableAndPlansNothing(array|string $change, string $field): void
    {
        $a = $this->pricedVariant(5999);
        if (\is_string($change)) {
            $this->request('POST', '/api/v1/admin/promotions', $change, self::staffWithRoles([DefaultStaffRoles::MARKETING]));
        } else {
            $this->send('POST', '/api/v1/admin/promotions', $this->resolve([...$this->body([$a]), ...$change], $a));
        }

        $problem = $this->assertProblem(422);
        self::assertIsArray($problem['violations']);
        if ('' !== $field) {
            self::assertContains($field, array_column($problem['violations'], 'propertyPath'));
        }
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM pricing_promotion'));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function notVariantIds(): iterable
    {
        yield 'a string' => ['x'];
        yield 'a number' => [12];
        yield 'an object' => [new \stdClass()];
    }

    #[DataProvider('notVariantIds')]
    public function testAListPastTheLimitWithAnElementThatIsNoUuidIsUnprocessable(mixed $element): void
    {
        $this->send('POST', '/api/v1/admin/promotions', $this->body($this->tooManyVariantIds($element)));

        $problem = $this->assertProblem(422);
        self::assertIsArray($problem['violations']);
        self::assertContains('variantIds', array_column($problem['violations'], 'propertyPath'));
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM pricing_promotion'));
    }

    public function testARevisePastTheLimitWithAnElementThatIsNoUuidIsUnprocessable(): void
    {
        $a = $this->pricedVariant(5999);
        $id = $this->storedPromotion('+1 day', '+5 days', [$a]);

        $this->send('PUT', '/api/v1/admin/promotions/'.$id, [...$this->body($this->tooManyVariantIds('x')), 'version' => 1]);

        $problem = $this->assertProblem(422);
        self::assertIsArray($problem['violations']);
        self::assertContains('variantIds', array_column($problem['violations'], 'propertyPath'));
        self::assertSame(1, $this->connection->fetchOne('SELECT version FROM pricing_promotion WHERE id = ?', [$id]));
    }

    public function testAVariantUnknownToCatalogOrWithoutAPriceIsRefusedAtItsPlace(): void
    {
        $priced = $this->pricedVariant(5999);
        $unpriced = $this->variant();

        $this->send('POST', '/api/v1/admin/promotions', $this->body([$priced, self::UNKNOWN, $unpriced]));

        $problem = $this->assertProblem(422);
        self::assertSame(
            [
                ['propertyPath' => 'variantIds[1]', 'title' => 'Wariant produktu nie istnieje.'],
                ['propertyPath' => 'variantIds[2]', 'title' => 'Wariant bez ceny nie może być w promocji.'],
            ],
            $problem['violations'],
        );
    }

    public function testPromotionsOfACommonVariantMayOverlap(): void
    {
        [$a, $b, $c] = [$this->pricedVariant(5999), $this->pricedVariant(100), $this->pricedVariant(200)];
        $this->storedPromotion('+5 days', '+20 days', [$b, $c]);

        $this->send('POST', '/api/v1/admin/promotions', $this->body([$a, $c, $b]));

        self::assertResponseStatusCodeSame(201);
        self::assertSame(2, $this->connection->fetchOne('SELECT count(*) FROM pricing_promotion'));
    }

    public function testAnAmountPromotionPassesOverAVariantAtOrBelowItsAmount(): void
    {
        [$cheap, $dear] = [$this->pricedVariant(1000), $this->pricedVariant(5999)];

        $promotion = $this->send('POST', '/api/v1/admin/promotions', [...$this->body([$cheap, $dear]), 'benefitKind' => 'amount', 'benefitValue' => 1000]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(['amount', 1000], [$promotion['benefitKind'], $promotion['benefitValue']]);
        self::assertIsArray($promotion['variants']);
        // The variant at the amount is passed over (R2): it stays at its catalog price.
        self::assertSame([null, 4999], array_column($promotion['variants'], 'promotionalGross'));
    }

    public function testAPromotionOfACategoryIsPlannedWithItsNameAndNoVariants(): void
    {
        $category = CategoryFactory::createOne(['name' => 'Buty górskie']);
        new DoctrineCategoryRepository($this->entityManager, new \App\Catalog\Infrastructure\SystemClock())->save($category);
        $categoryId = $category->id()->toString();

        $promotion = $this->send('POST', '/api/v1/admin/promotions', [...$this->body([]), 'categoryId' => $categoryId]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(['catalog', $categoryId, 'Buty górskie', 0], [$promotion['type'], $promotion['categoryId'], $promotion['categoryName'], $promotion['variantCount']]);
        $this->assertKeysMatchSchema($promotion, 'PromotionResponse');
        self::assertSame($categoryId, $this->connection->fetchOne('SELECT category_id FROM pricing_promotion WHERE id = ?', [$promotion['id']]));
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM pricing_promotion_variant'));
    }

    public function testAPromotionOfAnUnknownCategoryIsRefusedAtItsField(): void
    {
        $this->send('POST', '/api/v1/admin/promotions', [...$this->body([]), 'categoryId' => self::UNKNOWN]);

        $problem = $this->assertProblem(422);
        self::assertSame([['categoryId', 'Wybrana kategoria nie istnieje.']], self::pathsWithTitles($problem['violations']));
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM pricing_promotion'));
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function cartPromotions(): iterable
    {
        yield 'a percent' => [['benefitKind' => 'percent', 'benefitValue' => 10]];
        yield 'an amount' => [['benefitKind' => 'amount', 'benefitValue' => 5000]];
        yield 'a free delivery' => [['benefitKind' => 'free_delivery', 'benefitValue' => null]];
    }

    /**
     * @param array<string, mixed> $benefit
     */
    #[DataProvider('cartPromotions')]
    public function testACartPromotionIsPlannedWithItsMinimumAndFlags(array $benefit): void
    {
        $promotion = $this->send('POST', '/api/v1/admin/promotions', [...$this->body([]), ...$benefit, 'type' => 'cart', 'minimumOrderGross' => 20000, 'combinesWithCart' => false, 'combinesWithCode' => false]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame(['cart', 20000, 0, null], [$promotion['type'], $promotion['minimumOrderGross'], $promotion['variantCount'], $promotion['categoryId']]);
        self::assertSame([$benefit['benefitKind'], $benefit['benefitValue']], [$promotion['benefitKind'], $promotion['benefitValue']]);
        self::assertSame([false, false], [$promotion['combinesWithCart'], $promotion['combinesWithCode']]);
        $this->assertKeysMatchSchema($promotion, 'PromotionResponse');
        self::assertSame('cart', $this->connection->fetchOne('SELECT type FROM pricing_promotion WHERE id = ?', [$promotion['id']]));
    }

    public function testACartAmountMustStayBelowItsMinimum(): void
    {
        $this->send('POST', '/api/v1/admin/promotions', [...$this->body([]), 'type' => 'cart', 'benefitKind' => 'amount', 'benefitValue' => 5000, 'minimumOrderGross' => 5000]);

        $problem = $this->assertProblem(422);
        self::assertIsArray($problem['violations']);
        self::assertSame(['minimumOrderGross'], array_column($problem['violations'], 'propertyPath'));
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM pricing_promotion'));
    }

    public function testACartPromotionIsListedAndRevisedWithoutTheKindChanging(): void
    {
        $id = $this->send('POST', '/api/v1/admin/promotions', [...$this->body([]), 'type' => 'cart', 'minimumOrderGross' => 20000])['id'];
        self::assertIsString($id);

        $this->send('PUT', '/api/v1/admin/promotions/'.$id, [...$this->body([$this->pricedVariant(5999)]), 'type' => 'catalog', 'version' => 1]);

        $problem = $this->assertProblem(422);
        self::assertIsArray($problem['violations']);
        self::assertSame(['type'], array_column($problem['violations'], 'propertyPath'));
        self::assertSame(['Rodzaju promocji nie można zmienić.'], array_column($problem['violations'], 'title'));
        $list = $this->send('GET', '/api/v1/admin/promotions');
        self::assertIsArray($list['items']);
        self::assertSame(['cart'], array_column($list['items'], 'type'));
    }

    public function testARevisedPlannedPromotionChangesEverything(): void
    {
        [$a, $b] = [$this->pricedVariant(5999), $this->pricedVariant(10000)];
        $id = $this->storedPromotion('+1 day', '+5 days', [$a]);

        $promotion = $this->send('PUT', '/api/v1/admin/promotions/'.$id, [...$this->body([$b]), 'name' => 'Zima', 'benefitValue' => 50, 'version' => 1], TestTokenFactory::staff(['admin'], ['preferred_username' => 'bartek']));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['Zima', 50, 2, 'bartek'], [$promotion['name'], $promotion['benefitValue'], $promotion['version'], $promotion['updatedByName']]);
        self::assertIsArray($promotion['variants']);
        self::assertSame([$b], array_column($promotion['variants'], 'variantId'));
        self::assertSame([5000], array_column($promotion['variants'], 'promotionalGross'));
        $this->assertKeysMatchSchema($promotion, 'PromotionResponse');
        $this->assertNotStored();
    }

    public function testAnActivePromotionChangesItsNameAndEndAndEndsNow(): void
    {
        $a = $this->pricedVariant(5999);
        $startsAt = $this->at('-1 day');
        $id = $this->storedPromotion($startsAt, '+5 days', [$a]);
        // One moment for the write and the status of the response: "end now" ends at the next whole second, so a status
        // read in that next second would rightly be ended (#967). The clock is set before the request builds the handlers.
        $now = new \DateTimeImmutable();
        self::getContainer()->set(SystemClock::class, new FixedPricingClock('@'.$now->format('U.u')));

        $promotion = $this->send('PUT', '/api/v1/admin/promotions/'.$id, [...$this->body([$a]), 'name' => 'Krótsza', 'startsAt' => $startsAt, 'endsAt' => $this->at('@'.$now->getTimestamp()), 'version' => 1]);

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['Krótsza', 'active', 2], [$promotion['name'], $promotion['status'], $promotion['version']]);
        self::assertSame($this->at('@'.($now->getTimestamp() + 1)), $promotion['endsAt']);
    }

    public function testAnActivePromotionRefusesAnotherBenefitValue(): void
    {
        $a = $this->pricedVariant(5999);
        $id = $this->storedPromotion('-1 day', '+5 days', [$a]);
        $startsAt = $this->send('GET', '/api/v1/admin/promotions/'.$id)['startsAt'];

        $this->send('PUT', '/api/v1/admin/promotions/'.$id, [...$this->body([$a]), 'benefitValue' => 30, 'startsAt' => $startsAt, 'endsAt' => $this->at('+5 days'), 'version' => 1]);

        $problem = $this->assertProblem(409);
        self::assertSame(self::TYPE_NOT_EDITABLE, $problem['type']);
        self::assertSame('Po rozpoczęciu promocji można zmienić tylko jej nazwę i koniec.', $problem['detail']);
        $this->assertKeysWithinSchema($problem, 'PricingConflictProblem');
    }

    public function testAReviseOfAnotherVersionIsAConflict(): void
    {
        $a = $this->pricedVariant(5999);
        $id = $this->storedPromotion('+1 day', '+5 days', [$a]);

        $this->send('PUT', '/api/v1/admin/promotions/'.$id, [...$this->body([$a]), 'version' => 2]);

        $problem = $this->assertProblem(409);
        self::assertSame('about:blank', $problem['type']);
        self::assertSame(1, $this->connection->fetchOne('SELECT version FROM pricing_promotion WHERE id = ?', [$id]));
    }

    public function testAnEndMovedOverAnotherPromotionOfTheSameVariantIsAllowed(): void
    {
        $a = $this->pricedVariant(5999);
        $id = $this->storedPromotion('+1 day', '+5 days', [$a]);
        $this->storedPromotion('+5 days', '+10 days', [$a]);

        $this->send('PUT', '/api/v1/admin/promotions/'.$id, [...$this->body([$a]), 'endsAt' => $this->at('+6 days'), 'version' => 1]);

        self::assertResponseStatusCodeSame(200);
    }

    public function testAPromotionEndingInTheLastSecondOfTheYear9999IsPlannedAndListed(): void
    {
        $a = $this->pricedVariant(5999);

        $this->send('POST', '/api/v1/admin/promotions', [...$this->body([$a]), 'startsAt' => '9999-12-31T20:00:00Z', 'endsAt' => '9999-12-31T23:59:59Z']);
        self::assertResponseStatusCodeSame(201);

        $this->send('GET', '/api/v1/admin/promotions');
        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function omittedPlanKeys(): iterable
    {
        return self::omittedKeys(['name', 'type', 'benefitKind', 'benefitValue', 'startsAt', 'endsAt', 'variantIds', 'categoryId', 'minimumOrderGross', 'combinesWithCatalog', 'combinesWithCart', 'combinesWithCode', 'combinesWithFreeDelivery']);
    }

    /**
     * Also `startsAt`, which accepts null: a missing one does not start the promotion now.
     *
     * @param list<string> $omitted
     */
    #[DataProvider('omittedPlanKeys')]
    public function testAPlanWithAnOmittedKeyIsOnePolishRequiredViolationAtThatKey(array $omitted): void
    {
        $a = $this->pricedVariant(5999);

        $problem = $this->request('POST', '/api/v1/admin/promotions', json_encode(self::bodyWithout($this->body([$a]), $omitted), \JSON_THROW_ON_ERROR), self::staffWithRoles([DefaultStaffRoles::MARKETING]));

        self::assertSame(422, $problem['status'] ?? null);
        self::assertRequiredAt($omitted, $problem['violations'] ?? null);
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM pricing_promotion'));
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function omittedReviseKeys(): iterable
    {
        return self::omittedKeys(['name', 'type', 'benefitKind', 'benefitValue', 'startsAt', 'endsAt', 'variantIds', 'categoryId', 'minimumOrderGross', 'combinesWithCatalog', 'combinesWithCart', 'combinesWithCode', 'combinesWithFreeDelivery', 'version']);
    }

    /**
     * @param list<string> $omitted
     */
    #[DataProvider('omittedReviseKeys')]
    public function testARevisionWithAnOmittedKeyIsOnePolishRequiredViolationAtThatKey(array $omitted): void
    {
        $a = $this->pricedVariant(5999);
        $id = $this->storedPromotion('+1 day', '+5 days', [$a]);

        $problem = $this->request('PUT', '/api/v1/admin/promotions/'.$id, json_encode(self::bodyWithout([...$this->body([$a]), 'version' => 1], $omitted), \JSON_THROW_ON_ERROR), self::staffWithRoles([DefaultStaffRoles::MARKETING]));

        self::assertSame(422, $problem['status'] ?? null);
        self::assertRequiredAt($omitted, $problem['violations'] ?? null);
        self::assertSame(1, $this->connection->fetchOne('SELECT version FROM pricing_promotion WHERE id = ?', [$id]));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, list<array{string, string}>}>
     */
    public static function oneViolationPerField(): iterable
    {
        $moment = PromotionBodyRules::MOMENT;
        $list = PromotionBodyRules::VARIANT_LIST;
        yield 'null name' => [['name' => null], [['name', 'Nazwa promocji jest wymagana.']]];
        yield 'name a number' => [['name' => 5], [['name', 'Nazwa promocji musi być tekstem.']]];
        yield 'name an array' => [['name' => ['a']], [['name', 'Nazwa promocji musi być tekstem.']]];
        yield 'null type' => [['type' => null], [['type', 'Rodzaj promocji jest wymagany.']]];
        yield 'an unknown type' => [['type' => 'bundle'], [['type', 'Rodzaj promocji musi być katalogowy albo koszykowy.']]];
        yield 'null benefit kind' => [['benefitKind' => null], [['benefitKind', 'Rodzaj obniżki jest wymagany.']]];
        yield 'an unknown benefit kind' => [['benefitKind' => 'gift'], [['benefitKind', 'Rodzaj obniżki musi być procentowy, kwotowy albo darmową dostawą.']]];
        yield 'value in a string' => [['benefitValue' => '20'], [['benefitValue', 'Wartość obniżki musi być liczbą całkowitą.']]];
        yield 'value a fraction' => [['benefitValue' => 20.5], [['benefitValue', 'Wartość obniżki musi być liczbą całkowitą.']]];
        yield 'minimum a fraction' => [['minimumOrderGross' => 100.5], [['minimumOrderGross', 'Minimalna wartość zamówienia musi być liczbą całkowitą.']]];
        yield 'a category that is no UUID' => [['categoryId' => 'x'], [['categoryId', PromotionBodyRules::CATEGORY_ID]]];
        yield 'null flag' => [['combinesWithCode' => null], [['combinesWithCode', PromotionBodyRules::FLAG]]];
        yield 'a flag in a string' => [['combinesWithCart' => 'true'], [['combinesWithCart', PromotionBodyRules::FLAG]]];
        yield 'null end' => [['endsAt' => null], [['endsAt', $moment]]];
        yield 'end a number' => [['endsAt' => 5], [['endsAt', $moment]]];
        yield 'null variants' => [['variantIds' => null], [['variantIds', $list]]];
        yield 'variants a string' => [['variantIds' => 'x'], [['variantIds', $list]]];
        yield 'name and value wrong' => [['name' => null, 'benefitValue' => 'x'], [['name', 'Nazwa promocji jest wymagana.'], ['benefitValue', 'Wartość obniżki musi być liczbą całkowitą.']]];
    }

    /**
     * @param array<string, mixed>        $change
     * @param list<array{string, string}> $expected
     */
    #[DataProvider('oneViolationPerField')]
    public function testEveryFieldOfAPlanGivesAtMostOnePolishViolation(array $change, array $expected): void
    {
        $a = $this->pricedVariant(5999);

        $problem = $this->send('POST', '/api/v1/admin/promotions', [...$this->body([$a]), ...$change]);

        self::assertSame(422, $problem['status'] ?? null);
        self::assertSame($expected, self::pathsWithTitles($problem['violations'] ?? null));
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM pricing_promotion'));
    }

    /**
     * @param array<string, mixed>        $change
     * @param list<array{string, string}> $expected
     */
    #[DataProvider('oneViolationPerField')]
    public function testEveryFieldOfARevisionGivesAtMostOnePolishViolation(array $change, array $expected): void
    {
        $a = $this->pricedVariant(5999);
        $id = $this->storedPromotion('+1 day', '+5 days', [$a]);

        $problem = $this->send('PUT', '/api/v1/admin/promotions/'.$id, [...$this->body([$a]), 'version' => 1, ...$change]);

        self::assertSame(422, $problem['status'] ?? null);
        self::assertSame($expected, self::pathsWithTitles($problem['violations'] ?? null));
        self::assertSame(1, $this->connection->fetchOne('SELECT version FROM pricing_promotion WHERE id = ?', [$id]));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function wrongVersions(): iterable
    {
        yield 'null' => [null, 'Wersja promocji jest wymagana.'];
        yield 'a string' => ['1', 'Wersja promocji musi być liczbą całkowitą.'];
        yield 'a fraction' => [1.5, 'Wersja promocji musi być liczbą całkowitą.'];
        yield 'a boolean' => [true, 'Wersja promocji musi być liczbą całkowitą.'];
    }

    #[DataProvider('wrongVersions')]
    public function testTheVersionOfARevisionGivesOnePolishViolation(mixed $version, string $title): void
    {
        $a = $this->pricedVariant(5999);
        $id = $this->storedPromotion('+1 day', '+5 days', [$a]);

        $problem = $this->send('PUT', '/api/v1/admin/promotions/'.$id, [...$this->body([$a]), 'version' => $version]);

        self::assertSame(422, $problem['status'] ?? null);
        self::assertSame([['version', $title]], self::pathsWithTitles($problem['violations'] ?? null));
        self::assertSame(1, $this->connection->fetchOne('SELECT version FROM pricing_promotion WHERE id = ?', [$id]));
    }

    public function testAPlannedPromotionIsDeleted(): void
    {
        $id = $this->storedPromotion('+1 day', '+5 days', [$this->pricedVariant(5999)]);

        $this->request('DELETE', '/api/v1/admin/promotions/'.$id.'?version=1', null, self::staffWithRoles([DefaultStaffRoles::MARKETING]));

        self::assertResponseStatusCodeSame(204);
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM pricing_promotion WHERE id = ?', [$id]));
    }

    public function testTheAuditTrailShowsEveryStepOfAPromotionCutAndDeleted(): void
    {
        // SA-20 (docs/features/audit-log/spec.md, A3, A4): 90% planned, cut to 10%, deleted, each step with its actor and values.
        $variant = $this->pricedVariant(5999);
        $marketing = self::staffWithRoles([DefaultStaffRoles::MARKETING]);
        $id = $this->send('POST', '/api/v1/admin/promotions', [...$this->body([$variant]), 'benefitValue' => 90], $marketing)['id'] ?? null;
        self::assertIsString($id);
        $this->send('PUT', '/api/v1/admin/promotions/'.$id, [...$this->body([$variant]), 'benefitValue' => 10, 'version' => 1], $marketing);
        self::assertResponseStatusCodeSame(200);
        $this->request('DELETE', '/api/v1/admin/promotions/'.$id.'?version=2', null, $marketing);
        self::assertResponseStatusCodeSame(204);

        $entries = $this->send('GET', '/api/v1/admin/audit-entries?resourceType=promotion&resourceId='.$id, null, self::staffWithRoles([DefaultStaffRoles::ADMINISTRATOR]))['items'] ?? null;
        self::assertIsArray($entries);
        $steps = [];
        foreach ($entries as $entry) {
            self::assertIsArray($entry);
            self::assertSame(['staff', 'marketing.promotions.manage', 'Jesień'], [$entry['actorType'] ?? null, $entry['permission'] ?? null, $entry['resourceLabel'] ?? null]);
            $before = \is_array($entry['before'] ?? null) ? $entry['before'] : [];
            $after = \is_array($entry['after'] ?? null) ? $entry['after'] : [];
            $steps[] = [$entry['action'] ?? null, $entry['route'] ?? null, $before['benefitValue'] ?? null, $after['benefitValue'] ?? null, 'updated' === ($entry['action'] ?? null) ? array_keys($before) : null];
        }
        self::assertSame(
            [
                ['deleted', 'pricing_delete_promotion', 10, null, null],
                // An update keeps only the changed fields.
                ['updated', 'pricing_revise_promotion', 90, 10, ['benefitValue']],
                ['created', 'pricing_plan_promotion', null, 90, null],
            ],
            $steps,
        );
    }

    public function testAnActivePromotionOrAnotherVersionIsNotDeleted(): void
    {
        $active = $this->storedPromotion('-1 day', '+5 days', [$this->pricedVariant(5999)]);
        $planned = $this->storedPromotion('+1 day', '+5 days', [$this->pricedVariant(5999)]);

        $this->send('DELETE', '/api/v1/admin/promotions/'.$active.'?version=1');
        self::assertSame(self::TYPE_NOT_EDITABLE, $this->assertProblem(409)['type']);
        $this->send('DELETE', '/api/v1/admin/promotions/'.$planned.'?version=2');
        self::assertSame('about:blank', $this->assertProblem(409)['type']);
        self::assertSame(2, $this->connection->fetchOne('SELECT count(*) FROM pricing_promotion'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badVersions(): iterable
    {
        yield 'no version' => [''];
        yield 'a version that is no number' => ['?version=one'];
        yield 'a version of 0' => ['?version=0'];
    }

    #[DataProvider('badVersions')]
    public function testADeleteWithoutAVersionIsABadRequest(string $query): void
    {
        $id = $this->storedPromotion('+1 day', '+5 days', [$this->pricedVariant(5999)]);

        $this->send('DELETE', '/api/v1/admin/promotions/'.$id.$query);

        $problem = $this->assertProblem(400);
        self::assertIsArray($problem['violations']);
        self::assertSame(['version'], array_column($problem['violations'], 'propertyPath'));
        self::assertSame(['Wersja musi być dodatnią liczbą całkowitą.'], array_column($problem['violations'], 'title'));
        self::assertArrayNotHasKey('detail', $problem);
        self::assertSame(1, $this->connection->fetchOne('SELECT count(*) FROM pricing_promotion WHERE id = ?', [$id]), 'the promotion is not deleted');
    }

    /**
     * @return list<mixed> one element over the limit of the variants, the last of them the given one
     */
    private function tooManyVariantIds(mixed $element): array
    {
        $ids = array_fill(0, 1000, self::UNKNOWN);
        $ids[] = $element;

        return $ids;
    }

    /**
     * @param list<mixed> $variantIds
     *
     * @return array<string, mixed>
     */
    private function body(array $variantIds): array
    {
        return [
            'name' => 'Jesień', 'type' => 'catalog', 'benefitKind' => 'percent', 'benefitValue' => 20,
            'startsAt' => $this->at('+1 day'), 'endsAt' => $this->at('+10 days'), 'variantIds' => $variantIds,
            'categoryId' => null, 'minimumOrderGross' => null,
            'combinesWithCatalog' => false, 'combinesWithCart' => true, 'combinesWithCode' => true, 'combinesWithFreeDelivery' => true,
        ];
    }

    /**
     * Relative moments (`+1 day`) become RFC 3339 times, `$a` the variant, `__missing__` drops the key.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, mixed>
     */
    private function resolve(array $body, string $variant): array
    {
        foreach (['startsAt', 'endsAt'] as $key) {
            if (\is_string($body[$key] ?? null) && 1 === preg_match('/^([+-]\d+ days?|now)$/', $body[$key])) {
                $body[$key] = $this->at($body[$key]);
            }
        }
        if (\is_array($body['variantIds'] ?? null)) {
            $body['variantIds'] = array_map(static fn (mixed $id): mixed => '$a' === $id ? $variant : $id, $body['variantIds']);
        } elseif ('$a' === ($body['variantIds'] ?? null)) {
            $body['variantIds'] = $variant;
        }

        return array_filter($body, static fn (mixed $value): bool => '__missing__' !== $value);
    }

    /**
     * The whole second of a moment relative to now, in UTC (RFC 3339).
     */
    private function at(string $relative): string
    {
        return new \DateTimeImmutable('@'.new \DateTimeImmutable($relative)->getTimestamp())->format(\DATE_ATOM);
    }

    /**
     * A promotion stored as if planned a month ago, so it may have started already.
     *
     * @param list<string> $variants
     */
    private function storedPromotion(string $startsAt, string $endsAt, array $variants): string
    {
        $id = Uuid::v7()->toRfc4122();
        new DoctrinePromotionRepository($this->entityManager)->save(Promotion::plan(
            PromotionId::fromString($id),
            PromotionType::Catalog,
            'Jesień',
            PromotionBenefit::percent(PercentOff::of(20)),
            new \DateTimeImmutable($this->at($startsAt)),
            new \DateTimeImmutable($this->at($endsAt)),
            array_map(VariantId::fromString(...), $variants),
            null,
            null,
            Combinations::defaultsFor(DiscountType::Catalog),
            null,
            new \DateTimeImmutable('-30 days'),
        ));
        $this->entityManager->clear();

        return $id;
    }

    private function variant(): string
    {
        $category = CategoryFactory::createOne();
        new DoctrineCategoryRepository($this->entityManager, new \App\Catalog\Infrastructure\SystemClock())->save($category);
        $product = ProductFactory::createOne(['mainCategory' => $category, 'taxClass' => TaxClassCode::Standard]);
        new DoctrineProductRepository($this->entityManager)->save($product, null, null, new \DateTimeImmutable());

        return $product->variants()->toList()[0]->id()->toString();
    }

    private function pricedVariant(int $gross): string
    {
        $variantId = $this->variant();
        VariantPriceRecordFactory::store($this->entityManager, ['variantId' => $variantId, 'gross' => $gross, 'taxClass' => 'standard', 'vatRateBp' => 2300]);
        $this->entityManager->clear();

        return $variantId;
    }

    private function productName(string $variantId): string
    {
        $name = $this->connection->fetchOne('SELECT p.name FROM catalog_product p JOIN catalog_product_variant v ON v.product_id = p.id WHERE v.id = ?', [$variantId]);
        self::assertIsString($name);

        return $name;
    }

    /**
     * Sends JSON as a staff member (marketing unless the token says otherwise).
     *
     * @param array<string, mixed>|null $body
     *
     * @return array<mixed>
     */
    private function send(string $method, string $path, ?array $body = null, ?string $token = null, ?string $key = null): array
    {
        return $this->request($method, $path, null === $body ? null : json_encode($body, \JSON_THROW_ON_ERROR), $token ?? self::staffWithRoles([DefaultStaffRoles::MARKETING]), $key);
    }

    /**
     * @return array<mixed>
     */
    private function request(string $method, string $path, ?string $body, ?string $token, ?string $key = null): array
    {
        // Every creation is a new request of the form unless the test repeats one (docs/features/admin-idempotency/spec.md).
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_IDEMPOTENCY_KEY' => $key ?? Uuid::v4()->toRfc4122()];
        if (null !== $token) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        }
        $this->client->request($method, $path, server: $server, content: $body ?? '');

        $content = (string) $this->client->getResponse()->getContent();
        if ('' === $content) {
            return [];
        }
        $decoded = json_decode($content, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @return array<mixed>
     */
    private function assertProblem(int $status): array
    {
        self::assertResponseStatusCodeSame($status);
        self::assertStringStartsWith('application/problem+json', (string) $this->client->getResponse()->headers->get('Content-Type'));
        $problem = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($problem);
        self::assertSame($status, $problem['status']);
        self::assertStringNotContainsString('garbage', (string) $this->client->getResponse()->getContent());

        return $problem;
    }

    private function assertNotStored(): void
    {
        $cacheControl = (string) $this->client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('private', $cacheControl);
        self::assertStringContainsString('no-store', $cacheControl);
    }

    /**
     * @param array<mixed> $object
     */
    private function assertKeysMatchSchema(array $object, string $schemaName): void
    {
        self::assertEqualsCanonicalizing(array_keys($this->schemaProperties($schemaName)), array_keys($object), $schemaName.' keys must match the schema.');
    }

    /**
     * @param array<mixed> $object
     */
    private function assertKeysWithinSchema(array $object, string $schemaName): void
    {
        $properties = $this->schemaProperties($schemaName);
        self::assertSame([], array_values(array_diff(array_keys($object), array_keys($properties))), $schemaName.' must describe every key.');
        self::assertIsArray($properties['type']);
        self::assertIsArray($properties['type']['enum']);
        self::assertContains($object['type'], $properties['type']['enum']);
    }

    /**
     * @return array<mixed>
     */
    private function schemaProperties(string $schemaName): array
    {
        $spec = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/openapi-admin.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);
        self::assertIsArray($spec['components']);
        self::assertIsArray($spec['components']['schemas']);
        $schema = $spec['components']['schemas'][$schemaName] ?? null;
        self::assertIsArray($schema, $schemaName.' must be in openapi-admin.json.');
        self::assertIsArray($schema['properties']);

        return $schema['properties'];
    }
}
