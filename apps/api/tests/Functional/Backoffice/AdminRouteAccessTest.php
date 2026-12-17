<?php

declare(strict_types=1);

namespace App\Tests\Functional\Backoffice;

use App\Backoffice\Application\Access\DefaultStaffRoles;
use App\Backoffice\Application\Security\PermissionCatalog as P;
use App\Tests\Support\Security\GrantsStaffAccess;
use App\Tests\Support\Security\TestTokenFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Every route of the panel API, taken from the router at runtime, is on the closed list ROUTES with the permission of
 * the catalog it needs (docs/features/staff-rbac/spec.md, "Wymuszanie w API"). The exceptions: GET /api/v1/admin/me
 * answers a member without any permission, so the panel can tell them they have none; the profile avatar and the
 * notifications need only some permission (ROLE_STAFF); exports and imports check the permission of the type of the
 * job (TransferAccess, tested with the exports and imports). A new panel route fails this test until it is listed.
 */
final class AdminRouteAccessTest extends WebTestCase
{
    use GrantsStaffAccess;

    /** The route answers a member without any permission. */
    private const string NO_PERMISSION = 'no permission';

    /** The route needs some permission (ROLE_STAFF), none in particular. */
    private const string ANY_PERMISSION = 'any permission';

    /** The route needs some permission; the job needs the permission of its type (TransferAccess). */
    private const string BY_TRANSFER_TYPE = 'by the type of the job';

    /**
     * Method and path => the permission the route needs, or one of the exceptions above.
     */
    private const array ROUTES = [
        'GET /api/v1/admin/audit-entries' => P::SYSTEM_AUDIT_VIEW,
        'GET /api/v1/admin/audit-entries/{id}' => P::SYSTEM_AUDIT_VIEW,
        'GET /api/v1/admin/categories' => P::CATALOG_PRODUCTS_VIEW,
        'POST /api/v1/admin/categories' => P::CATALOG_CATEGORIES_MANAGE,
        'DELETE /api/v1/admin/categories/{id}' => P::CATALOG_CATEGORIES_MANAGE,
        'PUT /api/v1/admin/categories/{id}' => P::CATALOG_CATEGORIES_MANAGE,
        'POST /api/v1/admin/categories/{id}/move' => P::CATALOG_CATEGORIES_MANAGE,
        'GET /api/v1/admin/content/banners' => P::MARKETING_CONTENT_MANAGE,
        'POST /api/v1/admin/content/banners' => P::MARKETING_CONTENT_MANAGE,
        'DELETE /api/v1/admin/content/banners/{id}' => P::MARKETING_CONTENT_MANAGE,
        'GET /api/v1/admin/content/banners/{id}' => P::MARKETING_CONTENT_MANAGE,
        'PUT /api/v1/admin/content/banners/{id}' => P::MARKETING_CONTENT_MANAGE,
        'GET /api/v1/admin/content/featured-categories' => P::MARKETING_CONTENT_MANAGE,
        'PUT /api/v1/admin/content/featured-categories' => P::MARKETING_CONTENT_MANAGE,
        'GET /api/v1/admin/content/home-sections' => P::MARKETING_CONTENT_MANAGE,
        'POST /api/v1/admin/content/home-sections' => P::MARKETING_CONTENT_MANAGE,
        'DELETE /api/v1/admin/content/home-sections/{id}' => P::MARKETING_CONTENT_MANAGE,
        'GET /api/v1/admin/content/home-sections/{id}' => P::MARKETING_CONTENT_MANAGE,
        'PUT /api/v1/admin/content/home-sections/{id}' => P::MARKETING_CONTENT_MANAGE,
        'GET /api/v1/admin/content/pages' => P::MARKETING_CONTENT_MANAGE,
        'GET /api/v1/admin/content/pages/{slug}' => P::MARKETING_CONTENT_MANAGE,
        'PUT /api/v1/admin/content/pages/{slug}' => P::MARKETING_CONTENT_MANAGE,
        'GET /api/v1/admin/customers' => P::CUSTOMERS_VIEW,
        'GET /api/v1/admin/customers/{customerId}' => P::CUSTOMERS_VIEW,
        'GET /api/v1/admin/customers/{customerId}/billing-details' => P::CUSTOMERS_VIEW,
        'GET /api/v1/admin/dashboard' => self::ANY_PERMISSION,
        'GET /api/v1/admin/delivery-methods' => P::SYSTEM_DELIVERY_METHODS_VIEW,
        'POST /api/v1/admin/delivery-methods' => P::SYSTEM_DELIVERY_METHODS_MANAGE,
        'GET /api/v1/admin/pickup-points' => P::ORDERS_EDIT,
        'GET /api/v1/admin/delivery-methods/{id}' => P::SYSTEM_DELIVERY_METHODS_MANAGE,
        'PUT /api/v1/admin/delivery-methods/{id}' => P::SYSTEM_DELIVERY_METHODS_MANAGE,
        'GET /api/v1/admin/discount-codes' => P::MARKETING_DISCOUNT_CODES_MANAGE,
        'POST /api/v1/admin/discount-codes' => P::MARKETING_DISCOUNT_CODES_MANAGE,
        'GET /api/v1/admin/discount-codes/{id}' => P::MARKETING_DISCOUNT_CODES_MANAGE,
        'PUT /api/v1/admin/discount-codes/{id}' => P::MARKETING_DISCOUNT_CODES_MANAGE,
        'GET /api/v1/admin/exports' => self::BY_TRANSFER_TYPE,
        'POST /api/v1/admin/exports' => self::BY_TRANSFER_TYPE,
        'DELETE /api/v1/admin/exports/{id}' => self::BY_TRANSFER_TYPE,
        'GET /api/v1/admin/exports/{id}' => self::BY_TRANSFER_TYPE,
        'POST /api/v1/admin/exports/{id}/cancel' => self::BY_TRANSFER_TYPE,
        'POST /api/v1/admin/exports/{id}/download' => self::BY_TRANSFER_TYPE,
        'GET /api/v1/admin/filterable-parameters' => P::CATALOG_PRODUCTS_VIEW,
        'POST /api/v1/admin/filterable-parameters' => P::CATALOG_PRODUCTS_MANAGE,
        'DELETE /api/v1/admin/filterable-parameters/{name}' => P::CATALOG_PRODUCTS_MANAGE,
        'GET /api/v1/admin/imports' => self::BY_TRANSFER_TYPE,
        'POST /api/v1/admin/imports' => self::BY_TRANSFER_TYPE,
        'GET /api/v1/admin/imports/templates/{type}' => self::BY_TRANSFER_TYPE,
        'DELETE /api/v1/admin/imports/{id}' => self::BY_TRANSFER_TYPE,
        'GET /api/v1/admin/imports/{id}' => self::BY_TRANSFER_TYPE,
        'POST /api/v1/admin/imports/{id}/approve' => self::BY_TRANSFER_TYPE,
        'POST /api/v1/admin/imports/{id}/cancel' => self::BY_TRANSFER_TYPE,
        'POST /api/v1/admin/imports/{id}/complete' => self::BY_TRANSFER_TYPE,
        'POST /api/v1/admin/imports/{id}/errors/download' => self::BY_TRANSFER_TYPE,
        'POST /api/v1/admin/imports/{id}/parts' => self::BY_TRANSFER_TYPE,
        'GET /api/v1/admin/invoices' => P::FINANCE_INVOICES_VIEW,
        'GET /api/v1/admin/invoices/{invoiceId}' => P::FINANCE_INVOICES_VIEW,
        'POST /api/v1/admin/invoices/{invoiceId}/buyer-correction' => P::FINANCE_INVOICES_MANAGE,
        'POST /api/v1/admin/invoices/{invoiceId}/email' => P::FINANCE_INVOICES_MANAGE,
        'POST /api/v1/admin/invoices/{invoiceId}/ksef-retry' => P::FINANCE_INVOICES_MANAGE,
        'GET /api/v1/admin/invoices/{invoiceId}/pdf' => P::FINANCE_INVOICES_VIEW,
        'GET /api/v1/admin/invoices/{invoiceId}/upo' => P::FINANCE_INVOICES_VIEW,
        'GET /api/v1/admin/invoices/{invoiceId}/xml' => P::FINANCE_INVOICES_VIEW,
        'GET /api/v1/admin/me' => self::NO_PERMISSION,
        'GET /api/v1/admin/notifications' => self::ANY_PERMISSION,
        'POST /api/v1/admin/notifications/read-all' => self::ANY_PERMISSION,
        'GET /api/v1/admin/notifications/unread' => self::ANY_PERMISSION,
        'GET /api/v1/admin/orders' => P::ORDERS_VIEW,
        'GET /api/v1/admin/orders/queues' => P::ORDERS_VIEW,
        'GET /api/v1/admin/orders/{orderId}' => P::ORDERS_VIEW,
        'GET /api/v1/admin/orders/{orderId}/invoices' => P::FINANCE_INVOICES_VIEW,
        'POST /api/v1/admin/orders/{orderId}/notes' => P::ORDERS_VIEW,
        'GET /api/v1/admin/orders/{orderId}/payments' => P::ORDERS_VIEW,
        'POST /api/v1/admin/orders/{orderId}/refund-completion' => P::FINANCE_REFUNDS_MANAGE,
        'POST /api/v1/admin/orders/{orderId}/return-quote' => P::ORDERS_VIEW,
        'POST /api/v1/admin/orders/{orderId}/return-restock' => P::ORDERS_RESTOCK,
        'POST /api/v1/admin/orders/{orderId}/status-changes' => P::ORDERS_VIEW,
        'PUT /api/v1/admin/orders/{orderId}/tracking-number' => P::ORDERS_FULFIL,
        'PUT /api/v1/admin/orders/{orderId}/details' => P::ORDERS_EDIT,
        'GET /api/v1/admin/payment-refunds' => P::FINANCE_REFUNDS_MANAGE,
        'POST /api/v1/admin/payment-refunds/{paymentId}/completion' => P::FINANCE_REFUNDS_MANAGE,
        'GET /api/v1/admin/permissions' => P::STAFF_VIEW,
        'GET /api/v1/admin/prices' => P::PRICING_PRICES_VIEW,
        'POST /api/v1/admin/product-images' => P::CATALOG_PRODUCTS_MANAGE,
        'GET /api/v1/admin/product-images/limits' => P::CATALOG_PRODUCTS_MANAGE,
        'GET /api/v1/admin/products' => P::CATALOG_PRODUCTS_VIEW,
        'POST /api/v1/admin/products' => P::CATALOG_PRODUCTS_MANAGE,
        'GET /api/v1/admin/products/{id}' => P::CATALOG_PRODUCTS_VIEW,
        'PUT /api/v1/admin/products/{id}' => P::CATALOG_PRODUCTS_MANAGE,
        'POST /api/v1/admin/products/{id}/publish' => P::CATALOG_PRODUCTS_MANAGE,
        'GET /api/v1/admin/products/{id}/search-status' => P::CATALOG_PRODUCTS_VIEW,
        'POST /api/v1/admin/products/{id}/unpublish' => P::CATALOG_PRODUCTS_MANAGE,
        'DELETE /api/v1/admin/profile/avatar' => self::ANY_PERMISSION,
        'POST /api/v1/admin/profile/avatar' => self::ANY_PERMISSION,
        'GET /api/v1/admin/promotions' => P::MARKETING_PROMOTIONS_MANAGE,
        'POST /api/v1/admin/promotions' => P::MARKETING_PROMOTIONS_MANAGE,
        'DELETE /api/v1/admin/promotions/{id}' => P::MARKETING_PROMOTIONS_MANAGE,
        'GET /api/v1/admin/promotions/{id}' => P::MARKETING_PROMOTIONS_MANAGE,
        'PUT /api/v1/admin/promotions/{id}' => P::MARKETING_PROMOTIONS_MANAGE,
        'GET /api/v1/admin/reports/sales' => P::REPORTS_SALES_VIEW,
        'GET /api/v1/admin/reservations/{reservationKey}/picking-plan' => P::INVENTORY_STOCK_VIEW,
        'GET /api/v1/admin/return-requests' => P::RETURNS_VIEW,
        'GET /api/v1/admin/return-requests/{requestId}' => P::RETURNS_VIEW,
        'POST /api/v1/admin/return-requests/{requestId}/acceptance' => P::RETURNS_DECIDE,
        'POST /api/v1/admin/return-requests/{requestId}/rejection' => P::RETURNS_DECIDE,
        'GET /api/v1/admin/reviews' => P::CATALOG_REVIEWS_MODERATE,
        'GET /api/v1/admin/reviews/summary' => P::CATALOG_REVIEWS_MODERATE,
        'POST /api/v1/admin/reviews/{reviewId}/approval' => P::CATALOG_REVIEWS_MODERATE,
        'POST /api/v1/admin/reviews/{reviewId}/rejection' => P::CATALOG_REVIEWS_MODERATE,
        'GET /api/v1/admin/roles' => P::STAFF_VIEW,
        'POST /api/v1/admin/roles' => P::STAFF_ROLES_MANAGE,
        'DELETE /api/v1/admin/roles/{id}' => P::STAFF_ROLES_MANAGE,
        'GET /api/v1/admin/roles/{id}' => P::STAFF_VIEW,
        'PUT /api/v1/admin/roles/{id}' => P::STAFF_ROLES_MANAGE,
        'GET /api/v1/admin/roles/{id}/history' => P::STAFF_VIEW,
        'GET /api/v1/admin/roles/{id}/members' => P::STAFF_VIEW,
        'POST /api/v1/admin/roles/{id}/members' => P::STAFF_ROLES_MANAGE,
        'DELETE /api/v1/admin/roles/{id}/members/{staffId}' => P::STAFF_ROLES_MANAGE,
        'GET /api/v1/admin/settings/login' => P::STAFF_LOGIN_POLICY_MANAGE,
        'PUT /api/v1/admin/settings/login' => P::STAFF_LOGIN_POLICY_MANAGE,
        'GET /api/v1/admin/shop-settings' => P::SYSTEM_SHOP_SETTINGS_MANAGE,
        'PUT /api/v1/admin/shop-settings' => P::SYSTEM_SHOP_SETTINGS_MANAGE,
        'GET /api/v1/admin/staff' => P::STAFF_VIEW,
        'POST /api/v1/admin/staff' => P::STAFF_ACCOUNTS_MANAGE,
        'GET /api/v1/admin/staff/{id}' => P::STAFF_VIEW,
        'PUT /api/v1/admin/staff/{id}' => P::STAFF_ACCOUNTS_MANAGE,
        'POST /api/v1/admin/staff/{id}/activate' => P::STAFF_ACCOUNTS_MANAGE,
        'POST /api/v1/admin/staff/{id}/deactivate' => P::STAFF_ACCOUNTS_MANAGE,
        'POST /api/v1/admin/staff/{id}/invitation' => P::STAFF_ACCOUNTS_MANAGE,
        'GET /api/v1/admin/staff/{id}/access' => P::STAFF_VIEW,
        'PUT /api/v1/admin/staff/{id}/access' => P::STAFF_ROLES_MANAGE,
        'GET /api/v1/admin/staff/{id}/history' => P::STAFF_VIEW,
        'DELETE /api/v1/admin/staff/{id}/totp-exemption' => P::STAFF_SECURITY_MANAGE,
        'PUT /api/v1/admin/staff/{id}/totp-exemption' => P::STAFF_SECURITY_MANAGE,
        'POST /api/v1/admin/staff/{id}/totp-reset' => P::STAFF_SECURITY_MANAGE,
        'GET /api/v1/admin/stock' => P::INVENTORY_STOCK_VIEW,
        'GET /api/v1/admin/stock-transfers' => P::INVENTORY_STOCK_VIEW,
        'POST /api/v1/admin/stock-transfers' => P::INVENTORY_STOCK_CHANGE,
        'GET /api/v1/admin/stock-transfers/{id}' => P::INVENTORY_STOCK_VIEW,
        'POST /api/v1/admin/stock-transfers/{id}/status-changes' => P::INVENTORY_STOCK_CHANGE,
        'GET /api/v1/admin/system' => P::SYSTEM_STATUS_VIEW,
        'GET /api/v1/admin/tax-classes' => P::CATALOG_PRODUCTS_VIEW,
        'PUT /api/v1/admin/variants/{variantId}/price' => P::PRICING_PRICES_CHANGE,
        'GET /api/v1/admin/variants/{variantId}/price-history' => P::PRICING_PRICES_VIEW,
        'GET /api/v1/admin/variants/{variantId}/stock-history' => P::INVENTORY_STOCK_VIEW,
        'POST /api/v1/admin/variants/{variantId}/stock/corrections' => P::INVENTORY_STOCK_CHANGE,
        'POST /api/v1/admin/variants/{variantId}/stock/receipts' => P::INVENTORY_STOCK_CHANGE,
        'GET /api/v1/admin/variants/{variantId}/stock/warehouses' => P::INVENTORY_STOCK_VIEW,
        'GET /api/v1/admin/warehouses' => P::INVENTORY_STOCK_VIEW,
        'POST /api/v1/admin/warehouses' => P::INVENTORY_WAREHOUSES_MANAGE,
        'PUT /api/v1/admin/warehouses/{id}' => P::INVENTORY_WAREHOUSES_MANAGE,
    ];

    /** The firewall pattern of the panel (config/packages/security.yaml). */
    private const string ADMIN_PATH = '{^/api/v1/admin(/|$)}';

    /** Methods tried on a route that does not restrict them. */
    private const array ANY_METHOD = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    private const string ME = '/api/v1/admin/me';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    public function testEveryPanelRouteIsOnTheClosedList(): void
    {
        $endpoints = array_map(static fn (array $endpoint): string => $endpoint[0].' '.$endpoint[2], $this->adminEndpoints());
        sort($endpoints);
        $listed = array_keys(self::ROUTES);
        sort($listed);

        self::assertSame($listed, $endpoints);
    }

    /**
     * Realm roles of a member without any row of access: only the realm role `admin` makes a superadministrator.
     *
     * @return iterable<string, array{list<string>}>
     */
    public static function membersWithoutPermissions(): iterable
    {
        yield 'no realm roles' => [[]];
        yield 'only other realm roles' => [['offline_access', 'uma_authorization', 'default-roles-backoffice']];
        yield 'the former role names and admin in another case' => [['Admin', 'support', 'warehouse', 'marketing', 'ROLE_STAFF']];
    }

    /**
     * @param list<string> $roles
     */
    #[DataProvider('membersWithoutPermissions')]
    public function testAMemberWithoutAPermissionIsForbiddenEverywhereButMe(array $roles): void
    {
        $failures = [];
        foreach ($this->adminEndpoints() as [$method, $url, $path]) {
            $response = $this->request($method, $url, TestTokenFactory::staff($roles));
            $expected = 'GET' === $method && self::ME === $path ? 200 : 403;
            if ($expected !== $response->getStatusCode()) {
                $failures[] = \sprintf('%s %s: %d instead of %d', $method, $url, $response->getStatusCode(), $expected);
            } elseif (403 === $expected) {
                $this->assertForbidden($response);
            }
        }

        self::assertSame([], $failures);
    }

    /**
     * A route of a permission is forbidden with every other permission of the catalog and passes with that one alone,
     * given directly; a route of an exception passes with any one permission. Requests carry no body, so a passing one
     * ends in 2xx, 400, 404, 415 or 422.
     */
    public function testEachRouteNeedsItsPermissionAndNoOther(): void
    {
        $failures = [];
        foreach ($this->adminEndpoints() as [$method, $url, $path]) {
            $needed = self::ROUTES[$method.' '.$path] ?? null;
            if (null === $needed || self::NO_PERMISSION === $needed) {
                continue;
            }
            // A new import needs the permission of some import before its body (TransferTypeVoter).
            $alone = \in_array($needed, P::all(), true) ? $needed : ('POST /api/v1/admin/imports' === $method.' '.$path ? P::CATALOG_PRODUCTS_IMPORT : P::CATALOG_PRODUCTS_VIEW);
            $status = $this->request($method, $url, self::staffWithPermissions([$alone]))->getStatusCode();
            if (403 === $status || $status >= 500) {
                $failures[] = \sprintf('%s %s with only %s: %d', $method, $path, $alone, $status);
            }
            if ($alone !== $needed) {
                continue;
            }
            $status = $this->request($method, $url, self::staffWithPermissions(array_values(array_diff(P::all(), [$needed]))))->getStatusCode();
            if (403 !== $status) {
                $failures[] = \sprintf('%s %s with every permission but %s: %d', $method, $path, $needed, $status);
            }
        }

        self::assertSame([], $failures);
    }

    public function testThePermissionsOfTheRolesAndTheDirectOnesAddUp(): void
    {
        $token = self::staffWithAccess([DefaultStaffRoles::WAREHOUSE, DefaultStaffRoles::MARKETING], [P::CUSTOMERS_VIEW]);

        self::assertSame(200, $this->request('GET', '/api/v1/admin/warehouses', $token)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/api/v1/admin/content/banners', $token)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/api/v1/admin/customers', $token)->getStatusCode());
        self::assertSame(403, $this->request('GET', '/api/v1/admin/invoices', $token)->getStatusCode());
    }

    /**
     * The permissions are read on every request: a permission taken away, from the member or from their role, is
     * denied on the next request with the same token.
     */
    public function testARevokedPermissionIsDeniedOnTheNextRequest(): void
    {
        $token = self::staffWithAccess([DefaultStaffRoles::MARKETING], [P::CUSTOMERS_VIEW]);
        self::assertSame(200, $this->request('GET', '/api/v1/admin/customers', $token)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/api/v1/admin/promotions', $token)->getStatusCode());

        $connection = static::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        $connection->executeStatement("UPDATE backoffice_staff_access SET permissions = '[]'::jsonb WHERE staff_id = ?", [TestTokenFactory::STAFF_ID]);
        $connection->executeStatement(
            'UPDATE backoffice_role SET permissions = permissions - ? WHERE id = ?',
            [P::MARKETING_PROMOTIONS_MANAGE, DefaultStaffRoles::MARKETING],
        );

        self::assertSame(403, $this->request('GET', '/api/v1/admin/customers', $token)->getStatusCode());
        self::assertSame(403, $this->request('GET', '/api/v1/admin/promotions', $token)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/api/v1/admin/discount-codes', $token)->getStatusCode());
    }

    public function testMeAnswersAMemberWithoutAPermission(): void
    {
        $response = $this->request('GET', self::ME, TestTokenFactory::staff(['offline_access']));

        self::assertSame(200, $response->getStatusCode());
        $me = json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($me);
        self::assertSame([TestTokenFactory::STAFF_ID, false, [], []], [$me['id'], $me['superAdmin'], $me['roles'], $me['permissions']]);
    }

    public function testHeadOfMeIsAllowedLikeGet(): void
    {
        self::assertSame(200, $this->request('HEAD', self::ME, TestTokenFactory::staff([]))->getStatusCode());
    }

    /**
     * Requests that only look like GET /api/v1/admin/me never get past the rule of ROLE_STAFF.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function nearMe(): iterable
    {
        yield 'trailing slash' => ['GET', '/api/v1/admin/me/'];
        yield 'longer segment' => ['GET', '/api/v1/admin/meX'];
        yield 'sub-path' => ['GET', '/api/v1/admin/me/x'];
        yield 'encoded trailing new line' => ['GET', '/api/v1/admin/me%0A'];
        yield 'encoded trailing slash' => ['GET', '/api/v1/admin/me%2F'];
        yield 'prefix' => ['GET', '/api/v1/admin/m'];
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'] as $method) {
            yield "$method of me" => [$method, self::ME];
        }
    }

    #[DataProvider('nearMe')]
    public function testOnlyGetAndHeadOfMeLetAMemberWithoutAPermissionIn(string $method, string $url): void
    {
        $response = $this->request($method, $url, TestTokenFactory::staff([]));

        self::assertContains($response->getStatusCode(), [403, 404, 405]);
        self::assertStringNotContainsString(TestTokenFactory::STAFF_ID, (string) $response->getContent());
    }

    public function testACustomerTokenIsUnauthorizedEverywhere(): void
    {
        $this->assertUnauthorizedEverywhere(static fn (): string => TestTokenFactory::customer());
    }

    public function testNoTokenIsUnauthorizedEverywhere(): void
    {
        $this->assertUnauthorizedEverywhere(static fn (): ?string => null);
    }

    /**
     * @param \Closure(): ?string $token
     */
    private function assertUnauthorizedEverywhere(\Closure $token): void
    {
        $failures = [];
        foreach ($this->adminEndpoints() as [$method, $url]) {
            $response = $this->request($method, $url, $token());
            if (401 !== $response->getStatusCode()) {
                $failures[] = \sprintf('%s %s: %d instead of 401', $method, $url, $response->getStatusCode());
            } elseif ('Bearer' !== $response->headers->get('WWW-Authenticate')) {
                $failures[] = \sprintf('%s %s: no Bearer challenge', $method, $url);
            } elseif (!str_starts_with((string) $response->headers->get('Content-Type'), 'application/problem+json')) {
                $failures[] = \sprintf('%s %s: not a problem document', $method, $url);
            }
        }

        self::assertSame([], $failures);
    }

    /**
     * Each method of each panel route: the method, the URL with every path parameter set to a random UUID, and the
     * route path.
     *
     * @return list<array{string, string, string}>
     */
    private function adminEndpoints(): array
    {
        $router = static::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);

        $endpoints = [];
        foreach ($router->getRouteCollection()->all() as $route) {
            $path = $route->getPath();
            if (1 !== preg_match(self::ADMIN_PATH, $path)) {
                continue;
            }
            $url = (string) preg_replace_callback('/\{[^}]+\}/', static fn (): string => Uuid::v4()->toRfc4122(), $path);
            foreach ($route->getMethods() ?: self::ANY_METHOD as $method) {
                $endpoints[] = [$method, $url, $path];
            }
        }

        return $endpoints;
    }

    private function request(string $method, string $url, ?string $token): Response
    {
        $server = null === $token ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$token];
        $this->client->request($method, $url, server: $server);

        return $this->client->getResponse();
    }

    private function assertForbidden(Response $response): void
    {
        self::assertStringStartsWith('application/problem+json', (string) $response->headers->get('Content-Type'));
        self::assertSame(
            ['type' => 'about:blank', 'title' => 'Forbidden', 'status' => 403, 'detail' => 'Brak dostępu.'],
            json_decode((string) $response->getContent(), true, flags: \JSON_THROW_ON_ERROR),
        );
    }
}
