<?php

declare(strict_types=1);

namespace App\Tests\Functional\Shared\InputContract;

use App\Inventory\Domain\Warehouse\Warehouse;
use App\Ordering\Domain\OrderNote;
use App\Ordering\Domain\ReturnRequest;

/**
 * Rows of the contract of texts of the operations of Ordering (TextRow): the contact and the address of an order of
 * a guest and of a customer, the note of a staff member to a change of the status and to the completion of a refund and of the restock of a return,
 * and the phrases of the lists of orders and of customers of the panel.
 */
final class OrderingTextRows
{
    private const string GUEST = 'POST /api/v1/orders';
    private const string CUSTOMER = 'POST /api/v1/me/orders';
    private const string ORDER = 'SELECT %s FROM ordering_order WHERE id = :id';
    private const string NOTE = 'Notatka zawiera niedozwolone znaki.';
    private const string NOTE_TYPE = 'Notatka musi być tekstem.';
    private const string PHONE = 'Podaj 9-cyfrowy numer telefonu.';
    private const string POSTAL_CODE = 'Podaj kod pocztowy w formacie 00-000.';
    private const string EMAIL = 'Podaj poprawny adres e-mail.';

    /**
     * @return iterable<TextRow>
     */
    public static function all(): iterable
    {
        yield from self::orderTexts();
        yield from self::detailsTexts();
        yield from self::staffNotes();
        yield from self::phrases();
    }

    /**
     * @return iterable<TextRow>
     */
    private static function orderTexts(): iterable
    {
        // One unit of 12,30 zł with the free delivery method of the fixture.
        $details = [
            'fullName' => 'Anna Nowak',
            'phone' => '600100200',
            'street' => 'ul. Długa 5/3',
            'postalCode' => '00-950',
            'city' => 'Warszawa',
            'expectedTotalGross' => 1230,
            'deliveryMethodId' => '{deliveryMethodId}',
            'expectedLines' => [['variantId' => '{variantId}', 'quantity' => 1]],
        ];
        $operations = [
            self::GUEST => [null, 'guestCheckout', ['cartId' => '{cartId}', 'email' => 'anna.nowak@example.com', ...$details]],
            self::CUSTOMER => [InputCase::CUSTOMER, 'customerCheckout', $details],
        ];
        $headers = ['Idempotency-Key' => '{idempotencyKey}'];
        $id = ['id' => '{response.orderId}'];

        foreach ($operations as $operation => [$token, $fixture, $body]) {
            yield TextRow::required($operation, $token, $fixture, 'fullName', 'Anna Nowak', $body,
                empty: 'Imię i nazwisko są wymagane.',
                forbidden: 'Imię i nazwisko zawierają niedozwolone znaki.',
                wrongType: 'Imię i nazwisko są wymagane.',
                stored: TextRow::column(\sprintf(self::ORDER, 'full_name'), $id), headers: $headers);
            yield TextRow::required($operation, $token, $fixture, 'street', 'ul. Długa 5/3', $body,
                empty: 'Ulica i numer są wymagane.',
                forbidden: 'Ulica i numer zawierają niedozwolone znaki.',
                wrongType: 'Ulica i numer są wymagane.',
                stored: TextRow::column(\sprintf(self::ORDER, 'street'), $id), headers: $headers);
            yield TextRow::required($operation, $token, $fixture, 'city', 'Warszawa', $body,
                empty: 'Miejscowość jest wymagana.',
                forbidden: 'Miejscowość zawiera niedozwolone znaki.',
                wrongType: 'Miejscowość jest wymagana.',
                stored: TextRow::column(\sprintf(self::ORDER, 'city'), $id), headers: $headers);
            yield TextRow::format($operation, $token, $fixture, 'phone', $body,
                empty: 'Numer telefonu jest wymagany.',
                forbidden: self::PHONE,
                wrongType: self::PHONE,
                cases: self::phoneCases(),
                stored: TextRow::column(\sprintf(self::ORDER, 'phone'), $id), headers: $headers);
            yield TextRow::format($operation, $token, $fixture, 'postalCode', $body,
                empty: 'Kod pocztowy jest wymagany.',
                forbidden: self::POSTAL_CODE,
                wrongType: self::POSTAL_CODE,
                cases: self::postalCodeCases(),
                stored: TextRow::column(\sprintf(self::ORDER, 'postal_code'), $id), headers: $headers);
        }

        yield from self::billingDetails($operations, $headers, $id);

        yield TextRow::format(self::GUEST, null, 'guestCheckout', 'email', $operations[self::GUEST][2],
            empty: 'Adres e-mail jest wymagany.',
            forbidden: self::EMAIL,
            wrongType: self::EMAIL,
            cases: self::emailCases(),
            stored: TextRow::column(\sprintf(self::ORDER, 'email'), $id), headers: $headers);
    }

    /**
     * The details of a paid courier order corrected by staff (docs/features/order-edit/spec.md), each read from the
     * column of the order; the billing details by the same rows as the placement.
     *
     * @return iterable<TextRow>
     */
    private static function detailsTexts(): iterable
    {
        $operation = 'PUT /api/v1/admin/orders/{orderId}/details';
        $staff = InputCase::STAFF;
        $body = ['version' => 2, 'email' => 'anna.nowak@example.com', 'fullName' => 'Anna Nowak', 'phone' => '600100200', 'street' => 'ul. Długa 5/3', 'postalCode' => '00-950', 'city' => 'Warszawa', 'pickupPointId' => null, 'billingDetails' => null];
        $id = ['id' => '{orderId}'];

        yield TextRow::format($operation, $staff, 'paidOrder', 'email', $body,
            empty: 'Adres e-mail jest wymagany.',
            forbidden: self::EMAIL,
            wrongType: self::EMAIL,
            cases: self::changed(self::emailCases()),
            stored: TextRow::column(\sprintf(self::ORDER, 'email'), $id));
        yield TextRow::required($operation, $staff, 'paidOrder', 'fullName', 'Anna Nowak', $body,
            empty: 'Imię i nazwisko są wymagane.',
            forbidden: 'Imię i nazwisko zawierają niedozwolone znaki.',
            wrongType: 'Imię i nazwisko są wymagane.',
            stored: TextRow::column(\sprintf(self::ORDER, 'full_name'), $id));
        yield TextRow::required($operation, $staff, 'paidOrder', 'street', 'ul. Długa 5/3', $body,
            empty: 'Ulica i numer są wymagane.',
            forbidden: 'Ulica i numer zawierają niedozwolone znaki.',
            wrongType: 'Ulica i numer są wymagane.',
            stored: TextRow::column(\sprintf(self::ORDER, 'street'), $id));
        yield TextRow::required($operation, $staff, 'paidOrder', 'city', 'Warszawa', $body,
            empty: 'Miejscowość jest wymagana.',
            forbidden: 'Miejscowość zawiera niedozwolone znaki.',
            wrongType: 'Miejscowość jest wymagana.',
            stored: TextRow::column(\sprintf(self::ORDER, 'city'), $id));
        yield TextRow::format($operation, $staff, 'paidOrder', 'phone', $body,
            empty: 'Numer telefonu jest wymagany.',
            forbidden: self::PHONE,
            wrongType: self::PHONE,
            cases: self::changed(self::phoneCases()),
            stored: TextRow::column(\sprintf(self::ORDER, 'phone'), $id));
        yield TextRow::format($operation, $staff, 'paidOrder', 'postalCode', $body,
            empty: 'Kod pocztowy jest wymagany.',
            forbidden: self::POSTAL_CODE,
            wrongType: self::POSTAL_CODE,
            cases: self::changed(self::postalCodeCases()),
            stored: TextRow::column(\sprintf(self::ORDER, 'postal_code'), $id));

        yield from self::billingDetails([$operation => [$staff, 'paidOrder', $body]], [], $id, changes: true);
    }

    /**
     * The texts of other details for the invoice (docs/features/invoicing/spec.md, F1, F2), read from the JSON of the
     * order.
     *
     * @param array<string, array{InputCase::CUSTOMER|InputCase::STAFF|null, string, array<string, mixed>}> $operations
     * @param array<string, string>                                                                         $headers
     * @param array<string, string>                                                                         $id
     * @param bool                                                                                          $changes    the operations change an order (200), not place it (201)
     *
     * @return iterable<TextRow>
     */
    private static function billingDetails(array $operations, array $headers, array $id, bool $changes = false): iterable
    {
        $billing = ['type' => 'company', 'name' => 'Firma Żółw sp. z o.o.', 'nip' => '5260250274', 'street' => 'ul. Długa 1', 'postalCode' => '00-950', 'city' => 'Kraków'];
        $stored = static fn (string $key): \Closure => TextRow::column(\sprintf(self::ORDER, "billing_details->>'$key'"), $id);
        $nip = 'NIP musi mieć 10 cyfr.';

        foreach ($operations as $operation => [$token, $fixture, $body]) {
            $body = [...$body, 'billingDetails' => $billing];
            yield TextRow::required($operation, $token, $fixture, 'billingDetails.name', 'Firma Żółw', $body,
                empty: 'Nazwa albo imię i nazwisko są wymagane.',
                forbidden: 'Nazwa albo imię i nazwisko zawierają niedozwolone znaki.',
                wrongType: 'Nazwa albo imię i nazwisko są wymagane.',
                stored: $stored('name'), headers: $headers);
            yield TextRow::required($operation, $token, $fixture, 'billingDetails.street', 'ul. Długa 1', $body,
                empty: 'Ulica i numer są wymagane.',
                forbidden: 'Ulica i numer zawierają niedozwolone znaki.',
                wrongType: 'Ulica i numer są wymagane.',
                stored: $stored('street'), headers: $headers);
            yield TextRow::required($operation, $token, $fixture, 'billingDetails.city', 'Kraków', $body,
                empty: 'Miejscowość jest wymagana.',
                forbidden: 'Miejscowość zawiera niedozwolone znaki.',
                wrongType: 'Miejscowość jest wymagana.',
                stored: $stored('city'), headers: $headers);
            yield TextRow::format($operation, $token, $fixture, 'billingDetails.postalCode', $body,
                empty: 'Kod pocztowy jest wymagany.',
                forbidden: self::POSTAL_CODE,
                wrongType: self::POSTAL_CODE,
                cases: $changes ? self::changed(self::postalCodeCases()) : self::postalCodeCases(),
                stored: $stored('postalCode'), headers: $headers);
            yield TextRow::format($operation, $token, $fixture, 'billingDetails.nip', $body,
                empty: 'NIP jest wymagany dla firmy.',
                forbidden: $nip,
                wrongType: $nip,
                cases: $changes ? self::changed(self::nipCases()) : self::nipCases(),
                stored: $stored('nip'), headers: $headers);
        }
    }

    /**
     * The NIP of a company: ten digits with the checksum, spaces and hyphens between them removed, the edges trimmed
     * by T2.
     *
     * @return list<array{string, string, int, string}>
     */
    private static function nipCases(): array
    {
        return [
            ['5260250274', '5260250274', 201, '5260250274'],
            ['with hyphens', '526-025-02-74', 201, '5260250274'],
            ['with ASCII spaces', ' 526 025 02 74 ', 201, '5260250274'],
            ['between U+00A0', "\u{A0}5260250274\u{A0}", 201, '5260250274'],
            ['between U+200B', "\u{200B}5260250274\u{200B}", 201, '5260250274'],
            ['wrong checksum', '5260250275', 422, 'NIP ma niepoprawną sumę kontrolną.'],
            ['zeros', '0000000000', 422, 'NIP nie może zaczynać się od 0 ani mieć zer na drugiej i trzeciej pozycji.'],
            ['nine digits', '526025027', 422, 'NIP musi mieć 10 cyfr.'],
            ['PL prefix', 'PL5260250274', 422, 'NIP musi mieć 10 cyfr.'],
            ['U+00A0 inside', "526\u{A0}0250274", 422, 'NIP musi mieć 10 cyfr.'],
            ['full-width digit', "\u{FF15}260250274", 422, 'NIP musi mieć 10 cyfr.'],
        ];
    }

    /**
     * The table of the phone of "Pola z formatem: przypadki"; its texts empty by T3 are the class empty of every row,
     * and the valid value with U+2028 at its end is added by the mechanism.
     *
     * @return list<array{string, string, int, string}>
     */
    public static function phoneCases(): array
    {
        $stored = '+48600100200';
        $format = self::PHONE;

        return [
            ['600100200', '600100200', 201, $stored],
            ['+48600100200', '+48600100200', 201, $stored],
            ['600 100 200', '600 100 200', 201, $stored],
            ['600-100-200', '600-100-200', 201, $stored],
            ['+48 600-100-200', '+48 600-100-200', 201, $stored],
            ['600100200 between U+00A0', "\u{A0}600100200\u{A0}", 201, $stored],
            ['600100200 between U+200B', "\u{200B}600100200\u{200B}", 201, $stored],
            ['600100200 after U+FEFF', "\u{FEFF}600100200", 201, $stored],
            ['+48 600 100 200 between U+00A0', "\u{A0}+48 600 100 200\u{A0}", 201, $stored],
            ['600, U+00A0, 100, U+00A0, 200', "600\u{A0}100\u{A0}200", 422, $format],
            ['600, U+200B, 100200', "600\u{200B}100200", 422, $format],
            ['600, U+009F, 100200', "600\u{9F}100200", 422, $format],
            ['60010020', '60010020', 422, $format],
            ['6001002000', '6001002000', 422, $format],
            ['+49600100200', '+49600100200', 422, $format],
        ];
    }

    /**
     * The table of the postal code of "Pola z formatem: przypadki", like phoneCases().
     *
     * @return list<array{string, string, int, string}>
     */
    public static function postalCodeCases(): array
    {
        $format = self::POSTAL_CODE;

        return [
            ['00-950', '00-950', 201, '00-950'],
            ['00-950 between ASCII spaces', ' 00-950 ', 201, '00-950'],
            ['00-950 between U+00A0', "\u{A0}00-950\u{A0}", 201, '00-950'],
            ['00-950 between U+200B', "\u{200B}00-950\u{200B}", 201, '00-950'],
            ['00-950 after U+FEFF', "\u{FEFF}00-950", 201, '00-950'],
            ['00-, U+00A0, 950', "00-\u{A0}950", 422, $format],
            ['00-, U+009F, 950', "00-\u{9F}950", 422, $format],
            ['00950', '00950', 422, $format],
            ['00 950', '00 950', 422, $format],
            ['00, U+2013, 950', "00\u{2013}950", 422, $format],
            ['00-9500', '00-9500', 422, $format],
        ];
    }

    /**
     * The table of the email of "Pola z formatem: przypadki", like phoneCases(); the letter case stays.
     *
     * @return list<array{string, string, int, string}>
     */
    private static function emailCases(): array
    {
        $address = 'anna.nowak@example.com';
        $format = self::EMAIL;
        // 64 + 1 + 189 characters: the longest local part and labels the mailer takes.
        $longest = str_repeat('a', 64).'@'.str_repeat('b', 61).'.'.str_repeat('c', 61).'.'.str_repeat('d', 61).'.com';

        return [
            [$address, $address, 201, $address],
            ['Anna.Nowak@Example.COM', 'Anna.Nowak@Example.COM', 201, 'Anna.Nowak@Example.COM'],
            ['the address between ASCII spaces', ' '.$address.' ', 201, $address],
            ['the address between U+00A0', "\u{A0}".$address."\u{A0}", 201, $address],
            ['the address between U+200B', "\u{200B}".$address."\u{200B}", 201, $address],
            ['the address after U+FEFF', "\u{FEFF}".$address, 201, $address],
            ['an address of 254 characters between U+00A0', "\u{A0}".$longest."\u{A0}", 201, $longest],
            ['an address of 255 characters', str_replace('.com', '.comm', $longest), 422, $format],
            ['anna, U+200B, nowak@example.com', "anna\u{200B}nowak@example.com", 422, $format],
            ['anna nowak@example.com', 'anna nowak@example.com', 422, $format],
            ['anna.nowak@, U+00A0, example.com', "anna.nowak@\u{A0}example.com", 422, $format],
            ['anna, U+009F, nowak@example.com', "anna\u{9F}nowak@example.com", 422, $format],
        ];
    }

    /**
     * The note of a change of the status (optional for a shipment, required for a cancellation and for a return) and of
     * the completion of a refund and of the restock of a return (optional) and the internal note of an order (required), each read from the row it is stored in. The two required notes of one
     * operation and field differ by the variant of the row.
     *
     * @return iterable<TextRow>
     */
    private static function staffNotes(): iterable
    {
        $staff = InputCase::STAFF;
        $statusChange = 'POST /api/v1/admin/orders/{orderId}/status-changes';
        $history = TextRow::column('SELECT note FROM ordering_order_status_change WHERE order_id = :id ORDER BY position DESC LIMIT 1', ['id' => '{orderId}']);
        $change = ['transition' => 'ship', 'version' => 2, 'note' => null, 'trackingNumber' => null, 'picking' => null, 'lines' => null];
        $shipment = ['picking' => [['variantId' => '{variantId}', 'warehouseId' => Warehouse::MAIN_ID, 'quantity' => 1]]] + $change;

        yield TextRow::optional($statusChange, $staff, 'paidOrder', 'note', 'Kurier DPD', $shipment,
            noValue: null, forbidden: self::NOTE, wrongType: self::NOTE_TYPE, stored: $history);
        yield TextRow::required($statusChange, $staff, 'paidOrder', 'note', 'Brak towaru', ['transition' => 'cancel'] + $change,
            empty: 'Notatka jest wymagana.', forbidden: self::NOTE, wrongType: self::NOTE_TYPE, stored: $history);
        yield TextRow::required($statusChange, $staff, 'shippedOrder', 'note', 'Towar uszkodzony', ['transition' => 'return', 'version' => 3] + $change,
            empty: 'Notatka jest wymagana.', forbidden: self::NOTE, wrongType: self::NOTE_TYPE, stored: $history, variant: 'return');
        yield TextRow::optional('POST /api/v1/admin/orders/{orderId}/refund-completion', $staff, 'cancelledOrder', 'note', 'Przelew wysłany', ['returnId' => null, 'version' => 3, 'note' => null],
            noValue: null, forbidden: self::NOTE, wrongType: self::NOTE_TYPE,
            stored: TextRow::column('SELECT refund_note FROM ordering_order WHERE id = :id', ['id' => '{orderId}']));
        yield TextRow::optional('POST /api/v1/admin/orders/{orderId}/refund-completion', $staff, 'returnedOrder', 'note', 'Przelew wysłany', ['returnId' => '{returnId}', 'version' => 4, 'note' => null],
            noValue: null, forbidden: self::NOTE, wrongType: self::NOTE_TYPE,
            stored: TextRow::column('SELECT refund_note FROM ordering_order_return WHERE id = :id', ['id' => '{returnId}']), variant: 'return');
        yield TextRow::optional('POST /api/v1/admin/orders/{orderId}/return-restock', $staff, 'returnedOrder', 'note', 'Jedna para zniszczona', ['returnId' => '{returnId}', 'version' => 4, 'warehouseId' => Warehouse::MAIN_ID, 'note' => null, 'lines' => []],
            noValue: null, forbidden: self::NOTE, wrongType: self::NOTE_TYPE,
            stored: TextRow::column('SELECT restock_note FROM ordering_order_return WHERE id = :id', ['id' => '{returnId}']));
        // The decision of the staff on a request (docs/features/post-sale/spec.md): the note of the return it registers
        // and the reason of a rejection, both one line like every note of the staff.
        $request = 'POST /api/v1/admin/return-requests/{requestId}/';
        yield TextRow::required($request.'acceptance', $staff, 'returnRequest', 'note', 'Zwrot przyjęty', ['version' => 1, 'note' => null, 'lines' => null],
            empty: 'Notatka jest wymagana.', forbidden: self::NOTE, wrongType: self::NOTE_TYPE,
            stored: TextRow::column('SELECT r.note FROM ordering_order_return r JOIN ordering_return_request q ON q.return_id = r.id WHERE q.id = :id', ['id' => '{requestId}']));
        yield TextRow::required($request.'rejection', $staff, 'returnRequest', 'reason', 'Towar używany', ['version' => 1, 'reason' => null],
            empty: 'Podaj powód odrzucenia.', forbidden: 'Powód odrzucenia zawiera niedozwolone znaki.', wrongType: 'Powód odrzucenia musi być tekstem.',
            stored: TextRow::column('SELECT rejection_reason FROM ordering_return_request WHERE id = :id', ['id' => '{requestId}']));
        // The description of a request of a customer or a guest, several lines allowed; optional for a withdrawal (a
        // complaint needs ten characters, a rule of the request).
        $description = TextRow::column('SELECT description FROM ordering_return_request WHERE order_id = :id ORDER BY sequence DESC LIMIT 1', ['id' => '{orderId}']);
        $lines = ['kind' => 'withdrawal', 'reason' => null, 'description' => null, 'lines' => [['variantId' => '{variantId}', 'quantity' => 1]]];
        yield TextRow::optional('POST /api/v1/orders/{orderId}/return-requests', null, 'deliveredGuestOrder', 'description', 'Ekran pękł', $lines,
            noValue: null, forbidden: 'Opis zawiera niedozwolone znaki.', wrongType: 'Opis musi być tekstem.', stored: $description,
            allowed: ReturnRequest::DESCRIPTION_ALLOWED, headers: ['Order-Access-Token' => '{accessToken}', 'Idempotency-Key' => '{idempotencyKey}']);
        yield TextRow::optional('POST /api/v1/me/orders/{orderId}/return-requests', InputCase::CUSTOMER, 'deliveredCustomerOrder', 'description', 'Ekran pękł', $lines,
            noValue: null, forbidden: 'Opis zawiera niedozwolone znaki.', wrongType: 'Opis musi być tekstem.', stored: $description,
            allowed: ReturnRequest::DESCRIPTION_ALLOWED, headers: ['Idempotency-Key' => '{idempotencyKey}']);
        // An internal note, several lines allowed (docs/features/admin-tools/spec.md, N2); the last one added.
        yield TextRow::required('POST /api/v1/admin/orders/{orderId}/notes', $staff, 'paidOrder', 'text', 'Klient dzwonił', ['text' => null],
            empty: 'Notatka jest wymagana.', forbidden: self::NOTE, wrongType: self::NOTE_TYPE,
            stored: TextRow::column('SELECT text FROM ordering_order_note WHERE order_id = :id ORDER BY created_at DESC, id DESC LIMIT 1', ['id' => '{orderId}']),
            allowed: OrderNote::ALLOWED);
    }

    /**
     * @return iterable<TextRow>
     */
    private static function phrases(): iterable
    {
        $staff = InputCase::STAFF;
        $orders = 'Szukana fraza to numer zamówienia albo tekst od 3 do 100 znaków bez znaków sterujących.';
        $customers = 'Szukana fraza to fragment e-maila albo imienia i nazwiska, od 3 do 100 znaków bez znaków sterujących.';

        yield TextRow::phrase('GET /api/v1/admin/orders', $staff, 'searchedOrder', 'Wierzbięta', $orders, $orders,
            phrase: '{orderName}', record: '{orderId}', items: 'items', id: 'orderId', count: 'total.value');
        yield TextRow::phrase('GET /api/v1/admin/customers', $staff, 'searchedCustomer', 'Szczęsna', $customers, $customers,
            phrase: '{customerName}', record: '{customerId}', items: 'items', id: 'customerId', count: 'total.value');
    }

    /**
     * The cases of a placed order (201) as a change of the order answers them (200).
     *
     * @param list<array{string, string, int, string}> $cases
     *
     * @return list<array{string, string, int, string}>
     */
    public static function changed(array $cases): array
    {
        return array_map(static fn (array $case): array => [$case[0], $case[1], 201 === $case[2] ? 200 : $case[2], $case[3]], $cases);
    }
}
