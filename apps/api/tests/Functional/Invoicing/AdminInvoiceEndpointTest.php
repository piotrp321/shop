<?php

declare(strict_types=1);

namespace App\Tests\Functional\Invoicing;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Backoffice\Application\Security\PermissionCatalog;
use App\Invoicing\Application\Command\CheckKsefStatus;
use App\Invoicing\Application\Command\CorrectInvoiceForReturn;
use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Invoicing\Application\Command\SubmitToKsef;
use App\Invoicing\Infrastructure\Ksef\FakeKsefGateway;
use App\Tests\Functional\Ordering\BackofficeOrderEndpointTestTrait;
use App\Tests\Integration\Invoicing\InvoicingFixture;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;

/**
 * The card of a document in the panel and its actions (docs/features/invoicing/spec.md, F10, F15, F16) on shop_test,
 * rolled back after each test: the copy as issued, the files, the email sent again, the retry in KSeF, the correction
 * of the buyer and the documents of an order; administrators and support only.
 */
final class AdminInvoiceEndpointTest extends WebTestCase
{
    use BackofficeOrderEndpointTestTrait;

    private const string UNKNOWN = '0192f0c4-7c1a-7c4e-9a6e-00000000ffff';

    public function testTheCardShowsTheDocumentAsIssuedWithTheActionsOfItsState(): void
    {
        [$orderId, $invoiceId, $number] = $this->invoicedOrder('customer-1');

        $card = $this->getJson('/api/v1/admin/invoices/'.strtoupper($invoiceId), self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        self::assertMatchesSchema('BackofficeInvoice', $card);
        self::assertSame([$invoiceId, 'invoice', null, $number, 1, $orderId, 'customer-1'], [$card['invoiceId'], $card['kind'], $card['correctionKind'], $card['number'], $card['version'], $card['orderId'], $card['customerId']]);
        self::assertUtc($card['issuedAt']);
        self::assertSame(1_230, $card['totalGross']);
        self::assertSame([['name' => 'Produkt 1, Standard', 'quantity' => 1, 'unitGross' => 1_230, 'rateBp' => 2_300, 'discount' => 0, 'gross' => 1_230]], $card['lines']);
        self::assertSame([['rateBp' => 2_300, 'gross' => 1_230, 'net' => 1_000, 'vat' => 230]], $card['rates']);
        self::assertIsArray($card['buyer']);
        self::assertSame('person', $card['buyer']['type']);
        self::assertIsString($card['buyerEmail']);
        self::assertSame(['status' => 'queued', 'reference' => null, 'number' => null, 'acceptedAt' => null, 'error' => null], $card['ksef']);
        self::assertIsArray($card['related']);
        self::assertCount(1, $card['related']);
        self::assertSame(['downloadUpo' => false, 'retryKsef' => false, 'resendEmail' => true, 'correctBuyer' => true], $card['actions']);
        $read = $this->getJson('/api/v1/admin/invoices/'.$invoiceId, self::staffWithPermissions([PermissionCatalog::FINANCE_INVOICES_VIEW]));
        self::assertSame(['downloadUpo' => false, 'retryKsef' => false, 'resendEmail' => false, 'correctBuyer' => false], $read['actions'], 'a change needs finance.invoices.manage');

        $documents = $this->getJson('/api/v1/admin/orders/'.$orderId.'/invoices', self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertResponseStatusCodeSame(200);
        self::assertMatchesSchema('BackofficeOrderInvoices', $documents);
        self::assertSame($card['related'], $documents['items']);
        self::assertSame(['items' => []], $this->getJson('/api/v1/admin/orders/'.self::UNKNOWN.'/invoices', self::staff([DefaultStaffRoles::ADMINISTRATOR])));
    }

    public function testThePdfAndTheXmlAreAttachmentsNamedAfterTheNumber(): void
    {
        [, $invoiceId, $number] = $this->invoicedOrder();
        $name = str_replace('/', '-', $number);

        $this->client->request('GET', '/api/v1/admin/invoices/'.$invoiceId.'/pdf', server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::staff([DefaultStaffRoles::CUSTOMER_SERVICE])]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('application/pdf', $this->response()->headers->get('Content-Type'));
        self::assertSame('attachment; filename='.$name.'.pdf', $this->response()->headers->get('Content-Disposition'));
        self::assertStringStartsWith('%PDF-', (string) $this->response()->getContent());
        $this->assertPrivateAndNotStored();

        $this->client->request('GET', '/api/v1/admin/invoices/'.$invoiceId.'/xml', server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::staff([DefaultStaffRoles::CUSTOMER_SERVICE])]);
        self::assertResponseStatusCodeSame(200);
        self::assertStringStartsWith('application/xml', (string) $this->response()->headers->get('Content-Type'));
        self::assertSame('attachment; filename='.$name.'.xml', $this->response()->headers->get('Content-Disposition'));
        self::assertStringContainsString('<P_2>'.$number.'</P_2>', (string) $this->response()->getContent());
        $this->assertPrivateAndNotStored();
    }

    public function testTheUpoIsOnlyForADocumentAcceptedInKsef(): void
    {
        [, $invoiceId, $number] = $this->invoicedOrder();

        $this->assertProblem(409, $this->getJson('/api/v1/admin/invoices/'.$invoiceId.'/upo', self::staff([DefaultStaffRoles::CUSTOMER_SERVICE])));

        $this->ksef($invoiceId, rejected: false);
        $card = $this->getJson('/api/v1/admin/invoices/'.$invoiceId, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertIsArray($card['ksef']);
        self::assertSame('accepted', $card['ksef']['status']);
        self::assertIsString($card['ksef']['number']);
        self::assertUtc($card['ksef']['acceptedAt']);
        self::assertIsArray($card['actions']);
        self::assertTrue($card['actions']['downloadUpo']);

        $this->client->request('GET', '/api/v1/admin/invoices/'.$invoiceId.'/upo', server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::staff([DefaultStaffRoles::CUSTOMER_SERVICE])]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame('attachment; filename=UPO-'.str_replace('/', '-', $number).'.xml', $this->response()->headers->get('Content-Disposition'));
        self::assertStringContainsString($card['ksef']['number'], (string) $this->response()->getContent());
    }

    public function testARejectedDocumentIsQueuedAgainAndAnyOtherIsAConflict(): void
    {
        [, $invoiceId] = $this->invoicedOrder();

        $this->assertProblem(409, $this->postJson('/api/v1/admin/invoices/'.$invoiceId.'/ksef-retry', '', self::staff([DefaultStaffRoles::CUSTOMER_SERVICE])));

        $this->ksef($invoiceId, rejected: true);
        $rejected = $this->getJson('/api/v1/admin/invoices/'.$invoiceId, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertIsArray($rejected['ksef']);
        self::assertSame(['code' => FakeKsefGateway::REJECTION_CODE, 'description' => FakeKsefGateway::REJECTION], $rejected['ksef']['error']);
        self::assertIsArray($rejected['actions']);
        self::assertTrue($rejected['actions']['retryKsef']);

        $card = $this->postJson('/api/v1/admin/invoices/'.$invoiceId.'/ksef-retry', '', self::staff([DefaultStaffRoles::ADMINISTRATOR]));

        self::assertResponseStatusCodeSame(200);
        self::assertMatchesSchema('BackofficeInvoice', $card);
        self::assertIsArray($card['ksef']);
        self::assertSame(['queued', null], [$card['ksef']['status'], $card['ksef']['error']]);
        $this->postJson('/api/v1/admin/invoices/'.$invoiceId.'/ksef-retry', '', self::staff([DefaultStaffRoles::ADMINISTRATOR]));
        self::assertResponseStatusCodeSame(409, 'queued once');
    }

    public function testTheEmailGoesAgainToTheBuyerALimitedNumberOfTimes(): void
    {
        [, $invoiceId, $number] = $this->invoicedOrder();
        $email = $this->connection->fetchOne('SELECT buyer_email FROM invoicing_invoice WHERE id = ?', [$invoiceId]);
        self::assertIsString($email);

        $sent = $this->postJson('/api/v1/admin/invoices/'.$invoiceId.'/email', '', self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));

        self::assertResponseStatusCodeSame(200);
        self::assertMatchesSchema('BackofficeInvoiceEmail', $sent);
        self::assertSame(['email' => $email], $sent);
        self::assertEmailCount(1);
        $message = self::getMailerMessage();
        self::assertNotNull($message);
        self::assertEmailHeaderSame($message, 'To', $email);
        self::assertEmailAttachmentCount($message, 1);
        self::assertEmailHeaderSame($message, 'Subject', 'Faktura nr '.$number.' do zamówienia '.$this->orderNumber($invoiceId));

        $this->postJson('/api/v1/admin/invoices/'.strtoupper($invoiceId).'/email', '', self::staff([DefaultStaffRoles::ADMINISTRATOR, DefaultStaffRoles::CUSTOMER_SERVICE], 'ewa'));
        self::assertResponseStatusCodeSame(200, 'the limit of the test environment is 2 per document');
        $this->postJson('/api/v1/admin/invoices/'.$invoiceId.'/email', '', self::staff([DefaultStaffRoles::ADMINISTRATOR], 'piotr'));
        self::assertResponseStatusCodeSame(429, 'per document, whoever sends it and in whatever case of the id');
        self::assertNotNull($this->response()->headers->get('Retry-After'));
    }

    public function testADocumentWithoutTheAddressOfItsBuyerIsNotSent(): void
    {
        [, $invoiceId] = $this->invoicedOrder();
        $this->connection->executeStatement('UPDATE invoicing_invoice SET buyer_email = NULL WHERE id = ?', [$invoiceId]);

        $problem = $this->postJson('/api/v1/admin/invoices/'.$invoiceId.'/email', '', self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));

        $this->assertProblem(422, $problem);
        self::assertSame('Dokument nie ma adresu e-mail nabywcy, więc nie można go wysłać.', $problem['detail']);
        self::assertEmailCount(0);
    }

    public function testTheCorrectionsOfReturnsCarryTheOrdinalOfTheirReturn(): void
    {
        $orderId = InvoicingFixture::shippedOrder($this->connection, [['quantity' => 1, 'unitGross' => 1_230, 'rateBp' => 2_300], ['quantity' => 1, 'unitGross' => 2_100, 'rateBp' => 500]]);
        $this->dispatch(new IssueInvoiceForOrder($orderId));
        foreach ([0, 1] as $position) {
            $this->dispatch(InvoicingFixture::returnOf($this->connection, $orderId, [$position => 1]));
            $this->dispatch(new CorrectInvoiceForReturn($orderId));
        }

        $documents = $this->getJson('/api/v1/admin/orders/'.$orderId.'/invoices', self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));

        self::assertMatchesSchema('BackofficeOrderInvoices', $documents);
        self::assertIsArray($documents['items']);
        self::assertSame([null, 'return', 'return'], array_column($documents['items'], 'correctionKind'));
        self::assertSame([null, 1, 2], array_column($documents['items'], 'returnSequence'), 'the n-th correction of a return is the one of the n-th return');
    }

    public function testCorrectingTheBuyerWithAnotherNipGivesACorrectionToZeroAndANewInvoice(): void
    {
        [$orderId, $invoiceId] = $this->invoicedOrder();
        $body = ['version' => 1, 'type' => 'company', 'name' => 'Firma Żółw sp. z o.o.', 'nip' => '526-025-02-74', 'street' => 'Długa 2', 'postalCode' => '00-951', 'city' => 'Kraków'];

        $card = $this->postJson('/api/v1/admin/invoices/'.$invoiceId.'/buyer-correction', $body, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));

        self::assertResponseStatusCodeSame(200);
        self::assertMatchesSchema('BackofficeInvoice', $card);
        self::assertSame([$invoiceId, 2], [$card['invoiceId'], $card['version']]);
        self::assertIsArray($card['related']);
        self::assertSame(['invoice', 'correction', 'invoice'], array_column($card['related'], 'kind'));
        self::assertSame([null, 'zero', null], array_column($card['related'], 'correctionKind'));
        self::assertIsArray($card['actions']);
        self::assertFalse($card['actions']['correctBuyer'], 'the new invoice is the current one');
        $new = $card['related'][2];
        self::assertIsArray($new);
        self::assertIsString($new['invoiceId']);
        $newCard = $this->getJson('/api/v1/admin/invoices/'.$new['invoiceId'], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertIsArray($newCard['buyer']);
        self::assertSame(['company', '5260250274'], [$newCard['buyer']['type'], $newCard['buyer']['nip']]);
        self::assertIsArray($newCard['actions']);
        self::assertTrue($newCard['actions']['correctBuyer']);
        self::assertCount(3, InvoicingFixture::invoices($this->connection, $orderId));

        $this->postJson('/api/v1/admin/invoices/'.$invoiceId.'/buyer-correction', [...$body, 'version' => 2], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertResponseStatusCodeSame(409, 'not the current invoice any more');
        $this->postJson('/api/v1/admin/invoices/'.$new['invoiceId'].'/buyer-correction', [...$body, 'nip' => null, 'type' => 'person', 'name' => 'Jan Kowalski'], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertResponseStatusCodeSame(200, 'a person on the new invoice');
        $this->postJson('/api/v1/admin/invoices/'.$new['invoiceId'].'/buyer-correction', [...$body, 'type' => 'person', 'nip' => null], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertResponseStatusCodeSame(409, 'the version it saw changed');
        self::assertCount(5, InvoicingFixture::invoices($this->connection, $orderId));
    }

    public function testTheCardGivesTheBuyerAsIssuedAndTheCurrentOneAfterACorrectionOfItsData(): void
    {
        [, $invoiceId] = $this->invoicedOrder();
        $path = '/api/v1/admin/invoices/'.$invoiceId;
        $issued = $this->getJson($path, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertSame($issued['buyer'], $issued['currentBuyer']);

        $this->postJson($path.'/buyer-correction', ['version' => 1, 'type' => 'person', 'name' => 'Jan Kowalski', 'nip' => null, 'street' => 'Krótka 3', 'postalCode' => '00-951', 'city' => 'Kraków'], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertResponseStatusCodeSame(200);
        $card = $this->getJson($path, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));

        self::assertMatchesSchema('BackofficeInvoice', $card);
        self::assertSame($issued['buyer'], $card['buyer']);
        self::assertSame(['type' => 'person', 'name' => 'Jan Kowalski', 'nip' => null, 'street' => 'Krótka 3', 'postalCode' => '00-951', 'city' => 'Kraków', 'country' => 'PL'], $card['currentBuyer']);

        // The removal of the personal data took the invoice, not yet its correction: the card gives no data of the correction.
        $this->connection->executeStatement("UPDATE invoicing_invoice SET personal_data_removed = true, buyer_email = NULL, buyer = CAST('{\"type\":\"removed\",\"name\":\"\",\"nip\":null,\"street\":\"\",\"postalCode\":\"\",\"city\":\"\",\"country\":\"\"}' AS jsonb) WHERE id = ?", [$invoiceId]);
        $removed = $this->getJson($path, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertIsArray($removed['buyer']);
        self::assertSame('removed', $removed['buyer']['type']);
        self::assertSame($removed['buyer'], $removed['currentBuyer']);
    }

    public function testABadCorrectionOfTheBuyerChangesNothing(): void
    {
        [$orderId, $invoiceId] = $this->invoicedOrder();
        $path = '/api/v1/admin/invoices/'.$invoiceId.'/buyer-correction';
        $body = ['version' => 1, 'type' => 'company', 'name' => 'Firma', 'nip' => '5260250274', 'street' => 'Długa 2', 'postalCode' => '00-951', 'city' => 'Kraków'];

        $missing = $body;
        unset($missing['nip']);
        self::assertSame(['nip'], $this->violationPaths(422, $this->postJson($path, $missing, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]))));
        self::assertSame(['version'], $this->violationPaths(422, $this->postJson($path, [...$body, 'version' => '1'], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]))));
        self::assertSame(['version'], $this->violationPaths(422, $this->postJson($path, [...$body, 'version' => 0], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]))));
        self::assertSame(['nip'], $this->violationPaths(422, $this->postJson($path, [...$body, 'nip' => '1234567890'], self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]))));
        $this->assertProblem(400, $this->postJson($path, '{', self::staff([DefaultStaffRoles::CUSTOMER_SERVICE])));
        $this->postJson($path, 'version=1', self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]), 'application/x-www-form-urlencoded');
        self::assertResponseStatusCodeSame(415);

        $this->connection->executeStatement("UPDATE invoicing_invoice SET personal_data_removed = true, buyer_email = NULL, buyer = CAST('{\"type\":\"removed\",\"name\":\"\",\"nip\":null,\"street\":\"\",\"postalCode\":\"\",\"city\":\"\",\"country\":\"\"}' AS jsonb) WHERE id = ?", [$invoiceId]);
        $removed = $this->getJson('/api/v1/admin/invoices/'.$invoiceId, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE]));
        self::assertIsArray($removed['actions']);
        self::assertSame([false, false], [$removed['actions']['correctBuyer'], $removed['actions']['resendEmail']]);
        $this->assertProblem(422, $this->postJson($path, $body, self::staff([DefaultStaffRoles::CUSTOMER_SERVICE])));

        self::assertCount(1, InvoicingFixture::invoices($this->connection, $orderId));
    }

    public function testOnlyAdministratorsAndSupportReachTheInvoices(): void
    {
        [$orderId, $invoiceId] = $this->invoicedOrder();
        $reads = ['', '/pdf', '/xml', '/upo'];
        $writes = ['/email', '/ksef-retry', '/buyer-correction'];

        foreach ([...$reads, ...$writes] as $suffix) {
            $path = '/api/v1/admin/invoices/'.$invoiceId.$suffix;
            $method = \in_array($suffix, $writes, true) ? 'POST' : 'GET';
            $this->client->request($method, $path);
            self::assertResponseStatusCodeSame(401, $path);
            foreach ([[DefaultStaffRoles::WAREHOUSE], [DefaultStaffRoles::MARKETING]] as $roles) {
                $this->client->request($method, $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::staff($roles)]);
                self::assertResponseStatusCodeSame(403, $path.' '.$roles[0]);
            }
            $this->client->request(
                $method,
                '/api/v1/admin/invoices/'.self::UNKNOWN.$suffix,
                server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::staff([DefaultStaffRoles::ADMINISTRATOR]), 'CONTENT_TYPE' => 'application/json'],
                content: '/buyer-correction' === $suffix ? '{"version":1,"type":"person","name":"Jan","nip":null,"street":"Długa 1","postalCode":"00-950","city":"Warszawa"}' : '',
            );
            self::assertResponseStatusCodeSame(404, 'unknown '.$suffix);
            $this->client->request($method, '/api/v1/admin/invoices/not-a-uuid'.$suffix, server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::staff([DefaultStaffRoles::ADMINISTRATOR])]);
            self::assertResponseStatusCodeSame(404, 'not a uuid '.$suffix);
        }
        foreach (['/api/v1/admin/invoices', '/api/v1/admin/orders/'.$orderId.'/invoices'] as $path) {
            $this->client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::staff([DefaultStaffRoles::WAREHOUSE, DefaultStaffRoles::MARKETING])]);
            self::assertResponseStatusCodeSame(403, $path);
            $this->client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::staff([DefaultStaffRoles::ADMINISTRATOR])]);
            self::assertResponseStatusCodeSame(200, $path);
        }
    }

    /**
     * @return array{string, string, string} the order, its invoice and the number of the invoice
     */
    private function invoicedOrder(?string $customerId = null): array
    {
        $orderId = InvoicingFixture::shippedOrder($this->connection, customerId: $customerId);
        $this->dispatch(new IssueInvoiceForOrder($orderId));
        $invoice = InvoicingFixture::invoices($this->connection, $orderId)[0];
        self::assertIsString($invoice['id']);
        self::assertIsString($invoice['number']);

        return [$orderId, $invoice['id'], $invoice['number']];
    }

    /**
     * Sends the document to the fake KSeF and lets it end the processing: accepted, or rejected when simulated.
     */
    private function ksef(string $invoiceId, bool $rejected): void
    {
        $this->connection->executeStatement('UPDATE configuration_shop_settings SET ksef_simulate_rejections = ?', [$rejected ? 'true' : 'false']);
        $bus = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);
        // The messages of KSeF are routed to `scheduled`: handled at once here, as a worker does.
        $bus->dispatch(new Envelope(new SubmitToKsef($invoiceId), [new ReceivedStamp('scheduled')]));
        // The fake decides by the moment of the sending in the reference: moving it back ends the processing at once.
        $this->connection->executeStatement("UPDATE invoicing_invoice SET ksef_reference = '20260101000000' || substr(ksef_reference, 15) WHERE id = ?", [$invoiceId]);
        $bus->dispatch(new Envelope(new CheckKsefStatus($invoiceId), [new ReceivedStamp('scheduled')]));
        $this->connection->executeStatement('UPDATE configuration_shop_settings SET ksef_simulate_rejections = false');
        $this->entityManager->clear();
    }

    private function orderNumber(string $invoiceId): string
    {
        $number = $this->connection->fetchOne('SELECT order_number FROM invoicing_invoice WHERE id = ?', [$invoiceId]);
        self::assertIsString($number);

        return $number;
    }
}
