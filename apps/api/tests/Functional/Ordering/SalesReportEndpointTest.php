<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Support\Security\GrantsStaffAccess;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * GET /api/v1/admin/reports/sales (docs/features/sales-reports/spec.md) on the sales read models written here, on
 * shop_test rolled back after each test: administrators only, both days required, the sums of both periods with their
 * change, the series by the step of the range and the rankings by the current names and primary categories.
 */
final class SalesReportEndpointTest extends WebTestCase
{
    use Factories;
    use GrantsStaffAccess;

    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->connection->executeStatement('DELETE FROM ordering_sales_hour');
        $this->connection->executeStatement('DELETE FROM ordering_sales_product_day');
    }

    public function testWithoutATokenIs401AndForEveryRoleButAnAdministrator403(): void
    {
        $this->client->request('GET', '/api/v1/admin/reports/sales?from=2031-05-04&to=2031-05-05');
        self::assertResponseStatusCodeSame(401);

        $this->client->request('GET', '/api/v1/admin/reports/sales?from=2031-05-04&to=2031-05-05', server: self::bearer([DefaultStaffRoles::CUSTOMER_SERVICE, DefaultStaffRoles::WAREHOUSE, DefaultStaffRoles::MARKETING]));
        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function badQueries(): iterable
    {
        yield 'no days' => ['', 'from', 'Podaj datę.'];
        yield 'no end' => ['from=2031-05-04', 'to', 'Podaj datę.'];
        yield 'not a day' => ['from=2031-02-30&to=2031-03-01', 'from', 'Podaj datę w formacie RRRR-MM-DD, od 2000 do 2999 roku.'];
        yield 'a list' => ['from[]=2031-05-04&to=2031-05-05', 'from', 'Podaj datę w formacie RRRR-MM-DD, od 2000 do 2999 roku.'];
        yield 'inverted' => ['from=2031-05-05&to=2031-05-04', 'to', 'Data „Do” nie może być wcześniejsza niż data „Od”.'];
        yield 'over 3660 days' => ['from=2021-01-01&to=2031-01-09', 'to', 'Zakres raportu może mieć najwyżej 3660 dni.'];
    }

    #[DataProvider('badQueries')]
    public function testABadRangeIs400WithTheViolation(string $query, string $field, string $message): void
    {
        $this->client->request('GET', '/api/v1/admin/reports/sales?'.$query, server: self::bearer([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertResponseStatusCodeSame(400);
        $violations = $this->json()['violations'];
        self::assertIsArray($violations);
        self::assertContains(['propertyPath' => $field, 'title' => $message], array_map(static fn (mixed $violation): array => \is_array($violation) ? ['propertyPath' => $violation['propertyPath'] ?? null, 'title' => $violation['title'] ?? null] : [], $violations));
    }

    public function testTheReportSumsBothPeriodsAndBucketsThemByTheHour(): void
    {
        // 4–5 May 2031 by hours (48), compared with 2–3 May. 10:00 UTC is 12:00 in Warsaw: bucket 12.
        $this->hour('2031-05-04 10:00:00', 1, orders: 3, quantity: 4, net: 3_000, gross: 3_690, refundNet: 100, refundGross: 123);
        $this->hour('2031-05-04 10:00:00', 2, orders: 1, quantity: 1, net: 1_000, gross: 1_230);
        // A refund alone, in the last hour of the range (23:00 in Warsaw).
        $this->hour('2031-05-05 21:00:00', 3, orders: 0, quantity: 0, net: 0, gross: 0, refundNet: 1_000, refundGross: 1_230);
        $this->hour('2031-05-02 10:00:00', 1, orders: 2, quantity: 2, net: 2_000, gross: 2_460);
        // Outside both periods.
        $this->hour('2031-05-01 21:00:00', 1, orders: 9, quantity: 9, net: 9, gross: 9);
        $this->hour('2031-05-05 22:00:00', 1, orders: 9, quantity: 9, net: 9, gross: 9);

        $report = $this->report('2031-05-04', '2031-05-05');

        self::assertSame(['2031-05-04', '2031-05-05', '2031-05-02', '2031-05-03', 'hour', 'PLN'], [$report['from'], $report['to'], $report['previousFrom'], $report['previousTo'], $report['granularity'], $report['currency']]);
        self::assertSame(['orderCount' => 4, 'quantity' => 5, 'net' => 4_000, 'gross' => 4_920, 'averageOrderGross' => 1_230, 'refundNet' => 1_100, 'refundGross' => 1_353, 'netAfterRefunds' => 2_900, 'grossAfterRefunds' => 3_567], $report['current']);
        self::assertSame(['orderCount' => 2, 'quantity' => 2, 'net' => 2_000, 'gross' => 2_460, 'averageOrderGross' => 1_230, 'refundNet' => 0, 'refundGross' => 0, 'netAfterRefunds' => 2_000, 'grossAfterRefunds' => 2_460], $report['previous']);
        self::assertSame(['orderCount' => 10_000, 'quantity' => 15_000, 'net' => 10_000, 'gross' => 10_000, 'averageOrderGross' => 0, 'refundNet' => null, 'refundGross' => null, 'netAfterRefunds' => 4_500, 'grossAfterRefunds' => 4_500], $report['change']);

        $series = $report['series'];
        self::assertIsArray($series);
        self::assertCount(48, $series);
        self::assertSame(['start' => '2031-05-04T10:00:00+00:00', 'previousStart' => '2031-05-02T10:00:00+00:00', 'current' => ['gross' => 4_920, 'net' => 4_000, 'orderCount' => 4, 'quantity' => 5], 'previous' => ['gross' => 2_460, 'net' => 2_000, 'orderCount' => 2, 'quantity' => 2]], $series[12]);
        self::assertSame(['gross' => 0, 'net' => 0, 'orderCount' => 0, 'quantity' => 0], self::map($series[47])['current'], 'a refund is not a sale');
        self::assertSame('2031-05-03T22:00:00+00:00', self::map($series[0])['start']);
    }

    public function testTheSeriesKeepsTheBucketsOfTheLongerPeriod(): void
    {
        // 27 October 2031 has 24 hours, the day before, when the clock goes back, 25: its last hour (23:00 in Warsaw,
        // 22:00 UTC) has no hour of the current day beside it.
        $this->hour('2031-10-26 22:00:00', 1, orders: 1, quantity: 1, net: 1_000, gross: 1_230);

        $series = $this->report('2031-10-27', '2031-10-27')['series'];

        self::assertIsArray($series);
        self::assertCount(25, $series);
        self::assertSame('2031-10-27T22:00:00+00:00', self::map($series[23])['start']);
        self::assertSame(['start' => null, 'previousStart' => '2031-10-26T22:00:00+00:00', 'current' => null, 'previous' => ['gross' => 1_230, 'net' => 1_000, 'orderCount' => 1, 'quantity' => 1]], $series[24]);
    }

    public function testTheRankingsUseTheCurrentNamesAndPrimaryCategories(): void
    {
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $categories = new DoctrineCategoryRepository($entityManager, new SystemClock());
        $products = new DoctrineProductRepository($entityManager);
        $mugs = CategoryFactory::createOne(['name' => 'Kubki']);
        $cups = CategoryFactory::createOne(['name' => 'Filiżanki']);
        $categories->save($mugs);
        $categories->save($cups);
        $mug = ProductFactory::createOne(['name' => 'Kubek', 'mainCategory' => $mugs]);
        $bigMug = ProductFactory::createOne(['name' => 'Kubek duży', 'mainCategory' => $mugs]);
        $cup = ProductFactory::createOne(['name' => 'Filiżanka', 'mainCategory' => $cups]);
        foreach ([$mug, $bigMug, $cup] as $product) {
            $products->save($product, null, null, new \DateTimeImmutable());
        }
        $gone = Uuid::v7()->toRfc4122();
        $this->productDay('2031-05-04', $mug->id()->toString(), quantity: 10, gross: 1_000);
        $this->productDay('2031-05-05', $mug->id()->toString(), quantity: 1, gross: 100);
        $this->productDay('2031-05-04', $bigMug->id()->toString(), quantity: 2, gross: 3_000);
        $this->productDay('2031-05-04', $cup->id()->toString(), quantity: 3, gross: 2_000);
        $this->productDay('2031-05-05', $gone, quantity: 1, gross: 50);
        // Outside the range.
        $this->productDay('2031-05-06', $cup->id()->toString(), quantity: 100, gross: 100_000);

        $ranking = array_map(self::map(...), self::map($this->report('2031-05-04', '2031-05-05')['ranking']));

        self::assertSame(['Kubek duży', 'Filiżanka', 'Kubek', null], array_column($ranking['productsByGross'], 'name'));
        self::assertSame([$mug->id()->toString(), $cup->id()->toString(), $bigMug->id()->toString(), $gone], array_column($ranking['productsByQuantity'], 'id'));
        self::assertSame(['id' => $mug->id()->toString(), 'name' => 'Kubek', 'quantity' => 11, 'net' => 1_100, 'gross' => 1_100], $ranking['productsByQuantity'][0]);
        self::assertSame([['Kubki', 13, 4_100], ['Filiżanki', 3, 2_000]], array_map(static fn (mixed $item): array => [self::map($item)['name'], self::map($item)['quantity'], self::map($item)['gross']], \array_slice($ranking['categoriesByGross'], 0, 2)));
        self::assertSame(['Kubki', 'Filiżanki'], array_column($ranking['categoriesByQuantity'], 'name'), 'a product no longer in the catalog has no category');
    }

    public function testTheReportMatchesTheSchemaOfTheExportedSpecification(): void
    {
        $report = $this->report('2031-05-04', '2031-05-05');

        $spec = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/openapi-admin.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);
        $schemas = self::map(self::map($spec['components'] ?? null)['schemas'] ?? null);
        foreach (['SalesReportResponse' => $report, 'SalesReportTotalsResponse' => $report['current'], 'SalesReportChangeResponse' => $report['change'], 'SalesRankingResponse' => $report['ranking'], 'SalesReportPointResponse' => self::map($report['series'])[0]] as $schema => $value) {
            $properties = self::map(self::map($schemas[$schema] ?? null)['properties'] ?? null);
            self::assertEqualsCanonicalizing(array_keys($properties), array_keys(self::map($value)), $schema);
        }
    }

    /**
     * @return array<mixed>
     */
    private static function map(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    private function hour(string $utc, int $shard, int $orders, int $quantity, int $net, int $gross, int $refundNet = 0, int $refundGross = 0): void
    {
        $this->connection->executeStatement(
            'INSERT INTO ordering_sales_hour (hour_start, shard, order_count, quantity, net, gross, refund_net, refund_gross) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$utc.'+00', $shard, $orders, $quantity, $net, $gross, $refundNet, $refundGross],
        );
    }

    private function productDay(string $day, string $productId, int $quantity, int $gross): void
    {
        $this->connection->executeStatement(
            'INSERT INTO ordering_sales_product_day (day, product_id, quantity, net, gross) VALUES (?, ?, ?, ?, ?)',
            [$day, $productId, $quantity, $gross, $gross],
        );
    }

    /**
     * @param list<string> $roles
     *
     * @return array<string, string>
     */
    private static function bearer(array $roles): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer '.self::staffWithRoles($roles)];
    }

    /**
     * @return array<string, mixed>
     */
    private function report(string $from, string $to): array
    {
        $this->client->request('GET', \sprintf('/api/v1/admin/reports/sales?from=%s&to=%s', $from, $to), server: self::bearer([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');

        return $this->json();
    }

    /**
     * @return array<string, mixed>
     */
    private function json(): array
    {
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }
}
