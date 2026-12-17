<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Access;

use App\Backoffice\Application\Security\PermissionCatalog as P;

/**
 * The roles the seed creates (docs/features/staff-rbac/spec.md, "Dane demo"): ordinary roles, editable and removable in
 * the panel. Administrator, Obsługa klienta, Magazyn and Marketing have exactly the access of the former roles `admin`,
 * `support`, `warehouse` and `marketing`; the others are the departments of the demo data. The ids are fixed, so the
 * seed, the generator and the tests name the same rows.
 */
final class DefaultStaffRoles
{
    public const string ADMINISTRATOR = '0193b5a0-0000-7000-8000-000000000001';
    public const string CUSTOMER_SERVICE = '0193b5a0-0000-7000-8000-000000000002';
    public const string WAREHOUSE = '0193b5a0-0000-7000-8000-000000000003';
    public const string MARKETING = '0193b5a0-0000-7000-8000-000000000004';
    public const string MANAGEMENT = '0193b5a0-0000-7000-8000-000000000005';
    public const string FINANCE = '0193b5a0-0000-7000-8000-000000000006';
    public const string CATALOG_EDITOR = '0193b5a0-0000-7000-8000-000000000007';

    /** Every role can read the catalog, the prices and the stock and export them, as every former role could. */
    private const array READ_COMMON = [
        P::CATALOG_PRODUCTS_VIEW, P::CATALOG_PRODUCTS_EXPORT,
        P::PRICING_PRICES_VIEW, P::PRICING_PRICES_EXPORT,
        P::INVENTORY_STOCK_VIEW, P::INVENTORY_STOCK_EXPORT,
    ];

    /**
     * @return array<string, array{name: string, description: string, permissions: list<string>}> id => role
     */
    public static function all(): array
    {
        return [
            self::ADMINISTRATOR => [
                'name' => 'Administrator',
                'description' => 'Pełny dostęp do panelu, w tym pracownicy, role i bezpieczeństwo kont, bez zmiany zasad logowania.',
                // Not the login policy: switching TOTP off for everybody stays with the superadministrator until somebody
                // gives the permission on purpose (docs/features/staff-rbac/spec.md, "Katalog").
                'permissions' => array_values(array_diff(P::all(), [P::STAFF_LOGIN_POLICY_MANAGE])),
            ],
            self::CUSTOMER_SERVICE => [
                'name' => 'Obsługa klienta',
                'description' => 'Zamówienia, anulowania i zwroty, zgłoszenia, klienci, faktury i zwroty pieniędzy.',
                'permissions' => P::ordered([
                    ...self::READ_COMMON,
                    P::ORDERS_VIEW, P::ORDERS_CANCEL, P::ORDERS_RETURN, P::ORDERS_PENDING_PAYMENTS_VIEW, P::ORDERS_EXPORT, P::ORDERS_EDIT,
                    P::RETURNS_VIEW, P::RETURNS_DECIDE, P::RETURNS_EXPORT,
                    P::CUSTOMERS_VIEW, P::CUSTOMERS_EXPORT,
                    P::FINANCE_INVOICES_VIEW, P::FINANCE_INVOICES_MANAGE, P::FINANCE_REFUNDS_MANAGE, P::FINANCE_REFUNDS_EXPORT,
                    P::SYSTEM_DELIVERY_METHODS_VIEW,
                ]),
            ],
            self::WAREHOUSE => [
                'name' => 'Magazyn',
                'description' => 'Stany i magazyny, wysyłka zamówień i przyjęcie zwrotów na stan.',
                'permissions' => P::ordered([
                    ...self::READ_COMMON,
                    P::INVENTORY_STOCK_CHANGE, P::INVENTORY_STOCK_IMPORT, P::INVENTORY_WAREHOUSES_MANAGE,
                    P::ORDERS_VIEW, P::ORDERS_FULFIL, P::ORDERS_RESTOCK,
                    P::RETURNS_VIEW,
                    P::SYSTEM_DELIVERY_METHODS_VIEW,
                ]),
            ],
            self::MARKETING => [
                'name' => 'Marketing',
                'description' => 'Produkty i kategorie, opinie, promocje, kody rabatowe i treści sklepu.',
                'permissions' => P::ordered([
                    ...self::READ_COMMON,
                    P::CATALOG_PRODUCTS_MANAGE, P::CATALOG_PRODUCTS_IMPORT, P::CATALOG_CATEGORIES_MANAGE, P::CATALOG_REVIEWS_MODERATE,
                    P::MARKETING_PROMOTIONS_MANAGE, P::MARKETING_PROMOTIONS_EXPORT,
                    P::MARKETING_DISCOUNT_CODES_MANAGE, P::MARKETING_DISCOUNT_CODES_EXPORT,
                    P::MARKETING_CONTENT_MANAGE,
                ]),
            ],
            self::MANAGEMENT => [
                'name' => 'Zarząd',
                'description' => 'Podgląd sprzedaży, zamówień, klientów, faktur i stanu systemu, bez zmian.',
                'permissions' => P::ordered([
                    ...self::READ_COMMON,
                    P::REPORTS_SALES_VIEW, P::SYSTEM_STATUS_VIEW,
                    P::ORDERS_VIEW, P::ORDERS_PENDING_PAYMENTS_VIEW, P::RETURNS_VIEW, P::CUSTOMERS_VIEW,
                    P::FINANCE_INVOICES_VIEW, P::STAFF_VIEW, P::SYSTEM_DELIVERY_METHODS_VIEW,
                ]),
            ],
            self::FINANCE => [
                'name' => 'Finanse',
                'description' => 'Faktury i KSeF, zwroty pieniędzy, oczekujące płatności i raport sprzedaży.',
                'permissions' => P::ordered([
                    P::CATALOG_PRODUCTS_VIEW, P::PRICING_PRICES_VIEW,
                    P::ORDERS_VIEW, P::ORDERS_PENDING_PAYMENTS_VIEW, P::ORDERS_EXPORT,
                    P::CUSTOMERS_VIEW,
                    P::FINANCE_INVOICES_VIEW, P::FINANCE_INVOICES_MANAGE, P::FINANCE_REFUNDS_MANAGE, P::FINANCE_REFUNDS_EXPORT,
                    P::REPORTS_SALES_VIEW, P::SYSTEM_DELIVERY_METHODS_VIEW,
                ]),
            ],
            self::CATALOG_EDITOR => [
                'name' => 'Redaktor katalogu',
                'description' => 'Produkty, kategorie i ceny wraz z importem i eksportem.',
                'permissions' => P::ordered([
                    ...self::READ_COMMON,
                    P::CATALOG_PRODUCTS_MANAGE, P::CATALOG_PRODUCTS_IMPORT, P::CATALOG_CATEGORIES_MANAGE,
                    P::PRICING_PRICES_CHANGE, P::PRICING_PRICES_IMPORT,
                ]),
            ],
        ];
    }
}
