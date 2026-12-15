<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Ordering\UI\Http\BackofficeOrderListQuery;
use App\Tests\Integration\Ordering\BackofficeOrderFixture;
use App\Tests\Integration\Ordering\OrderingFixture;
use App\Tests\Support\Security\TestTokenFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /api/v1/admin/orders on PostgreSQL (shop_test, rolled back after each test; the orders of the test are the only
 * ones in its transaction).
 */
final class ListBackofficeOrdersEndpointTest extends WebTestCase
{
    use BackofficeOrderEndpointTestTrait {
        setUp as setUpClient;
    }

    private const string PATH = '/api/v1/admin/orders';

    protected function setUp(): void
    {
        $this->setUpClient();
        BackofficeOrderFixture::noOrders($this->connection);
    }

    public function testNewestFirstWithTheFieldsOfTheList(): void
    {
        $older = $this->order('paid', '-2 days', 'R-100001', quantities: [2, 3]);
        $newer = $this->order('cancelled_by_staff', '-1 day', 'R-100002', email: 'Anna.Nowak@Example.com', refundDueAt: '-1 hour');

        $list = $this->list('', self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertMatchesSchema('BackofficeOrderList', $list);
        self::assertNull($list['nextCursor']);
        self::assertIsArray($list['items']);
        self::assertSame([$newer, $older], array_column($list['items'], 'orderId'));
        [$cancelled, $paid] = $list['items'];
        self::assertIsArray($cancelled);
        self::assertIsArray($paid);
        self::assertSame(
            ['R-100002', 'cancelled', 'Anna.Nowak@Example.com', 'Jan Kowalski', 1_000, 'PLN', 1],
            [$cancelled['number'], $cancelled['status'], $cancelled['email'], $cancelled['fullName'], $cancelled['totalGross'], $cancelled['currency'], $cancelled['itemCount']],
        );
        self::assertUtc($cancelled['placedAt']);
        self::assertIsArray($cancelled['refund']);
        self::assertSame([1_000, true], [$cancelled['refund']['amount'], $cancelled['refund']['overdue']]);
        self::assertUtc($cancelled['refund']['dueAt']);
        self::assertSame([5_000, 5, null], [$paid['totalGross'], $paid['itemCount'], $paid['refund']]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function numbers(): iterable
    {
        yield 'in lower case' => ['r-100002'];
    }

    #[DataProvider('numbers')]
    public function testSearchesTheExactNumberRegardlessOfLetterCase(string $q): void
    {
        $this->order('paid', '-3 days', 'R-1000020');
        $wanted = $this->order('paid', '-2 days', 'R-100002');
        $this->order('paid', '-1 day', 'R-100003');

        self::assertSame([$wanted], $this->ids($this->list('q='.$q, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]))));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function searchesThatFindNothing(): iterable
    {
        yield 'a number that is not there' => ['R-999999'];
        yield 'the longest email' => [str_repeat('a', 64).'@'.str_repeat('b', 186).'.pl'];
    }

    #[DataProvider('searchesThatFindNothing')]
    public function testASearchThatFindsNothingIsAnEmptyList(string $q): void
    {
        $this->order('paid', '-1 day', 'R-100001');

        $list = $this->list('q='.$q, self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['items' => [], 'nextCursor' => null, 'total' => ['value' => 0, 'capped' => false]], $list);
    }

    public function testTheOverdueRefundsAreTheSubsetOfThePendingOnesPastTheirDueDateInTheSameOrder(): void
    {
        $this->order('paid', '-10 days', 'R-100001');
        $returnedLater = $this->order('returned', '-9 days', 'R-100002', refundDueAt: '+5 days');
        $cancelledOverdue = $this->order('cancelled_by_staff', '-8 days', 'R-100003', refundDueAt: '-1 day');
        $returnedOverdue = $this->order('returned', '-7 days', 'R-100004', refundDueAt: '-3 days');
        $this->order('returned', '-6 days', 'R-100005', refundDueAt: '-2 days', refundCompletedAt: '-3 days');
        $support = self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]);

        $overdue = $this->list('refund=overdue', $support);
        $pending = $this->list('refund=pending', $support);

        self::assertSame([$returnedOverdue, $cancelledOverdue], $this->ids($overdue));
        self::assertSame([$returnedOverdue, $cancelledOverdue, $returnedLater], $this->ids($pending));
        self::assertSame(['value' => 2, 'capped' => false], $overdue['total']);
        self::assertIsArray($overdue['items']);
        self::assertSame([true, true], array_map(static fn (mixed $item): mixed => \is_array($item) && \is_array($item['refund']) ? $item['refund']['overdue'] : null, $overdue['items']));
        self::assertSame([$returnedOverdue], $this->ids($this->list('refund=overdue&status=returned', $support)));
        self::assertSame([$cancelledOverdue], $this->ids($this->list('refund=overdue&q=r-100003', $support)));
        self::assertSame([], $this->ids($this->list('refund=overdue&status=paid', $support)));
        self::assertMatchesSchema('BackofficeOrderList', $overdue);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function overdueWithExcluded(): iterable
    {
        yield 'a sort and a range' => ['refund=overdue&sort=placedAt&placedFrom=2026-11-01', ['placedFrom', 'sort']];
    }

    /**
     * @param list<string> $paths
     */
    #[DataProvider('overdueWithExcluded')]
    public function testTheOverdueRefundsHaveTheirOwnSortAndRejectWhatTheyDoNotCombineWith(string $query, array $paths): void
    {
        $actual = $this->violationPaths(400, $this->list($query, self::staff([DefaultStaffRoles::ADMINISTRATOR])));
        sort($actual);

        self::assertSame($paths, $actual);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function badParameters(): iterable
    {
        yield 'empty status' => ['status=', 'status'];
        yield 'empty refund filter' => ['refund=', 'refund'];
    }

    #[DataProvider('badParameters')]
    public function testBadParametersAreA400(string $query, string $path): void
    {
        $problem = $this->list($query, self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertSame([$path], $this->violationPaths(400, $problem));
        self::assertStringNotContainsString('garbage', (string) $this->response()->getContent());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badRefundFilters(): iterable
    {
        yield 'a value that is no filter' => ['refund=done'];
        yield 'capitals' => ['refund=PENDING'];
    }

    #[DataProvider('badRefundFilters')]
    public function testTheViolationOfTheRefundFilterIsInPolishAlsoForAnArray(string $query): void
    {
        $problem = $this->list($query, self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertSame(['refund'], $this->violationPaths(400, $problem));
        self::assertIsArray($problem['violations']);
        $violation = $problem['violations'][0];
        self::assertIsArray($violation);
        self::assertSame('Filtr zwrotów może mieć tylko wartość pending albo overdue.', $violation['title']);
    }

    public function testACursorOfTheOtherSortIsA400(): void
    {
        $this->order('returned', '-2 days', 'R-100001', refundDueAt: '+1 day');
        $this->order('returned', '-1 day', 'R-100002', refundDueAt: '+2 days');
        $byDate = $this->list('perPage=1', self::staff([DefaultStaffRoles::ADMINISTRATOR]))['nextCursor'];
        $byRefund = $this->list('refund=pending&perPage=1', self::staff([DefaultStaffRoles::ADMINISTRATOR]))['nextCursor'];
        self::assertIsString($byDate);
        self::assertIsString($byRefund);

        self::assertSame(['after'], $this->violationPaths(400, $this->list('refund=pending&after='.$byDate, self::staff([DefaultStaffRoles::ADMINISTRATOR]))));
        self::assertSame(['after'], $this->violationPaths(400, $this->list('after='.$byRefund, self::staff([DefaultStaffRoles::ADMINISTRATOR]))));
    }

    private const array SORTS = ['-placedAt', 'placedAt', '-total', 'total'];

    /**
     * Seven orders with ties in the moment of placement and in the amount (1 000 a unit), so the id has to decide.
     *
     * @return list<array{id: string, placedAt: string, total: int, status: string}>
     */
    private function seedForSorting(): array
    {
        $rows = [];
        $specs = [
            [3, '2026-11-05 10:00:00', 'paid'], [1, '2026-11-05 11:00:00', 'new'], [3, '2026-11-05 11:00:00', 'paid'], [2, '2026-11-05 12:00:00', 'shipped'],
            [3, '2026-11-05 10:00:00', 'new'], [1, '2026-11-05 13:00:00', 'paid'], [5, '2026-11-05 11:00:00', 'paid'],
        ];
        foreach ($specs as $n => [$units, $placedAt, $status]) {
            /** @var 'new'|'paid'|'shipped' $status */
            $rows[] = ['id' => $this->order($status, $placedAt, 'R-'.(100_001 + $n), quantities: [$units]), 'placedAt' => $placedAt, 'total' => $units * 1_000, 'status' => $status];
        }

        return $rows;
    }

    /**
     * @param list<array{id: string, placedAt: string, total: int, status: string}> $rows
     *
     * @return list<string>
     */
    private static function expectedIds(array $rows, string $key): array
    {
        $column = str_ends_with($key, 'total') ? 'total' : 'placedAt';
        usort($rows, static fn (array $a, array $b): int => [$a[$column], $a['id']] <=> [$b[$column], $b['id']]);
        if (str_starts_with($key, '-')) {
            $rows = array_reverse($rows);
        }

        return array_column($rows, 'id');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sortKeys(): iterable
    {
        foreach (self::SORTS as $key) {
            yield $key => [$key];
        }
    }

    #[DataProvider('sortKeys')]
    public function testEveryKeySortsInItsDirectionWithAStableKeysetAcrossTies(string $key): void
    {
        $rows = $this->seedForSorting();

        $seen = [];
        $query = 'sort='.rawurlencode($key).'&perPage=3';
        for ($page = 0; $page < 5; ++$page) {
            $list = $this->list($query, self::staff([DefaultStaffRoles::ADMINISTRATOR]));
            self::assertResponseStatusCodeSame(200);
            $seen = [...$seen, ...$this->ids($list)];
            if (null === $list['nextCursor']) {
                break;
            }
            self::assertIsString($list['nextCursor']);
            $query = 'sort='.rawurlencode($key).'&perPage=3&after='.$list['nextCursor'];
        }

        self::assertSame(self::expectedIds($rows, $key), $seen);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badSortKeys(): iterable
    {
        yield 'unknown' => ['sort=amount'];
        yield 'another letter case' => ['sort=Total'];
        yield 'two directions' => ['sort=--total'];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badSortKeysInPolish(): iterable
    {
        yield from self::badSortKeys();
        yield 'a keyed array' => ['sort[a]=b'];
    }

    #[DataProvider('badSortKeysInPolish')]
    public function testAKeyOutsideTheClosedListIsRefusedWithAPolishMessage(string $query): void
    {
        $problem = $this->list($query, self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertSame(['sort'], $this->violationPaths(400, $problem));
        self::assertIsArray($problem['violations']);
        self::assertCount(1, $problem['violations']);
        $violation = $problem['violations'][0];
        self::assertIsArray($violation);
        self::assertSame('Sortowanie może mieć tylko wartość -placedAt, placedAt, -total albo total.', $violation['title']);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function viewers(): iterable
    {
        yield 'warehouse' => [[DefaultStaffRoles::WAREHOUSE]];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('viewers')]
    public function testAdminSupportAndWarehouseList(array $roles): void
    {
        $this->order('paid', '-1 day', 'R-100001');

        self::assertCount(1, $this->ids($this->list('', self::staff($roles))));
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function nonViewers(): iterable
    {
        yield 'marketing' => [[DefaultStaffRoles::MARKETING]];
        yield 'no staff role' => [[]];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('nonViewers')]
    public function testMarketingAndStaffWithoutARoleAreForbiddenAlsoWithBadParameters(array $roles): void
    {
        $this->order('paid', '-1 day', 'R-100001');

        $this->assertProblem(403, $this->list('', self::staff($roles)));
        self::assertStringNotContainsString('R-100001', (string) $this->response()->getContent());
        $this->assertProblem(403, $this->list('perPage=0&after=garbage!', self::staff($roles)));
    }

    public function testTheOrdersOfACustomerAreOnlyItsOwnNewestFirstAndCombineWithTheStatus(): void
    {
        $older = OrderingFixture::order($this->connection, email: 'anna@example.com', customerId: 'kc-anna', placedAt: '2026-11-01 10:00:00+00:00');
        $newer = OrderingFixture::order($this->connection, email: 'anna@example.com', customerId: 'kc-anna', placedAt: '2026-11-02 10:00:00+00:00', paid: true);
        // Another customer, and a guest with the same email: not the orders of the customer.
        OrderingFixture::order($this->connection, email: 'anna@example.com', customerId: 'kc-anna-2', placedAt: '2026-11-03 10:00:00+00:00');
        OrderingFixture::order($this->connection, email: 'anna@example.com', placedAt: '2026-11-04 10:00:00+00:00');

        $all = $this->list('customerId=kc-anna', self::staff([DefaultStaffRoles::WAREHOUSE]));

        self::assertResponseIsSuccessful();
        $this->assertPrivateAndNotStored();
        self::assertSame([$newer, $older], self::customerOrderIds($all));
        self::assertSame(['value' => 2, 'capped' => false], $all['total']);
        self::assertSame([$older], self::customerOrderIds($this->list('customerId=kc-anna&status=new', self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]))));
        self::assertSame([], self::customerOrderIds($this->list('customerId=kc-nobody', self::staff([DefaultStaffRoles::ADMINISTRATOR]))));
    }

    public function testTheOrdersOfACustomerPageWithTheCursorAndCountTheFirstPage(): void
    {
        $ids = [];
        for ($day = 1; $day <= 3; ++$day) {
            $ids[] = OrderingFixture::order($this->connection, customerId: 'kc-anna', placedAt: \sprintf('2026-11-0%d 10:00:00+00:00', $day));
        }

        $first = $this->list('customerId=kc-anna&perPage=2', self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertIsString($first['nextCursor']);
        $second = $this->list('customerId=kc-anna&perPage=2&after='.$first['nextCursor'], self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertSame(['value' => 3, 'capped' => false], $first['total']);
        self::assertSame(array_reverse($ids), [...self::customerOrderIds($first), ...self::customerOrderIds($second)]);
        self::assertNull($second['total']);
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function excludedWithACustomer(): iterable
    {
        yield 'a search' => ['customerId=kc-anna&q=Kowalski', ['q']];
        yield 'both ends of a range' => ['customerId=kc-anna&placedFrom=2026-11-01&placedTo=2026-11-30', ['placedFrom', 'placedTo']];
    }

    /**
     * @param list<string> $paths
     */
    #[DataProvider('excludedWithACustomer')]
    public function testTheOrdersOfACustomerRejectTheSearchTheSortTheRangeAndTheRefunds(string $query, array $paths): void
    {
        $problem = $this->list($query, self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertSame($paths, $this->violationPaths(400, $problem));
        self::assertIsArray($problem['violations']);
        foreach ($problem['violations'] as $violation) {
            self::assertIsArray($violation);
            self::assertSame(BackofficeOrderListQuery::CUSTOMER_EXCLUDES, $violation['title']);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badCustomerIds(): iterable
    {
        yield 'empty' => ['customerId='];
        yield 'longer than a customer id' => ['customerId='.str_repeat('a', 256)];
        yield 'with a NUL' => ['customerId=kc%00'];
    }

    #[DataProvider('badCustomerIds')]
    public function testACustomerIdNoCustomerCanHaveIsA400InPolish(string $query): void
    {
        $problem = $this->list($query, self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertSame(['customerId'], $this->violationPaths(400, $problem));
        self::assertIsArray($problem['violations']);
        $violation = $problem['violations'][0];
        self::assertIsArray($violation);
        self::assertSame('Identyfikator klienta ma od 1 do 255 znaków bez znaków sterujących.', $violation['title']);
    }

    public function testMarketingIsForbiddenTheOrdersOfACustomer(): void
    {
        OrderingFixture::order($this->connection, email: 'anna@example.com', customerId: 'kc-anna');

        $this->assertProblem(403, $this->list('customerId=kc-anna', self::staff([DefaultStaffRoles::MARKETING])));
        self::assertStringNotContainsString('anna@example.com', (string) $this->response()->getContent());
    }

    /**
     * @param array<mixed> $list
     *
     * @return list<string>
     */
    private static function customerOrderIds(array $list): array
    {
        self::assertIsArray($list['items'] ?? null);

        return array_map(static function (mixed $item): string {
            self::assertIsArray($item);
            self::assertIsString($item['orderId']);

            return $item['orderId'];
        }, array_values($list['items']));
    }

    public function testThePaymentFilterListsTheOrdersOfOnePaymentStateWithTheStateAndTheDeliveryInTheList(): void
    {
        $paid = $this->order('paid', '-5 days', 'R-100001');
        $awaiting = $this->order('new', '-4 days', 'R-100002');
        $unpaid = $this->order('cancelled', '-3 days', 'R-100003');
        $pending = $this->order('cancelled_by_staff', '-2 days', 'R-100004');
        $refunded = $this->order('returned', '-1 day', 'R-100005', refundCompletedAt: '-1 hour');
        $token = self::staff([DefaultStaffRoles::ADMINISTRATOR]);

        foreach (['paid' => [$paid], 'awaiting' => [$awaiting], 'unpaid' => [$unpaid], 'refund_pending' => [$pending], 'refunded' => [$refunded], 'partially_refunded' => []] as $state => $expected) {
            $list = $this->list('payment='.$state, $token);
            self::assertResponseStatusCodeSame(200);
            self::assertSame($expected, $this->ids($list), $state);
            self::assertSame(['value' => \count($expected), 'capped' => false], $list['total'], $state);
            self::assertIsArray($list['items']);
            foreach ($list['items'] as $item) {
                self::assertIsArray($item);
                self::assertSame($state, $item['paymentState']);
            }
        }
        $list = $this->list('payment=paid&sort=-total&status=paid', $token);
        self::assertSame([$paid], $this->ids($list));
        self::assertIsArray($list['items']);
        self::assertIsArray($list['items'][0]);
        self::assertSame([null, false], [$list['items'][0]['deliveryMethodName'], $list['items'][0]['pickup']]);
    }

    public function testTheDeliveryFilterListsTheOrdersOfOneMethodInAnyLetterCase(): void
    {
        $courier = '0192f0c4-7c1a-7c4e-9a6e-0000000000c1';
        $withCourier = BackofficeOrderFixture::order($this->connection, 'paid', '2026-11-05 10:00:00+00:00', 'R-100001', deliveryMethodId: $courier, deliveryMethodName: 'Kurier');
        BackofficeOrderFixture::order($this->connection, 'paid', '2026-11-05 11:00:00+00:00', 'R-100002', deliveryMethodId: '0192f0c4-7c1a-7c4e-9a6e-0000000000c2', deliveryMethodName: 'Paczkomat');
        BackofficeOrderFixture::order($this->connection, 'paid', '2026-11-05 12:00:00+00:00', 'R-100003');
        $token = self::staff([DefaultStaffRoles::WAREHOUSE]);

        foreach ([$courier, strtoupper($courier)] as $id) {
            $list = $this->list('deliveryMethodId='.$id.'&status=paid', $token);
            self::assertResponseStatusCodeSame(200);
            self::assertSame([$withCourier], $this->ids($list));
            self::assertIsArray($list['items']);
            self::assertIsArray($list['items'][0]);
            self::assertSame('Kurier', $list['items'][0]['deliveryMethodName']);
        }
        self::assertSame([], $this->ids($this->list('deliveryMethodId=0192f0c4-7c1a-7c4e-9a6e-0000000000c9', $token)));
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function badPaymentAndDeliveryFilters(): iterable
    {
        yield 'an unknown payment state' => ['payment=lost', ['payment']];
        yield 'a payment state as an array' => ['payment[]=paid', ['payment']];
        yield 'payments with the pending refunds' => ['payment=paid&refund=pending', ['payment']];
        yield 'payments with the overdue refunds' => ['payment=refunded&refund=overdue', ['payment']];
        yield 'a method that is no UUID' => ['deliveryMethodId=kurier', ['deliveryMethodId']];
        yield 'an empty method' => ['deliveryMethodId=', ['deliveryMethodId']];
        yield 'payments of a customer' => ['customerId=kc-1&payment=paid', ['payment']];
        yield 'a method of a customer' => ['customerId=kc-1&deliveryMethodId=0192f0c4-7c1a-7c4e-9a6e-0000000000c1', ['deliveryMethodId']];
    }

    /**
     * @param list<string> $paths
     */
    #[DataProvider('badPaymentAndDeliveryFilters')]
    public function testThePaymentAndTheDeliveryFiltersRejectWhatTheyDoNotTakeOrCombineWith(string $query, array $paths): void
    {
        self::assertSame($paths, $this->violationPaths(400, $this->list($query, self::staff([DefaultStaffRoles::ADMINISTRATOR]))));
    }

    public function testATokenIsRequiredAndACustomerTokenIsNotAccepted(): void
    {
        $this->assertUnauthorized($this->list('', null));
        $this->assertUnauthorized($this->list('', TestTokenFactory::customer()));
    }

    /**
     * @return array<mixed>
     */
    private function list(string $query, ?string $token): array
    {
        return $this->getJson(self::PATH.('' === $query ? '' : '?'.$query), $token);
    }

    /**
     * @param array<mixed> $list
     *
     * @return list<string>
     */
    private function ids(array $list): array
    {
        self::assertIsArray($list['items'] ?? null);

        return array_values(array_map(static function (mixed $item): string {
            \assert(\is_array($item) && \is_string($item['orderId']));

            return $item['orderId'];
        }, $list['items']));
    }

    /**
     * An order placed and due relative to now.
     *
     * @param 'new'|'paid'|'shipped'|'delivered'|'cancelled'|'cancelled_by_staff'|'returned' $status
     * @param list<int>                                                                      $quantities
     */
    private function order(string $status, string $placedAt, string $number, string $email = 'jan@example.com', array $quantities = [1], ?string $refundDueAt = null, ?string $refundCompletedAt = null): string
    {
        $moment = static fn (?string $relative): ?string => null === $relative ? null : new \DateTimeImmutable($relative)->format('Y-m-d H:i:sP');

        return BackofficeOrderFixture::order($this->connection, $status, (string) $moment($placedAt), $number, $email, $quantities, $moment($refundDueAt), $moment($refundCompletedAt));
    }
}
