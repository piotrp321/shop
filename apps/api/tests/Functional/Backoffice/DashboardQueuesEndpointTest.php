<?php

declare(strict_types=1);

namespace App\Tests\Functional\Backoffice;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineCategoryRepository;
use App\Catalog\Infrastructure\Persistence\Doctrine\DoctrineProductRepository;
use App\Catalog\Infrastructure\SystemClock;
use App\Invoicing\Application\Command\IssueInvoiceForOrder;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ProductFactory;
use App\Tests\Integration\Invoicing\InvoicingFixture;
use App\Tests\Integration\Ordering\BackofficeOrderFixture;
use App\Tests\Integration\Payment\StoredPaymentFixture;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Test\Factories;

/**
 * The queues of the dashboard per role (the voters of the modules that own them decide), with counts that stop at
 * 1000, the estimated number of products, and the schema of the exported specification. On shop_test, rolled back
 * after each test.
 */
final class DashboardQueuesEndpointTest extends WebTestCase
{
    use Factories;
    use GrantsStaffAccess;

    private const array QUEUES = ['paidToShip', 'awaitingPayment', 'pendingRefunds', 'overdueRefunds', 'outOfStockVariants', 'lowStockVariants', 'productsWithoutImages', 'paymentRefunds', 'pendingReviews', 'rejectedInKsef', 'returnRequests', 'overdueComplaints'];

    private KernelBrowser $client;
    private Connection $connection;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $entityManager = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entityManager);
        $this->entityManager = $entityManager;
        $this->connection = $entityManager->getConnection();
        BackofficeOrderFixture::noOrders($this->connection);
        StoredPaymentFixture::noPayments($this->connection);
        $this->connection->executeStatement('DELETE FROM inventory_stock_movement');
        $this->connection->executeStatement('DELETE FROM inventory_stock_item');
        $this->connection->executeStatement('DELETE FROM review_product_review');
    }

    /**
     * @return iterable<string, array{list<string>, array<string, ?array{value: int, capped: bool}>}> the roles and the queues they see; the rest is null
     */
    public static function roles(): iterable
    {
        $count = static fn (int $value): array => ['value' => $value, 'capped' => false];

        yield 'admin' => [[DefaultStaffRoles::ADMINISTRATOR], [
            'paidToShip' => $count(3), 'awaitingPayment' => $count(2), 'pendingRefunds' => $count(2), 'overdueRefunds' => $count(1),
            'outOfStockVariants' => $count(3), 'lowStockVariants' => $count(2), 'productsWithoutImages' => $count(2), 'paymentRefunds' => $count(2), 'pendingReviews' => $count(2),
            'rejectedInKsef' => $count(2), 'returnRequests' => $count(2), 'overdueComplaints' => $count(1),
        ]];
        yield 'support' => [[DefaultStaffRoles::CUSTOMER_SERVICE], [
            'paidToShip' => $count(3), 'awaitingPayment' => $count(2), 'pendingRefunds' => $count(2), 'overdueRefunds' => $count(1), 'paymentRefunds' => $count(2), 'rejectedInKsef' => $count(2),
            'returnRequests' => $count(2), 'overdueComplaints' => $count(1),
        ]];
        yield 'warehouse' => [[DefaultStaffRoles::WAREHOUSE], [
            'paidToShip' => $count(3), 'outOfStockVariants' => $count(3), 'lowStockVariants' => $count(2), 'returnRequests' => $count(2), 'overdueComplaints' => $count(1),
        ]];
        yield 'marketing' => [[DefaultStaffRoles::MARKETING], ['productsWithoutImages' => $count(2), 'pendingReviews' => $count(2)]];
        yield 'support and marketing' => [[DefaultStaffRoles::CUSTOMER_SERVICE, DefaultStaffRoles::MARKETING], [
            'paidToShip' => $count(3), 'awaitingPayment' => $count(2), 'pendingRefunds' => $count(2), 'overdueRefunds' => $count(1), 'productsWithoutImages' => $count(2), 'paymentRefunds' => $count(2), 'pendingReviews' => $count(2),
            'rejectedInKsef' => $count(2), 'returnRequests' => $count(2), 'overdueComplaints' => $count(1),
        ]];
    }

    /**
     * @param list<string>                                    $roles
     * @param array<string, ?array{value: int, capped: bool}> $visible
     */
    #[DataProvider('roles')]
    public function testEveryRoleSeesExactlyItsQueuesAndNullForTheOthers(array $roles, array $visible): void
    {
        $this->seed();

        $body = $this->dashboard(self::staffWithRoles($roles));

        $expected = array_fill_keys(self::QUEUES, null);
        foreach ($visible as $queue => $count) {
            $expected[$queue] = $count;
        }
        self::assertSame($expected, $body['queues']);
    }

    public function testACountAboveTheLimitOfTheDashboardIsCappedAt1000(): void
    {
        $this->seed();
        // 1 001 more orders awaiting payment and 1 001 more variants with a low stock.
        $this->connection->executeStatement(
            <<<'SQL'
                INSERT INTO ordering_order (
                    id, number, status, owner_type, customer_id, access_token, email, full_name, phone, street, postal_code, city, country, currency,
                    total_net, total_vat, total_gross, idempotency_key, request_fingerprint, placed_at, payment_deadline, payment_state, version
                )
                SELECT gen_random_uuid(), 'R-9'||n, 'new', 'guest', NULL, substr(md5('t'||n)||md5('u'||n), 1, 43), 'a'||n||'@example.com', 'Jan Kowalski',
                       '+48600100200', 'Długa 1', '00-950', 'Warszawa', 'PL', 'PLN', 1000, 0, 1000, 'many-'||n, repeat('a', 64), now(), now() + interval '30 minutes', 'awaiting', 1
                FROM generate_series(1, 1001) n
                SQL,
        );
        $this->connection->executeStatement(
            'INSERT INTO inventory_stock_item (variant_id, product_id, physical, reserved, version, updated_at) SELECT gen_random_uuid(), gen_random_uuid(), 3, 0, 1, now() FROM generate_series(1, 1001)',
        );

        $queues = $this->dashboard(TestTokenFactory::staff(['admin']))['queues'];

        self::assertIsArray($queues);
        self::assertSame(['value' => 1000, 'capped' => true], $queues['awaitingPayment']);
        self::assertSame(['value' => 1000, 'capped' => true], $queues['lowStockVariants']);
        self::assertSame(['value' => 3, 'capped' => false], $queues['paidToShip']);
        self::assertSame(['value' => 3, 'capped' => false], $queues['outOfStockVariants']);
    }

    public function testExactlyTheLimitIsNotCapped(): void
    {
        $this->connection->executeStatement(
            'INSERT INTO inventory_stock_item (variant_id, product_id, physical, reserved, version, updated_at) SELECT gen_random_uuid(), gen_random_uuid(), 3, 0, 1, now() FROM generate_series(1, 1000)',
        );

        $queues = $this->dashboard(self::staffWithRoles([DefaultStaffRoles::WAREHOUSE]))['queues'];

        self::assertIsArray($queues);
        self::assertSame(['value' => 1000, 'capped' => false], $queues['lowStockVariants']);
    }

    public function testTheProductCountIsTheEstimateOfTheDatabaseMarkedAsEstimated(): void
    {
        $this->seed();

        $catalog = $this->dashboard(self::staffWithRoles([DefaultStaffRoles::CUSTOMER_SERVICE]))['catalog'];

        self::assertSame(['productCount' => ['value' => 3, 'estimated' => true], 'categoryCount' => 2], $catalog);
    }

    public function testResponseMatchesTheQueuesSchemaOfTheExportedSpecification(): void
    {
        $body = $this->dashboard(TestTokenFactory::staff(['admin']));

        $spec = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/openapi-admin.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);
        self::assertIsArray($spec['components']);
        $schemas = $spec['components']['schemas'];
        self::assertIsArray($schemas);
        self::assertIsArray($schemas['DashboardQueuesResponse']);
        self::assertIsArray($schemas['DashboardQueuesResponse']['properties']);
        self::assertIsArray($body['queues']);
        self::assertEqualsCanonicalizing(array_keys($schemas['DashboardQueuesResponse']['properties']), array_keys($body['queues']));
        self::assertEqualsCanonicalizing(self::QUEUES, array_keys($body['queues']));
        self::assertIsArray($schemas['DashboardCatalogResponse']);
        self::assertIsArray($schemas['DashboardCatalogResponse']['properties']);
        self::assertIsArray($body['catalog']);
        self::assertEqualsCanonicalizing(array_keys($schemas['DashboardCatalogResponse']['properties']), array_keys($body['catalog']));
    }

    /**
     * Paid 3, new 2; refunds: a pending one overdue, a pending one in the future and a completed one; stock: 3 variants
     * out of stock (one by its reservation), 2 low (one by its reservation), one in stock, one out of stock without its
     * product (belongs to no queue); products: 3, two of them without images; payments: two refunds to do, one done and
     * one payment without a refund.
     */
    private function seed(): void
    {
        foreach (['R-100001', 'R-100002', 'R-100003'] as $number) {
            BackofficeOrderFixture::order($this->connection, 'paid', '-2 days', $number);
        }
        foreach (['R-100004', 'R-100005'] as $number) {
            BackofficeOrderFixture::order($this->connection, 'new', '-1 hour', $number);
        }
        BackofficeOrderFixture::order($this->connection, 'returned', '-20 days', 'R-100006', refundDueAt: self::at('-2 days'));
        BackofficeOrderFixture::order($this->connection, 'returned', '-3 days', 'R-100007', refundDueAt: self::at('+5 days'));
        BackofficeOrderFixture::order($this->connection, 'returned', '-20 days', 'R-100008', refundDueAt: self::at('-6 days'), refundCompletedAt: self::at('-5 days'));
        $delivered = BackofficeOrderFixture::order($this->connection, 'delivered', '-10 days', 'R-100009');
        // Two requests waiting for a decision, one a complaint past the term of its answer, and one decided.
        foreach ([['submitted', 'withdrawal', '-1 hour'], ['submitted', 'complaint', '-30 days'], ['rejected', 'complaint', '-30 days']] as $sequence => [$status, $kind, $submittedAt]) {
            $id = (string) Uuid::v7();
            $decided = 'submitted' !== $status;
            $this->connection->insert('ordering_return_request', [
                'id' => $id, 'order_id' => $delivered, 'sequence' => $sequence + 1, 'kind' => $kind,
                'reason' => 'complaint' === $kind ? 'damaged' : null, 'description' => 'complaint' === $kind ? 'Ekran pękł po tygodniu' : null,
                'lines' => json_encode([['variantId' => (string) Uuid::v7(), 'quantity' => 1]], \JSON_THROW_ON_ERROR),
                'submitted_at' => self::at($submittedAt), 'idempotency_key' => 'key-'.$id, 'request_fingerprint' => str_repeat('a', 64), 'status' => $status,
                'decided_at' => $decided ? self::at('-1 day') : null, 'decided_by_staff_id' => $decided ? 'kc-staff-1' : null, 'decided_by_username' => $decided ? 'anna' : null,
                'rejection_reason' => $decided ? 'Ślady używania' : null,
            ]);
        }
        StoredPaymentFixture::payment($this->connection, $delivered, refund: ['duplicate', self::at('-1 hour')]);
        StoredPaymentFixture::payment($this->connection, $delivered, refund: ['order_cancelled', self::at('-2 hours')]);
        StoredPaymentFixture::payment($this->connection, $delivered, refund: ['paid_after_deadline', self::at('-3 hours')], completion: [self::at('-1 hour'), 'anna', null]);
        StoredPaymentFixture::payment($this->connection, $delivered);

        foreach ([[0, 0, true], [4, 4, true], [9, 9, true], [3, 0, true], [8, 5, true], [20, 0, true], [0, 0, false]] as [$physical, $reserved, $withProduct]) {
            $this->connection->executeStatement(
                'INSERT INTO inventory_stock_item (variant_id, product_id, physical, reserved, version, updated_at) VALUES (?, ?, ?, ?, 1, now())',
                [(string) Uuid::v7(), $withProduct ? (string) Uuid::v7() : null, $physical, $reserved],
            );
        }

        $categories = new DoctrineCategoryRepository($this->entityManager, new SystemClock());
        $products = new DoctrineProductRepository($this->entityManager);
        $sport = CategoryFactory::createOne(['name' => 'Sport']);
        $categories->save($sport);
        $shoes = CategoryFactory::createOne(['name' => 'Buty', 'parent' => $sport]);
        $categories->save($shoes);
        $products->save(ProductFactory::createOne(['mainCategory' => $shoes, 'imageAlts' => ['Front']]), null, null, new \DateTimeImmutable());
        $products->save(ProductFactory::createOne(['mainCategory' => $shoes]), null, null, new \DateTimeImmutable());
        $products->save(ProductFactory::createOne(['mainCategory' => $sport]), null, null, new \DateTimeImmutable());
        $this->connection->executeStatement('ANALYZE catalog_product');

        // Two reviews waiting for moderation and one published.
        foreach (['pending', 'pending', 'approved'] as $status) {
            $this->connection->executeStatement(
                "INSERT INTO review_product_review (id, product_id, customer_id, author_name, rating, status, submitted_at, moderated_at, moderated_by) VALUES (?, ?, 'kc-customer', 'Jan K.', 5, ?, now(), ?, ?)",
                [(string) Uuid::v7(), (string) Uuid::v7(), $status, 'pending' === $status ? null : self::at('now'), 'pending' === $status ? null : 'kc-staff'],
            );
        }

        // Two documents rejected in KSeF and one never sent (their orders are shipped: in no queue of the orders).
        $commands = self::getContainer()->get('command.bus');
        self::assertInstanceOf(MessageBusInterface::class, $commands);
        foreach (['rejected', 'rejected', 'off'] as $state) {
            $orderId = InvoicingFixture::shippedOrder($this->connection);
            $commands->dispatch(new IssueInvoiceForOrder($orderId));
            $this->connection->executeStatement('UPDATE invoicing_invoice SET ksef_status = ? WHERE order_id = ?', [$state, $orderId]);
        }
    }

    private static function at(string $relative): string
    {
        return new \DateTimeImmutable($relative)->format('Y-m-d H:i:sP');
    }

    /**
     * @return array<string, mixed>
     */
    private function dashboard(string $token): array
    {
        $this->client->request('GET', '/api/v1/admin/dashboard', server: ['HTTP_AUTHORIZATION' => 'Bearer '.$token]);
        self::assertResponseStatusCodeSame(200);
        $data = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }
}
