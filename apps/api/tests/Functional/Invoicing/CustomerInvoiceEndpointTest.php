<?php

declare(strict_types=1);

namespace App\Tests\Functional\Invoicing;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Tests\Integration\Invoicing\InvoicingFixture;
use App\Tests\Support\Contract\ApiContract;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * GET /api/v1/me/orders/{orderId}/invoices and GET /api/v1/me/invoices/{invoiceId}/pdf (docs/features/invoicing/spec.md,
 * F13), on PostgreSQL (shop_test, rolled back after each test): only the customer of the order sees its documents, and
 * a document of anybody else is the same 404 as an unknown one.
 */
final class CustomerInvoiceEndpointTest extends WebTestCase
{
    use GrantsStaffAccess;
    private const string OTHER_CUSTOMER = 'another-customer';

    private KernelBrowser $client;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $this->connection = $connection;
    }

    public function testTheCustomerListsTheDocumentsOfTheirOrderAndDownloadsThePdf(): void
    {
        $orderId = $this->invoicedOrder(TestTokenFactory::CUSTOMER_ID);
        [$invoice] = InvoicingFixture::invoices($this->connection, $orderId);
        \assert(\is_string($invoice['id']) && \is_string($invoice['number']));

        $list = $this->json('/api/v1/me/orders/'.$orderId.'/invoices', TestTokenFactory::customer());

        self::assertResponseStatusCodeSame(200);
        $this->assertPrivateAndNotStored();
        $issuedAt = \is_array($list[0] ?? null) ? ($list[0]['issuedAt'] ?? null) : null;
        self::assertIsString($issuedAt);
        self::assertStringEndsWith('+00:00', $issuedAt);
        self::assertSame([[
            'invoiceId' => $invoice['id'],
            'kind' => 'invoice',
            'number' => $invoice['number'],
            'issuedAt' => $issuedAt,
            'totalGross' => 1_230,
            'currency' => 'PLN',
            'correctedInvoiceId' => null,
        ]], $list);

        $this->client->request('GET', '/api/v1/me/invoices/'.$invoice['id'].'/pdf', server: ['HTTP_AUTHORIZATION' => 'Bearer '.TestTokenFactory::customer()]);

        self::assertResponseStatusCodeSame(200);
        $response = $this->client->getResponse();
        self::assertSame('application/pdf', $response->headers->get('Content-Type'));
        self::assertSame('attachment; filename='.str_replace('/', '-', $invoice['number']).'.pdf', $response->headers->get('Content-Disposition'));
        $this->assertPrivateAndNotStored();
        self::assertStringStartsWith('%PDF-', (string) $response->getContent());

        $this->client->request('GET', '/api/v1/me/invoices/'.strtoupper($invoice['id']).'/pdf', server: ['HTTP_AUTHORIZATION' => 'Bearer '.TestTokenFactory::customer()]);
        self::assertResponseStatusCodeSame(200, 'the id in upper case is the same document');
    }

    public function testDocumentsOfAnotherCustomerOrAGuestAreTheSameAsUnknownOnes(): void
    {
        $other = $this->invoicedOrder(self::OTHER_CUSTOMER);
        $guest = $this->invoicedOrder(null);
        $ids = [];
        foreach ([$other, $guest] as $orderId) {
            self::assertSame([], $this->json('/api/v1/me/orders/'.$orderId.'/invoices', TestTokenFactory::customer()));
            self::assertResponseStatusCodeSame(200);
            $id = InvoicingFixture::invoices($this->connection, $orderId)[0]['id'];
            \assert(\is_string($id));
            $ids[] = $id;
        }
        ApiContract::acceptNonCanonicalInput('an id that is no UUID is answered like an unknown order');
        self::assertSame([], $this->json('/api/v1/me/orders/not-a-uuid/invoices', TestTokenFactory::customer()));

        $unknown = $this->json('/api/v1/me/invoices/0192f0c4-7c1a-7c4e-9a6e-00000000ffff/pdf', TestTokenFactory::customer());
        self::assertResponseStatusCodeSame(404);
        self::assertIsString($unknown['detail']);
        foreach ([...$ids, strtoupper($ids[0]), 'not-a-uuid'] as $id) {
            $problem = $this->json('/api/v1/me/invoices/'.$id.'/pdf', TestTokenFactory::customer());
            self::assertResponseStatusCodeSame(404);
            self::assertSame($unknown['detail'], $problem['detail'], $id);
            $this->assertPrivateAndNotStored();
        }
    }

    public function testBothRoutesNeedACustomerToken(): void
    {
        $orderId = $this->invoicedOrder(TestTokenFactory::CUSTOMER_ID);
        $id = InvoicingFixture::invoices($this->connection, $orderId)[0]['id'];
        \assert(\is_string($id));

        foreach (['/api/v1/me/orders/'.$orderId.'/invoices', '/api/v1/me/invoices/'.$id.'/pdf'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(401, $path);
            $this->client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.self::staffWithRoles([DefaultStaffRoles::CUSTOMER_SERVICE])]);
            self::assertResponseStatusCodeSame(401, $path.' with a token of the backoffice realm');
        }
    }

    public function testDownloadsAreLimitedPerAccount(): void
    {
        $orderId = $this->invoicedOrder(TestTokenFactory::CUSTOMER_ID);
        $id = InvoicingFixture::invoices($this->connection, $orderId)[0]['id'];
        \assert(\is_string($id));
        $path = '/api/v1/me/invoices/'.$id.'/pdf';

        for ($n = 0; $n < 5; ++$n) {
            $this->client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.TestTokenFactory::customer(), 'REMOTE_ADDR' => '10.0.0.'.($n + 1)]);
            self::assertResponseStatusCodeSame(200);
        }
        $this->client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.TestTokenFactory::customer(), 'REMOTE_ADDR' => '10.0.0.99']);

        self::assertResponseStatusCodeSame(429, 'another address does not reset the limit of the account');
        self::assertNotNull($this->client->getResponse()->headers->get('Retry-After'));
    }

    private function invoicedOrder(?string $customerId): string
    {
        $orderId = InvoicingFixture::shippedOrder($this->connection, customerId: $customerId);
        $bus = self::getContainer()->get('command.bus');
        \assert($bus instanceof MessageBusInterface);
        $bus->dispatch(new IssueInvoiceForOrder($orderId));

        return $orderId;
    }

    /**
     * @return array<mixed>
     */
    private function json(string $path, string $token): array
    {
        $this->client->request('GET', $path, server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    private function assertPrivateAndNotStored(): void
    {
        $directives = array_map(trim(...), explode(',', (string) $this->client->getResponse()->headers->get('Cache-Control')));
        self::assertEqualsCanonicalizing(['private', 'no-store'], $directives);
    }
}
