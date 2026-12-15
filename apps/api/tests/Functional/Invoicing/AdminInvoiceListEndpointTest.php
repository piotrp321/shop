<?php

declare(strict_types=1);

namespace App\Tests\Functional\Invoicing;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Invoicing\Application\Command\CorrectInvoiceBuyer;
use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Invoicing\UI\Http\Backoffice\InvoiceListQuery;
use App\Tests\Functional\Ordering\BackofficeOrderEndpointTestTrait;
use App\Tests\Integration\Invoicing\InvoicingFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * GET /api/v1/admin/invoices (docs/features/invoicing/spec.md, F14) on shop_test, rolled back after each test: the
 * search by a document, an order or a NIP, the filters, the sorts, the keyset pages with the count on the first one
 * and the 400 of every bad parameter. The documents of a test are issued in March 2001 so that the filter of the days
 * keeps them apart from any other.
 */
final class AdminInvoiceListEndpointTest extends WebTestCase
{
    use BackofficeOrderEndpointTestTrait;

    private const string COMPANY = '{"type":"company","name":"Firma Żółw sp. z o.o.","nip":"5260250274","street":"Długa 2","postalCode":"00-951","city":"Kraków"}';
    private const string MARCH = 'issuedFrom=2001-03-01&issuedTo=2001-03-31';

    /** @var array<string, array{id: string, number: string, orderNumber: string}> the documents by name */
    private array $documents = [];

    public function testThePagesGoNewestFirstWithTheCountOnTheFirstOne(): void
    {
        $this->documents();

        $first = $this->list(self::MARCH.'&perPage=2');

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertMatchesSchema('BackofficeInvoiceList', $first);
        self::assertSame(['newInvoice', 'zero'], $this->names($first));
        self::assertSame(['value' => 5, 'capped' => false], $first['total']);
        self::assertIsString($first['nextCursor']);
        self::assertIsArray($first['items']);
        $zero = $first['items'][1];
        self::assertIsArray($zero);
        self::assertSame(['correction', 'zero', -1_230, 'Anna Kowalska', null, false, 'waiting'], [$zero['kind'], $zero['correctionKind'], $zero['totalGross'], $zero['buyerName'], $zero['buyerNip'], $zero['personalDataRemoved'], $zero['ksefStatus']]);
        self::assertSame($this->documents['zero']['orderNumber'], $zero['orderNumber']);
        self::assertUtc($zero['issuedAt']);

        $second = $this->list(self::MARCH.'&perPage=2&after='.$first['nextCursor']);
        self::assertSame(['a', 'c'], $this->names($second));
        self::assertNull($second['total'], 'counted on the first page only');
        self::assertIsString($second['nextCursor']);
        $third = $this->list(self::MARCH.'&perPage=2&after='.$second['nextCursor']);
        self::assertSame(['b'], $this->names($third));
        self::assertNull($third['nextCursor']);

        self::assertSame(['b', 'c', 'a', 'zero', 'newInvoice'], $this->names($this->list(self::MARCH.'&sort=issuedAt')));
        self::assertSame(['value' => 1, 'capped' => false], $this->list('issuedFrom=2001-03-02&issuedTo=2001-03-02')['total'], 'a day of Warsaw, both ends included');
    }

    public function testTheFiltersNarrowTheList(): void
    {
        $this->documents();

        self::assertSame(['zero'], $this->names($this->list(self::MARCH.'&kind=correction')));
        self::assertSame(['newInvoice', 'a', 'c', 'b'], $this->names($this->list(self::MARCH.'&kind=invoice')));
        self::assertSame(['zero', 'c'], $this->names($this->list(self::MARCH.'&ksefStatus=waiting')));
        self::assertSame(['zero'], $this->names($this->list(self::MARCH.'&ksefStatus=waiting&kind=correction')));
        self::assertSame([], $this->names($this->list(self::MARCH.'&ksefStatus=rejected')));
        self::assertSame(['a', 'c'], $this->names($this->list('issuedFrom=2001-03-03&issuedTo=2001-03-04')));

        $this->connection->executeStatement("UPDATE invoicing_invoice SET customer_id = 'customer-1' WHERE id IN (?, ?)", [$this->documents['b']['id'], $this->documents['c']['id']]);
        self::assertSame(['c', 'b'], $this->names($this->list('customerId=customer-1')));
        self::assertSame(['c'], $this->names($this->list('customerId=customer-1&kind=invoice&ksefStatus=waiting&issuedFrom=2001-03-03')));
        self::assertSame([], $this->names($this->list('customerId=customer-2')));
    }

    public function testTheSearchFindsADocumentAnOrderOrANipWithAnySortAndFilter(): void
    {
        $this->documents();

        self::assertSame(['a', 'zero', 'newInvoice'], $this->names($this->list('q='.urlencode($this->documents['a']['orderNumber']).'&sort=issuedAt')));
        self::assertSame(['zero'], $this->names($this->list('q='.urlencode(strtolower($this->documents['zero']['number'])))));
        self::assertSame(['newInvoice', 'b'], $this->names($this->list('q='.urlencode(' 526-025 02 74 '))));
        self::assertSame(['newInvoice', 'b'], $this->names($this->list('q='.urlencode("\u{A0}5260250274\u{200B}"))), 'the edges trimmed by the rule of texts');
        self::assertSame(['b', 'newInvoice'], $this->names($this->list('q=5260250274&sort=total&kind=invoice&'.self::MARCH)));
        self::assertSame(['newInvoice', 'a', 'zero'], $this->names($this->list('q='.$this->documents['a']['orderNumber'].'&sort=-total')), 'a tie goes by the id, in the direction of the sort');

        $unknown = $this->list('q=R-999999999999');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['items' => [], 'nextCursor' => null, 'total' => ['value' => 0, 'capped' => false]], $unknown);
        self::assertSame([], $this->names($this->list('q=FV/999999/01/2001')));
    }

    public function testTheSortByTheTotalReadsTheWholeListOnlyWithoutFilters(): void
    {
        $this->documents();

        $byTotal = $this->list('sort=-total&perPage=100');

        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($byTotal['items']);
        $totals = array_column($byTotal['items'], 'totalGross');
        $sorted = $totals;
        rsort($sorted);
        self::assertSame($sorted, $totals);
        self::assertSame(['sort'], $this->violationPaths(400, $this->list('sort=total&kind=invoice')));
        self::assertSame(['sort'], $this->violationPaths(400, $this->list('sort=-total&'.self::MARCH)));
    }

    public function testBadParametersAreA400WithTheirPolishMessage(): void
    {
        $cases = [
            'q=Kowalska' => ['q', InvoiceListQuery::BAD_TERM],
            'q[]=R-100001' => ['q', InvoiceListQuery::BAD_TERM],
            'q='.urlencode("5260250274\u{2028}") => ['q', InvoiceListQuery::BAD_TERM],
            'q=%00R-100001' => ['q', InvoiceListQuery::BAD_TERM],
            'q='.str_repeat('1', 65) => ['q', InvoiceListQuery::BAD_TERM],
            'kind=VAT' => ['kind', InvoiceListQuery::BAD_KIND],
            'ksefStatus=done' => ['ksefStatus', InvoiceListQuery::BAD_KSEF_STATUS],
            'sort=number' => ['sort', InvoiceListQuery::BAD_SORT],
            'issuedFrom=2026-02-30' => ['issuedFrom', InvoiceListQuery::BAD_DAY],
            'issuedTo[]=2026-02-01' => ['issuedTo', InvoiceListQuery::BAD_DAY],
            'issuedFrom=2026-03-02&issuedTo=2026-03-01' => ['issuedTo', InvoiceListQuery::INVERTED_RANGE],
            'after=bm90LWEtY3Vyc29y' => ['after', InvoiceListQuery::BAD_CURSOR],
            'customerId[]=a' => ['customerId', InvoiceListQuery::BAD_CUSTOMER],
            'customerId=' => ['customerId', InvoiceListQuery::BAD_CUSTOMER],
            'customerId=a%0Ab' => ['customerId', InvoiceListQuery::BAD_CUSTOMER],
            'customerId='.str_repeat('a', 256) => ['customerId', InvoiceListQuery::BAD_CUSTOMER],
            'customerId=a&sort=-total' => ['sort', InvoiceListQuery::SORT_EXCLUDES],
        ];
        foreach ($cases as $query => [$path, $message]) {
            $problem = $this->list($query);
            self::assertSame([$path], $this->violationPaths(400, $problem), $query);
            self::assertIsArray($problem['violations']);
            self::assertIsArray($problem['violations'][0]);
            self::assertSame($message, $problem['violations'][0]['title'], $query);
        }
        self::assertSame(['perPage'], $this->violationPaths(400, $this->list('perPage=101')));

        $this->documents();
        $cursor = $this->list(self::MARCH.'&perPage=1')['nextCursor'];
        self::assertIsString($cursor);
        self::assertSame(['after'], $this->violationPaths(400, $this->list(self::MARCH.'&perPage=1&sort=issuedAt&after='.$cursor)), 'a cursor of another sort');
    }

    /**
     * Five documents in March 2001: invoices `b` (a company with a NIP, 2 March), `c` (3 March) and `a` (4 March), then
     * the correction of the buyer of `a` to that NIP: `zero` (5 March) and `newInvoice` (6 March), each at 10:00 UTC.
     * `c` and `zero` wait for KSeF, the others are queued.
     */
    private function documents(): void
    {
        $a = $this->issued('2001-03-04');
        $this->issued('2001-03-02', self::COMPANY, 'b');
        $this->issued('2001-03-03', null, 'c');
        $this->connection->executeStatement("UPDATE invoicing_invoice SET ksef_status = 'waiting' WHERE id = ?", [$this->documents['c']['id']]);
        $this->dispatch(new CorrectInvoiceBuyer($this->documents['a']['id'], 1, 'company', 'Firma Żółw sp. z o.o.', '5260250274', 'Długa 2', '00-951', 'Kraków'));
        $rows = InvoicingFixture::invoices($this->connection, $a);
        self::assertCount(3, $rows);
        foreach (['zero' => [$rows[1], '2001-03-05'], 'newInvoice' => [$rows[2], '2001-03-06']] as $name => [$row, $day]) {
            self::assertIsString($row['id']);
            self::assertIsString($row['number']);
            self::assertIsString($row['order_number']);
            $this->connection->executeStatement('UPDATE invoicing_invoice SET issued_at = ? WHERE id = ?', [$day.' 10:00:00+00', $row['id']]);
            $this->documents[$name] = ['id' => $row['id'], 'number' => $row['number'], 'orderNumber' => $row['order_number']];
        }
    }

    private function issued(string $day, ?string $billingDetails = null, string $name = 'a'): string
    {
        $orderId = InvoicingFixture::shippedOrder($this->connection, billingDetails: $billingDetails);
        $this->connection->executeStatement("UPDATE ordering_order SET full_name = 'Anna Kowalska' WHERE id = ?", [$orderId]);
        $this->dispatch(new IssueInvoiceForOrder($orderId));
        $row = InvoicingFixture::invoices($this->connection, $orderId)[0];
        self::assertIsString($row['id']);
        self::assertIsString($row['number']);
        self::assertIsString($row['order_number']);
        $this->connection->executeStatement('UPDATE invoicing_invoice SET issued_at = ? WHERE id = ?', [$day.' 10:00:00+00', $row['id']]);
        $this->documents[$name] = ['id' => $row['id'], 'number' => $row['number'], 'orderNumber' => $row['order_number']];

        return $orderId;
    }

    /**
     * @return array<mixed>
     */
    private function list(string $query): array
    {
        return $this->getJson('/api/v1/admin/invoices?'.$query, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
    }

    /**
     * @param array<mixed> $page
     *
     * @return list<string> the names of the documents of the page, in its order
     */
    private function names(array $page): array
    {
        self::assertResponseStatusCodeSame(200);
        self::assertIsArray($page['items']);
        $names = array_flip(array_map(static fn (array $document): string => $document['id'], $this->documents));

        return array_values(array_map(static function (mixed $item) use ($names): string {
            \assert(\is_array($item) && \is_string($item['invoiceId']));

            return $names[$item['invoiceId']] ?? 'other';
        }, $page['items']));
    }
}
