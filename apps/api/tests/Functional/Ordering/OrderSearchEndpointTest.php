<?php

declare(strict_types=1);

namespace App\Tests\Functional\Ordering;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Tests\Integration\Ordering\BackofficeOrderFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /api/v1/admin/orders with the search by fragment (`q`) and the range of days (`placedFrom`, `placedTo`, days of
 * Europe/Warsaw), on PostgreSQL (shop_test, rolled back after each test).
 */
final class OrderSearchEndpointTest extends WebTestCase
{
    use BackofficeOrderEndpointTestTrait {
        setUp as setUpClient;
    }

    private const string PATH = '/api/v1/admin/orders';
    private const string BAD_TERM = 'Szukana fraza to numer zamówienia albo tekst od 3 do 100 znaków bez znaków sterujących.';

    protected function setUp(): void
    {
        $this->setUpClient();
        BackofficeOrderFixture::noOrders($this->connection);
    }

    /**
     * @return iterable<string, array{string, string}> the term, the number of the one order it finds
     */
    public static function fragments(): iterable
    {
        yield 'a surname in capitals, with Polish letters' => ['ŻÓŁĆ', 'R-100456'];
        yield 'spaces around the fragment' => ['  Zofia  ', 'R-100789'];
    }

    #[DataProvider('fragments')]
    public function testAFragmentOfTheNumberTheEmailOrTheSurnameFindsTheOrder(string $q, string $number): void
    {
        $this->seed();

        $list = $this->list('q='.rawurlencode($q));

        self::assertResponseStatusCodeSame(200);
        self::assertMatchesSchema('BackofficeOrderList', $list);
        self::assertSame([$number], $this->numbers($list));
        self::assertSame(['value' => 1, 'capped' => false], $list['total']);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedTerms(): iterable
    {
        yield 'two characters' => ['ab'];
        yield 'not UTF-8' => ['jan%FFkowalski'];
    }

    #[DataProvider('refusedTerms')]
    public function testATermThatIsNeitherANumberNorAFragmentIsA400AtQ(string $q): void
    {
        $this->seed();

        $problem = $this->list('q='.$q);

        self::assertSame(['q'], $this->violationPaths(400, $problem));
        self::assertIsArray($problem['violations'] ?? null);
        self::assertSame(self::BAD_TERM, $this->firstViolationTitle($problem));
        self::assertStringNotContainsString('kowalski', (string) $this->response()->getContent());
    }

    /**
     * @return iterable<string, array{string, string, list<string>}> the range, and the numbers of the orders in it
     */
    public static function days(): iterable
    {
        // Warsaw is UTC+1 in winter and UTC+2 in summer: the day of 29 March 2026 starts at 28 March 23:00 UTC and has
        // 23 hours, that of 25 October starts at 24 October 22:00 UTC and has 25.
        yield 'the day the clocks go forward' => ['placedFrom=2026-03-29&placedTo=2026-03-29', 'spring', ['R-100002', 'R-100003']];
    }

    /**
     * @param list<string> $numbers
     */
    #[DataProvider('days')]
    public function testTheDaysAreDaysOfWarsawAlsoWhenTheClocksChange(string $query, string $season, array $numbers): void
    {
        // Each order has the moment around the borders of the days of the change (all UTC).
        foreach ([
            'R-100001' => '2026-03-28 22:59:59', 'R-100002' => '2026-03-28 23:00:00', 'R-100003' => '2026-03-29 21:59:59', 'R-100004' => '2026-03-29 22:00:00',
            'R-100011' => '2026-10-24 21:59:59', 'R-100012' => '2026-10-24 22:00:00', 'R-100013' => '2026-10-25 22:59:59', 'R-100014' => '2026-10-25 23:00:00',
        ] as $number => $at) {
            BackofficeOrderFixture::order($this->connection, 'paid', $at.'+00:00', $number);
        }

        $found = $this->numbers($this->list($query));
        sort($found);

        self::assertSame($numbers, $found, $season);
    }

    /**
     * @return iterable<string, array{string, list<string>}> the query and the fields with a violation
     */
    public static function badRanges(): iterable
    {
        yield 'a start after the end' => ['placedFrom=2026-11-05&placedTo=2026-11-04', ['placedTo']];
        yield 'a start as an array' => ['placedFrom[]=2026-11-05', ['placedFrom']];
        yield 'both ends bad' => ['placedFrom=x&placedTo=y', ['placedFrom', 'placedTo']];
        yield 'the amount with the start of a range' => ['sort=-total&placedFrom=2026-11-01', ['sort']];
        yield 'the pending refunds with both ends' => ['refund=pending&placedFrom=2026-11-01&placedTo=2026-11-02', ['placedFrom', 'placedTo']];
        yield 'the overdue refunds with the end of a range' => ['refund=overdue&placedTo=2026-11-02', ['placedTo']];
        yield 'the amount with a search' => ['sort=-total&q=kowalski', ['sort']];
        yield 'the amount with a delivery method' => ['sort=total&deliveryMethodId=01a270b0-d92c-72c9-b10a-9ea30462f39b', ['sort']];
        yield 'the amount with a bad term and a range' => ['sort=total&q=ab&placedFrom=2026-11-01', ['q', 'sort']];
    }

    /**
     * @param list<string> $paths
     */
    #[DataProvider('badRanges')]
    public function testARangeNoIndexServesOrNoDateIsA400AtTheFieldToChange(string $query, array $paths): void
    {
        $this->seed();

        $problem = $this->list($query);

        $reported = $this->violationPaths(400, $problem);
        sort($reported);
        sort($paths);
        self::assertSame($paths, $reported);
    }

    public function testTheMessagesOfTheRangeArePolish(): void
    {
        $problem = $this->list('placedFrom=2026-11-05&placedTo=2026-11-04');
        self::assertSame('Data „Do” nie może być wcześniejsza niż data „Od”.', $this->firstViolationTitle($problem));

        $problem = $this->list('placedFrom=jutro');
        self::assertSame('Podaj datę w formacie RRRR-MM-DD, od 2000 do 2999 roku.', $this->firstViolationTitle($problem));

        $problem = $this->list('sort=total&placedFrom=2026-11-01');
        self::assertSame('Sortowania po kwocie nie da się połączyć z zakresem dat, wyszukiwaniem ani metodą dostawy.', $this->firstViolationTitle($problem));

        $problem = $this->list('refund=pending&placedTo=2026-11-01');
        self::assertSame('Zwroty do wykonania nie łączą się z zakresem dat.', $this->firstViolationTitle($problem));
    }

    public function testThePendingRefundsStillTakeASearch(): void
    {
        $wanted = BackofficeOrderFixture::order($this->connection, 'returned', new \DateTimeImmutable('-3 days')->format('Y-m-d H:i:sP'), 'R-100001', 'jan@example.com', fullName: 'Jan Kowalski');
        BackofficeOrderFixture::order($this->connection, 'returned', new \DateTimeImmutable('-2 days')->format('Y-m-d H:i:sP'), 'R-100002', 'anna@example.com', fullName: 'Anna Nowak');

        self::assertSame([$wanted], $this->ids($this->list('refund=pending&q=kowal')));
    }

    private function seed(): void
    {
        $this->order('R-100123', '-9 days', 'anna.nowak@example.com', 'Anna Nowak');
        $this->order('R-100456', '-8 days', 'Jan@Gmail.com', 'Łukasz Żółć');
        $this->order('R-100789', '-7 days', 'zofia@wp.pl', 'Zofia Wiśniewska');
        $this->order('R-100901', '-6 days', 'rabat@example.com', 'Rabat 50% Kowalczyk');
        $this->order('R-100902', '-5 days', 'x@example.com', 'Ola a_b');
        $this->order('R-100903', '-4 days', 'y@example.com', 'Ola c\\d');
    }

    private function order(string $number, string $placedAt, string $email, string $fullName, string $status = 'paid'): string
    {
        /** @var 'new'|'paid'|'shipped'|'delivered'|'cancelled'|'cancelled_by_staff'|'returned' $status */
        return BackofficeOrderFixture::order($this->connection, $status, new \DateTimeImmutable($placedAt)->format('Y-m-d H:i:sP'), $number, $email, fullName: $fullName);
    }

    /**
     * @param array<mixed> $problem
     */
    private function firstViolationTitle(array $problem): ?string
    {
        self::assertIsArray($problem['violations'] ?? null);
        $violation = $problem['violations'][0] ?? null;
        self::assertIsArray($violation);
        $title = $violation['title'] ?? null;

        return \is_string($title) ? $title : null;
    }

    /**
     * @return array<mixed>
     */
    private function list(string $query): array
    {
        return $this->getJson(self::PATH.('' === $query ? '' : '?'.$query), self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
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
     * @param array<mixed> $list
     *
     * @return list<string>
     */
    private function numbers(array $list): array
    {
        self::assertIsArray($list['items'] ?? null);

        return array_values(array_map(static function (mixed $item): string {
            \assert(\is_array($item) && \is_string($item['number']));

            return $item['number'];
        }, $list['items']));
    }
}
