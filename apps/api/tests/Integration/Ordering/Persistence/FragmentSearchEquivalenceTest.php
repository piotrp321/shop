<?php

declare(strict_types=1);

namespace App\Tests\Integration\Ordering\Persistence;

use App\Ordering\Application\Port\BackofficeOrderFilter;
use App\Ordering\Application\Port\ListedCustomer;
use App\Ordering\Application\Port\ListedOrder;
use App\Ordering\Application\Query\BackofficeCustomerCursor;
use App\Ordering\Application\Query\BackofficeCustomerSort;
use App\Ordering\Application\Query\BackofficeOrderCursor;
use App\Ordering\Application\Query\BackofficeOrderSort;
use App\Ordering\Infrastructure\Persistence\Doctrine\DbalBackofficeOrderReader;
use App\Ordering\Infrastructure\Persistence\Doctrine\DbalCustomerReader;
use App\Ordering\Infrastructure\Persistence\Doctrine\FragmentRoute;
use App\Shared\Infrastructure\Persistence\BoundedCounter;
use App\Tests\Integration\Ordering\BackofficeOrderFixture;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * P7: the search of the order list and of the customer list by a fragment gives the same rows, in the same order,
 * through the same cursors and with the same counts as the reference, which is the statement the readers sent before
 * the bigram route (the condition on the lowered text, character for character). The fragments are the ones the
 * specification names (`#!#`, `---`, `a.b`, `ab-cd`, `ąęś`, `kowal`, a number, a full e-mail) and the ones that
 * pull the two routes apart: the bigrams of a fragment that are in a row but not next to each other (`a.b` and `---`), the letter case, the
 * pattern characters `%`, `_` and `\`, a fragment across the end of one field and the start of the next.
 *
 * The data are in the tables of the test (rolled back after it), so the indexes of the migrations are the ones the
 * statements use.
 */
final class FragmentSearchEquivalenceTest extends KernelTestCase
{
    /** The condition the order reader had: the lowered number, email and name with U+001F between them. */
    private const string REFERENCE_ORDER = "lower(o.number || E'\\x1f' || o.email || E'\\x1f' || o.full_name) LIKE '%' || lower(:fragment) || '%'";
    private const string REFERENCE_CUSTOMER = "(lower(c.email) LIKE '%' || lower(:fragment) || '%' OR lower(c.full_name) LIKE '%' || lower(:fragment) || '%')";

    private Connection $connection;
    private DbalBackofficeOrderReader $orders;
    private DbalCustomerReader $customers;

    protected function setUp(): void
    {
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
        $this->orders = new DbalBackofficeOrderReader($connection, new BoundedCounter($connection));
        $this->customers = new DbalCustomerReader($connection, new BoundedCounter($connection));
        BackofficeOrderFixture::noOrders($connection);
        $connection->executeStatement('DELETE FROM ordering_customer');
        $this->seedOrders();
        $this->seedCustomers();
    }

    /**
     * @return iterable<string, array{string, bool}> the fragment and whether it takes the route of the bigrams
     */
    public static function fragments(): iterable
    {
        yield 'punctuation only' => ['#!#', true];
        yield 'dashes' => ['---', true];
        yield 'a question mark between exclamation marks' => ['!?!', true];
        yield 'percent signs only' => ['%%%', true];
        yield 'underscores only' => ['___', true];
        yield 'two backslashes and a dash' => ['\\\\-', true];
        yield 'dots' => ['...', true];
        yield 'a letter, then punctuation only' => ['a--', true];
        yield 'a digit, then punctuation only' => ['1..', true];
        yield 'no row at all' => ['~~~', true];
        yield 'a dot between letters' => ['a.b', false];
        yield 'a dot between letters in capitals' => ['A.B', false];
        yield 'two words of two letters with a dash' => ['ab-cd', false];
        yield 'two words of two letters in capitals' => ['AB-CD', false];
        yield 'a dot and an at' => ['.@x', false];
        yield 'an at and a dot' => ['@y.', false];
        yield 'a domain' => ['@wp.pl', false];
        yield 'a space between short words' => ['y b', false];
        yield 'a letter, a space and a dash' => ['d -', true];
        yield 'a digit and a percent sign' => ['0%', true];
        yield 'a percent between letters' => ['t%s', false];
        yield 'an underscore between letters' => ['e_t', false];
        yield 'a backslash' => ['k\\s', false];
        yield 'two backslashes' => ['k\\\\s', false];
        yield 'polish letters' => ['ąęś', false];
        yield 'polish capitals for lower case letters' => ['ĄĘŚ', false];
        yield 'polish capitals of a name' => ['łódź', false];
        yield 'a surname' => ['kowal', false];
        yield 'a surname in capitals' => ['KOWAL', false];
        yield 'a part of a number' => ['R-1000', false];
        yield 'a part of an email with an at' => ['jan@ko', false];
        yield 'a full email' => ['anna.nowak@example.com', false];
        yield 'a full email in capitals' => ['ANNA.NOWAK@EXAMPLE.COM', false];
        yield 'a full number' => ['R-100003', false];
        yield 'across the number and the email' => ['100001jan', false];
        yield 'no row, a word' => ['zzzzz', false];
    }

    #[DataProvider('fragments')]
    public function testTheOrdersOfAFragmentAreTheOnesOfTheReferenceThroughPagesAndCounts(string $fragment, bool $bigrams): void
    {
        self::assertSame($bigrams ? FragmentRoute::Bigrams : FragmentRoute::Trigrams, FragmentRoute::of($fragment));
        $expected = $this->referenceOrders($fragment);

        foreach ([BackofficeOrderSort::PlacedDescending, BackofficeOrderSort::PlacedAscending] as $sort) {
            $ordered = BackofficeOrderSort::PlacedDescending === $sort ? $expected : array_reverse($expected);
            $filter = new BackofficeOrderFilter(null, false, null, null, $sort, $fragment);

            self::assertSame($ordered, $this->ids($this->orders->page($filter, null, 100)), 'the whole page');
            self::assertSame($ordered, $this->pagesOfOrders($filter, 2), 'through the cursors, two by two');
            self::assertSame(\count($expected), $this->orders->count($filter)->value, 'the count');
        }
    }

    #[DataProvider('fragments')]
    public function testTheCustomersOfAFragmentAreTheOnesOfTheReferenceThroughPagesAndCounts(string $fragment, bool $bigrams): void
    {
        self::assertSame($bigrams ? FragmentRoute::Bigrams : FragmentRoute::Trigrams, FragmentRoute::of($fragment));

        foreach (BackofficeCustomerSort::cases() as $sort) {
            $expected = $this->referenceCustomers($fragment, $sort);

            self::assertSame($expected, $this->customerIds($this->customers->page($fragment, $sort, null, 100)), $sort->value.': the whole page');
            self::assertSame($expected, $this->pagesOfCustomers($fragment, $sort, 2), $sort->value.': through the cursors, two by two');
            self::assertSame(\count($expected), $this->customers->count($fragment)->value, $sort->value.': the count');
        }
    }

    public function testTheFragmentsThatTheBigramsNarrowDoFindTheRowsThatHoldThem(): void
    {
        // Not only the same as the reference: the reference finds something for these, so an empty result would differ.
        foreach (['#!#', '---', '!?!', '%%%', '___', '...', 'a--', '1..', 'a.b', 'ab-cd', 'ąęś'] as $fragment) {
            self::assertNotSame([], $this->referenceOrders($fragment), 'orders of '.$fragment);
            self::assertNotSame([], $this->referenceCustomers($fragment, BackofficeCustomerSort::Name), 'customers of '.$fragment);
        }
    }

    private function seedOrders(): void
    {
        $rows = [
            ['R-100001', 'jan.kowalski@example.com', 'Jan Kowalski', '2026-11-05 10:00:00'],
            ['R-100002', 'anna.nowak@example.com', 'Anna Nowak', '2026-11-05 11:00:00'],
            ['R-100003', 'a.b@example.pl', 'Adam Bartosz', '2026-11-05 11:00:00'],
            ['R-100004', 'cd@example.com', 'Ab-Cd Cd', '2026-11-05 12:00:00'],
            ['R-100005', 'hash@example.com', 'Hash #!# Name', '2026-11-05 12:00:00'],
            ['R-100006', 'dash@example.com', 'Dashes --- Here', '2026-11-05 13:00:00'],
            ['R-100007', 'zaneta@example.com', 'Żaneta Ąęśćźż', '2026-11-05 13:00:00'],
            ['R-100008', 'upper@example.com', 'ŁÓDŹ KOWALCZYK', '2026-11-05 13:00:00'],
            ['R-100009', 'percent@example.com', '100% Sure_Thing', '2026-11-05 14:00:00'],
            ['R-100010', 'back\\slash@example.com', 'Back\\Slash', '2026-11-05 14:00:00'],
            ['R-100011', 'kowal@wp.pl', 'Piotr KOWAL', '2026-11-05 15:00:00'],
            ['R-100012', 'x@y.zz', 'X Y', '2026-11-05 15:00:00'],
            // The two bigrams of `a.b` are in the row (`a.` of the email, `.b` of the name), but not next to each other.
            ['R-100013', 'a.x@y.pl', 'Zed y.b', '2026-11-05 15:00:00'],
            // The end of the email and the start of the name are not next to each other either: U+001F is between them.
            ['R-100014', 'ends.with.a', '.bees Name', '2026-11-05 16:00:00'],
            ['R-100015', 'jan@kowalski.pl', 'Ab Cd', '2026-11-05 16:00:00'],
            ['R-100016', 'pl@pl.pl', 'Ola -a- b', '2026-11-05 16:00:00'],
            ['R-100017', 'wow@example.com', 'Wow !?! ___ %%% ... a-- 1..', '2026-11-05 16:00:00'],
            // The bigrams of `---` are in the row (`--` twice), but the three dashes are not next to each other.
            ['R-100018', 'dd@example.com', 'Dd -- - x', '2026-11-05 16:00:00'],
        ];
        foreach ($rows as [$number, $email, $name, $placedAt]) {
            BackofficeOrderFixture::order($this->connection, 'paid', $placedAt, $number, email: $email, fullName: $name);
        }
    }

    private function seedCustomers(): void
    {
        $rows = [
            ['kc-01', 'jan.kowalski@example.com', 'Jan Kowalski', 2, 1_000, '2026-11-05 10:00:00+00'],
            ['kc-02', 'anna.nowak@example.com', 'Anna Nowak', 1, 2_000, '2026-11-05 11:00:00+00'],
            ['kc-03', 'a.b@example.pl', 'Adam Bartosz', 1, 2_000, '2026-11-05 11:00:00+00'],
            ['kc-04', 'cd@example.com', 'Ab-Cd Cd', 3, 0, '2026-11-05 12:00:00+00'],
            ['kc-05', 'hash@example.com', 'Hash #!# Name', 3, 500, '2026-11-05 12:00:00+00'],
            ['kc-06', 'dash@example.com', 'Dashes --- Here', 1, 500, '2026-11-05 13:00:00+00'],
            ['kc-07', 'zaneta@example.com', 'Żaneta Ąęśćźż', 5, 9_000, '2026-11-05 13:00:00+00'],
            ['kc-08', 'ąęś@example.com', 'ŁÓDŹ KOWALCZYK', 5, 9_000, '2026-11-05 13:00:00+00'],
            ['kc-09', 'percent@example.com', '100% Sure_Thing', 1, 0, '2026-11-05 14:00:00+00'],
            ['kc-10', 'back\\slash@example.com', 'Back\\Slash', 2, 0, '2026-11-05 14:00:00+00'],
            ['kc-11', 'kowal@wp.pl', 'Piotr KOWAL', 4, 7_000, '2026-11-05 15:00:00+00'],
            ['kc-12', 'x@y.zz', 'X Y', 1, 100, '2026-11-05 15:00:00+00'],
            ['kc-13', 'a.x@y.pl', 'Zed y.b', 1, 100, '2026-11-05 15:00:00+00'],
            ['kc-14', 'ends.with.a', '.bees Name', 1, 100, '2026-11-05 16:00:00+00'],
            ['kc-15', 'jan@kowalski.pl', 'Ab Cd', 2, 100, '2026-11-05 16:00:00+00'],
            ['kc-16', 'pl@pl.pl', 'Ola -a- b', 2, 100, '2026-11-05 16:00:00+00'],
            ['kc-17', 'wow@example.com', 'Wow !?! ___ %%% ... a-- 1..', 1, 100, '2026-11-05 16:00:00+00'],
            ['kc-18', 'dd@example.com', 'Dd -- - x', 1, 100, '2026-11-05 16:00:00+00'],
        ];
        foreach ($rows as [$id, $email, $name, $orders, $paidGross, $lastOrderAt]) {
            $this->connection->executeStatement(
                "INSERT INTO ordering_customer (customer_id, email, full_name, phone, order_count, paid_count, paid_gross, first_order_at, last_order_at, last_order_id)
                 VALUES (?, ?, ?, '+48600100200', ?, 0, ?, '2026-01-01 00:00:00+00', ?, gen_random_uuid())",
                [$id, $email, $name, $orders, $paidGross, $lastOrderAt],
            );
        }
    }

    /**
     * @return list<string> the ids, newest first, of the reference statement
     */
    private function referenceOrders(string $fragment): array
    {
        $ids = $this->connection->fetchFirstColumn(
            'SELECT o.id FROM ordering_order o WHERE '.self::REFERENCE_ORDER.' ORDER BY o.placed_at DESC, o.id DESC',
            ['fragment' => self::pattern($fragment)],
        );

        return array_map(static fn (mixed $id): string => \is_string($id) ? $id : '', $ids);
    }

    /**
     * @return list<string> the customer ids of the reference statement, in the order of the sort
     */
    private function referenceCustomers(string $fragment, BackofficeCustomerSort $sort): array
    {
        $order = match ($sort) {
            BackofficeCustomerSort::LastOrderDescending => 'c.last_order_at DESC, c.customer_id',
            BackofficeCustomerSort::Name => 'lower(c.full_name), c.customer_id',
            BackofficeCustomerSort::OrderCountDescending => 'c.order_count DESC, c.customer_id',
            BackofficeCustomerSort::PaidGrossDescending => 'c.paid_gross DESC, c.customer_id',
        };
        $ids = $this->connection->fetchFirstColumn(
            'SELECT c.customer_id FROM ordering_customer c WHERE '.self::REFERENCE_CUSTOMER.' ORDER BY '.$order,
            ['fragment' => self::pattern($fragment)],
        );

        return array_map(static fn (mixed $id): string => \is_string($id) ? $id : '', $ids);
    }

    private static function pattern(string $fragment): string
    {
        return strtr($fragment, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
    }

    /**
     * @param list<ListedOrder> $page
     *
     * @return list<string>
     */
    private function ids(array $page): array
    {
        return array_map(static fn (ListedOrder $order): string => $order->orderId, $page);
    }

    /**
     * @param list<ListedCustomer> $page
     *
     * @return list<string>
     */
    private function customerIds(array $page): array
    {
        return array_map(static fn (ListedCustomer $customer): string => $customer->customerId, $page);
    }

    /**
     * @return list<string> the ids of all the pages, in the order they came
     */
    private function pagesOfOrders(BackofficeOrderFilter $filter, int $size): array
    {
        $ids = [];
        $after = null;
        do {
            $page = $this->orders->page($filter, $after, $size);
            array_push($ids, ...$this->ids($page));
            $after = \count($page) === $size ? BackofficeOrderCursor::after($page[$size - 1], $filter->sort) : null;
        } while (null !== $after);

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function pagesOfCustomers(string $fragment, BackofficeCustomerSort $sort, int $size): array
    {
        $ids = [];
        $after = null;
        do {
            $page = $this->customers->page($fragment, $sort, $after, $size);
            array_push($ids, ...$this->customerIds($page));
            $after = \count($page) === $size ? BackofficeCustomerCursor::after($page[$size - 1], $sort) : null;
        } while (null !== $after);

        return $ids;
    }
}
