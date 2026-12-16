<?php

declare(strict_types=1);

namespace App\Tests\Integration\Backoffice\Export;

use App\Backoffice\Application\Export\ExportTypes;
use App\Backoffice\Infrastructure\Export\ModuleExportTypes;
use App\Tests\Support\Export\NumbersExportSource;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpKernel\Attribute\MapQueryString;
use Symfony\Component\Routing\RouterInterface;

/**
 * E1 of docs/features/csv-transfer/spec.md: every list of the panel has an export. The lists are the GET routes of the panel
 * API without a parameter in the path, taken from the router; each is a grid with its export type or one of the routes
 * that are not grids, named with the reason. A new list without an export, or without a line here, fails. E1 also: the export
 * takes every filter of the list it is started from, so a new filter of a list without the same filter in its export fails.
 */
final class ExportDefinitionsCompletenessTest extends KernelTestCase
{
    /** The grids and their export types. */
    private const array GRIDS = [
        '/api/v1/admin/products' => 'products',
        '/api/v1/admin/prices' => 'prices',
        '/api/v1/admin/stock' => 'stock',
        '/api/v1/admin/orders' => 'orders',
        '/api/v1/admin/customers' => 'customers',
        '/api/v1/admin/payment-refunds' => 'payment_refunds',
        '/api/v1/admin/return-requests' => 'return_requests',
        '/api/v1/admin/reviews' => 'reviews',
        '/api/v1/admin/promotions' => 'promotions',
        '/api/v1/admin/discount-codes' => 'discount_codes',
        '/api/v1/admin/warehouses' => 'warehouses',
        '/api/v1/admin/reports/sales' => 'sales_report',
        '/api/v1/admin/audit-entries' => 'audit',
    ];

    /** The exports started from a list other than their grid's: the prices from the product list (the panel has no price list). */
    private const array STARTED_FROM = ['prices' => '/api/v1/admin/products'];

    /** The query parameters of a list that are not its filters: the paging, the order (a file is in the order of the id, E6) and the stock of one product (a lookup of the product form) and the image size of the grid's tiles (a presentation of the list). */
    private const array NOT_FILTERS = ['after', 'perPage', 'sort', 'productId', 'imageSize'];

    /** The GET routes of the panel that are not grids. */
    private const array NOT_GRIDS = [
        '/api/v1/admin/categories' => 'the category tree (the spec: no export)',
        '/api/v1/admin/content/banners' => 'the banners of the home page (at most 10 records of the editable content, no export in docs/features/content/spec.md)',
        '/api/v1/admin/content/featured-categories' => 'the featured categories of the home page (one record)',
        '/api/v1/admin/content/home-sections' => 'the sections of the home page (at most 8 records of the editable content)',
        '/api/v1/admin/content/pages' => 'the six information pages of the store (a fixed set)',
        '/api/v1/admin/dashboard' => 'the dashboard (the spec: no export)',
        '/api/v1/admin/delivery-methods' => 'the delivery methods (at most 20 active, all on one screen): no export by the decision of the owner (docs/features/delivery/spec.md)',
        '/api/v1/admin/exports' => 'the jobs of the exports themselves',
        '/api/v1/admin/filterable-parameters' => 'the names of the parameters offered as filters of the store listing: a list of names, not records',
        '/api/v1/admin/invoices' => 'the documents of Invoicing: no export in docs/features/invoicing/spec.md (a decision of the owner if wanted)',
        '/api/v1/admin/imports' => 'the jobs of the imports themselves',
        '/api/v1/admin/me' => 'the signed-in staff member',
        '/api/v1/admin/notifications' => 'no filters, a personal inbox, nothing to export',
        '/api/v1/admin/notifications/unread' => 'the count of the unread notifications of the personal inbox: a number, not records',
        '/api/v1/admin/orders/queues' => 'the counts of the work queues of the orders above the list: numbers, not records',
        '/api/v1/admin/pickup-points' => 'the search of pickup points of the form of the details of an order: a few points by name or city, not a list of records',
        '/api/v1/admin/permissions' => 'the catalog of permissions, fixed in the code (docs/features/staff-rbac/spec.md)',
        '/api/v1/admin/product-images/limits' => 'the limits of the photo upload',
        '/api/v1/admin/reviews/summary' => 'the counts of the ratings above the review list: numbers, not records',
        '/api/v1/admin/roles' => 'the roles of the staff: a few records, not in the export spec',
        '/api/v1/admin/settings/login' => 'the login settings of the panel (the TOTP switch): not a list of records',
        '/api/v1/admin/shop-settings' => 'the settings of the shop (one object, not a list)',
        '/api/v1/admin/staff' => 'the staff accounts of the panel: not in the export spec',
        '/api/v1/admin/stock-transfers' => 'the stock transfers: no export in docs/features/stock-transfers/spec.md (a decision of the owner if wanted)',
        '/api/v1/admin/system' => 'the state of the stack: services and queues, not a list of records',
        '/api/v1/admin/tax-classes' => 'a fixed dictionary of the product form',
    ];

    public function testEveryListOfThePanelIsAGridWithAnExportOrNamedAsNotAGrid(): void
    {
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        $lists = [];
        foreach ($router->getRouteCollection()->all() as $route) {
            $path = $route->getPath();
            $methods = $route->getMethods();
            if (str_starts_with($path, '/api/v1/admin/') && !str_contains($path, '{') && ([] === $methods || \in_array('GET', $methods, true))) {
                $lists[] = $path;
            }
        }
        sort($lists);

        $known = array_keys(self::GRIDS + self::NOT_GRIDS);
        sort($known);
        self::assertSame($known, $lists, 'A GET route of the panel is neither a grid with an export nor named as not a grid.');
    }

    public function testEachGridHasItsExportTypeAndNoTypeIsWithoutAGrid(): void
    {
        $types = self::getContainer()->get(ExportTypes::class);
        self::assertInstanceOf(ExportTypes::class, $types);
        $registered = array_values(array_diff($types->types(), [NumbersExportSource::TYPE]));
        sort($registered);

        $expected = array_values(self::GRIDS);
        sort($expected);
        self::assertSame($expected, $registered);
    }

    public function testEachExportTakesEveryFilterOfTheListItIsStartedFrom(): void
    {
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        $types = self::getContainer()->get(ExportTypes::class);
        self::assertInstanceOf(ModuleExportTypes::class, $types);
        $routes = [];
        foreach ($router->getRouteCollection()->all() as $route) {
            if ([] === $route->getMethods() || \in_array('GET', $route->getMethods(), true)) {
                $routes[$route->getPath()] = $route;
            }
        }

        foreach (self::GRIDS as $path => $type) {
            $list = self::STARTED_FROM[$type] ?? $path;
            $controller = $routes[$list]->getDefault('_controller');
            self::assertIsString($controller);
            $listFilters = array_values(array_diff(self::parameters(self::queryClassOf($controller)), self::NOT_FILTERS));
            $exportFilters = self::parameters($types->source($type)->filtersClass());

            self::assertSame([], array_values(array_diff($listFilters, $exportFilters)), \sprintf('The export %s lacks filters of the list %s.', $type, $list));
        }
    }

    /**
     * @return class-string|null the class of the #[MapQueryString] argument of the controller, null for a list without one
     */
    private static function queryClassOf(string $controller): ?string
    {
        $method = str_contains($controller, '::') ? \ReflectionMethod::createFromMethodName($controller) : new \ReflectionMethod($controller, '__invoke');
        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ([] !== $parameter->getAttributes(MapQueryString::class) && $type instanceof \ReflectionNamedType) {
                /** @var class-string */
                return $type->getName();
            }
        }

        return null;
    }

    /**
     * @param class-string|null $class
     *
     * @return list<string> the names of the constructor parameters (the query parameters)
     */
    private static function parameters(?string $class): array
    {
        $constructor = null === $class ? null : new \ReflectionClass($class)->getConstructor();

        return null === $constructor ? [] : array_map(static fn (\ReflectionParameter $parameter): string => $parameter->getName(), $constructor->getParameters());
    }
}
