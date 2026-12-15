<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Ordering\Application\Port\ListedCustomer;
use App\Ordering\Application\Port\ListedReturnRequest;
use App\Ordering\Application\Query\BackofficeCustomerCursor;
use App\Ordering\Application\Query\BackofficeCustomerSort;
use App\Ordering\Application\Query\BackofficeOrderCursor;
use App\Ordering\Application\Query\BackofficeReturnRequestCursor;
use App\Ordering\UI\Http\BackofficeReturnRequestListQuery;
use Symfony\Component\Uid\Uuid;

/**
 * Rows of the input contract of the operations of Ordering.
 */
final class OrderingCases
{
    private const string CUSTOMER_ORDERS = 'GET /api/v1/me/orders';
    private const string ORDERS = 'GET /api/v1/admin/orders';
    private const string CUSTOMERS = 'GET /api/v1/admin/customers';
    private const string RETURN_REQUESTS = 'GET /api/v1/admin/return-requests';
    private const string BAD_CURSOR = 'Kursor stronicowania jest nieprawidłowy.';

    /**
     * @return iterable<InputCase>
     */
    public static function all(): iterable
    {
        $none = InputContractFixtures::NONE;
        $now = new \DateTimeImmutable();
        // The default sort of both lists of orders: the newest first.
        $orderCursor = BackofficeOrderCursor::placedAfter($now, Uuid::v4()->toRfc4122())->encode();

        yield from ValidatorRows::perPage(self::CUSTOMER_ORDERS, InputCase::CUSTOMER, $none, 50);
        yield from ValidatorRows::after(self::CUSTOMER_ORDERS, InputCase::CUSTOMER, $none, $orderCursor);
        yield InputCase::query(self::CUSTOMER_ORDERS, InputCase::CUSTOMER, $none, 'after', 'after=abc', 'after='.$orderCursor, 'after=abc', [['after', self::BAD_CURSOR]]);

        $staff = InputCase::STAFF;
        yield from ValidatorRows::perPage(self::ORDERS, $staff, $none, 100);
        yield from ValidatorRows::after(self::ORDERS, $staff, $none, $orderCursor);
        yield InputCase::query(self::ORDERS, $staff, $none, 'after', 'after=abc', 'after='.$orderCursor, 'after=abc', [['after', self::BAD_CURSOR]]);
        yield InputCase::query(self::ORDERS, $staff, $none, 'status', 'status[]=x', 'status=paid', 'status[]=x', [['status', ValidatorRows::TYPE]]);
        yield InputCase::query(self::ORDERS, $staff, $none, 'status', 'status=unknown', 'status=paid', 'status=unknown', [['status', 'Status zamówienia jest nieprawidłowy.']]);
        yield ValidatorRows::ofAnotherKind(self::ORDERS, $staff, $none, 'refund', 'refund=pending', 'Filtr zwrotów może mieć tylko wartość pending albo overdue.');
        yield ValidatorRows::ofAnotherKind(self::ORDERS, $staff, $none, 'q', 'q=Kowalski', 'Szukana fraza to numer zamówienia albo tekst od 3 do 100 znaków bez znaków sterujących.');
        foreach (['placedFrom', 'placedTo'] as $date) {
            yield ValidatorRows::ofAnotherKind(self::ORDERS, $staff, $none, $date, $date.'=2026-01-15', 'Podaj datę w formacie RRRR-MM-DD, od 2000 do 2999 roku.');
        }
        yield ValidatorRows::ofAnotherKind(self::ORDERS, $staff, $none, 'sort', 'sort=-total', 'Sortowanie może mieć tylko wartość -placedAt, placedAt, -total albo total.');
        yield ValidatorRows::ofAnotherKind(self::ORDERS, $staff, $none, 'customerId', 'customerId=abc', 'Identyfikator klienta ma od 1 do 255 znaków bez znaków sterujących.');
        $badPayment = 'Filtr płatności może mieć tylko wartość awaiting, unpaid, paid, refund_pending, partially_refunded albo refunded.';
        yield ValidatorRows::ofAnotherKind(self::ORDERS, $staff, $none, 'payment', 'payment=refunded', $badPayment);
        yield InputCase::query(self::ORDERS, $staff, $none, 'payment', 'payment=unknown', 'payment=refunded', 'payment=unknown', [['payment', $badPayment]]);
        $badMethod = 'Identyfikator metody dostawy jest nieprawidłowy.';
        $method = Uuid::v7()->toRfc4122();
        yield InputCase::query(self::ORDERS, $staff, $none, 'deliveryMethodId', 'deliveryMethodId[]=x', 'deliveryMethodId='.$method, 'deliveryMethodId[]=x', [['deliveryMethodId', ValidatorRows::TYPE]]);
        yield InputCase::query(self::ORDERS, $staff, $none, 'deliveryMethodId', 'deliveryMethodId=abc', 'deliveryMethodId='.$method, 'deliveryMethodId=abc', [['deliveryMethodId', $badMethod]]);

        $customer = new ListedCustomer(Uuid::v4()->toRfc4122(), 'jan@example.com', 'Jan Kowalski', '+48600100200', 1, 1230, $now, $now, 'kowalski jan');
        $customerCursor = BackofficeCustomerCursor::after($customer, BackofficeCustomerSort::LastOrderDescending)->encode();
        yield ValidatorRows::ofAnotherKind(self::CUSTOMERS, $staff, $none, 'q', 'q=jan', 'Szukana fraza to fragment e-maila albo imienia i nazwiska, od 3 do 100 znaków bez znaków sterujących.');
        yield ValidatorRows::ofAnotherKind(self::CUSTOMERS, $staff, $none, 'sort', 'sort=name', 'Sortowanie może mieć tylko wartość -lastOrderAt, name, -orderCount albo -paidGross.');
        yield ValidatorRows::ofAnotherKind(self::CUSTOMERS, $staff, $none, 'after', 'after='.$customerCursor, 'Kursor strony jest nieprawidłowy.');
        yield ValidatorRows::ofAnotherKind(self::CUSTOMERS, $staff, $none, 'perPage', 'perPage=100', 'Liczba wyników na stronie to liczba całkowita od 1 do 100.');

        // The sales report: both days are required, so each invalid one comes with a valid other.
        $report = 'GET /api/v1/admin/reports/sales';
        $badDay = 'Podaj datę w formacie RRRR-MM-DD, od 2000 do 2999 roku.';
        yield InputCase::query($report, $staff, $none, 'from', 'from[]=x', 'from=2026-01-01&to=2026-01-31', 'from[]=x&to=2026-01-31', [['from', $badDay]]);
        yield InputCase::query($report, $staff, $none, 'from', 'from=2026-02-30', 'from=2026-01-01&to=2026-01-31', 'from=2026-02-30&to=2026-03-31', [['from', $badDay]]);
        yield InputCase::query($report, $staff, $none, 'to', 'to[]=x', 'from=2026-01-01&to=2026-01-31', 'from=2026-01-01&to[]=x', [['to', $badDay]]);
        yield InputCase::query($report, $staff, $none, 'to', 'to before from', 'from=2026-01-01&to=2026-01-31', 'from=2026-01-31&to=2026-01-01', [['to', 'Data „Do” nie może być wcześniejsza niż data „Od”.']]);

        // One unit of 12,30 zł with the free delivery method of the fixture.
        $details = '"fullName":"Anna Nowak","phone":"600100200","street":"ul. Długa 5/3","postalCode":"00-950","city":"Warszawa","expectedTotalGross":1230,"deliveryMethodId":"{deliveryMethodId}","expectedLines":[{"variantId":"{variantId}","quantity":1}]';
        yield from IdempotencyKeyRows::of('POST /api/v1/orders', null, 'guestCheckout', '{"cartId":"{cartId}","email":"anna.nowak@example.com",'.$details.'}');
        yield from IdempotencyKeyRows::of('POST /api/v1/me/orders', InputCase::CUSTOMER, 'customerCheckout', '{'.$details.'}');

        // The list of the requests of the panel; without a status, every request, the newest first.
        $request = new ListedReturnRequest(Uuid::v4()->toRfc4122(), Uuid::v4()->toRfc4122(), 'R-100000001', 1, 'withdrawal', null, 'submitted', $now, 1);
        $requestCursor = BackofficeReturnRequestCursor::after($request, false)->encode();
        yield from ValidatorRows::perPage(self::RETURN_REQUESTS, $staff, $none, 100);
        yield from ValidatorRows::after(self::RETURN_REQUESTS, $staff, $none, $requestCursor);
        yield InputCase::query(self::RETURN_REQUESTS, $staff, $none, 'after', 'after=abc', 'after='.$requestCursor, 'after=abc', [['after', self::BAD_CURSOR]]);
        yield InputCase::query(self::RETURN_REQUESTS, $staff, $none, 'status', 'status[]=x', 'status=submitted', 'status[]=x', [['status', ValidatorRows::TYPE]]);
        yield InputCase::query(self::RETURN_REQUESTS, $staff, $none, 'status', 'status=unknown', 'status=submitted', 'status=unknown', [['status', 'Status zgłoszenia jest nieprawidłowy.']]);
        yield InputCase::query(self::RETURN_REQUESTS, $staff, $none, 'kind', 'kind[]=x', 'kind=complaint', 'kind[]=x', [['kind', ValidatorRows::TYPE]]);
        yield InputCase::query(self::RETURN_REQUESTS, $staff, $none, 'kind', 'kind=unknown', 'kind=complaint', 'kind=unknown', [['kind', 'Rodzaj zgłoszenia jest nieprawidłowy.']]);
        yield ValidatorRows::ofAnotherKind(self::RETURN_REQUESTS, $staff, $none, 'q', 'q=R-100001/1', BackofficeReturnRequestListQuery::BAD_TERM);
        yield InputCase::query(self::RETURN_REQUESTS, $staff, $none, 'q', 'q=Kowalski', 'q=r-100001', 'q=Kowalski', [['q', BackofficeReturnRequestListQuery::BAD_TERM]]);
        yield ValidatorRows::ofAnotherKind(self::RETURN_REQUESTS, $staff, $none, 'customerId', 'customerId=abc', 'Identyfikator klienta ma od 1 do 255 znaków bez znaków sterujących.');

        // A return of the one unit of a delivered order, a new request with every key.
        $returnRequest = '{"kind":"withdrawal","lines":[{"variantId":"{variantId}","quantity":1}]}';
        yield from IdempotencyKeyRows::of('POST /api/v1/orders/{orderId}/return-requests', null, 'deliveredGuestOrder', $returnRequest, ['Order-Access-Token' => '{accessToken}']);
        yield from IdempotencyKeyRows::of('POST /api/v1/me/orders/{orderId}/return-requests', InputCase::CUSTOMER, 'deliveredCustomerOrder', $returnRequest);
    }
}
