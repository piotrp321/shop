<?php

declare(strict_types=1);

namespace App\Backoffice\Application\Security;

/**
 * The only list of the permissions of the panel (docs/features/staff-rbac/spec.md, "Katalog"): a permission names a
 * business operation, not a route. The modules use the constants in #[IsGranted] and isGranted(), which
 * PermissionVoter decides; the groups, labels and requirements are what the panel shows as a tree. A stored set of
 * permissions (of a role, of a staff member directly) is closed: it holds what its permissions require, so the
 * effective permissions are the plain union of the sets.
 */
final class PermissionCatalog
{
    public const string CATALOG_PRODUCTS_VIEW = 'catalog.products.view';
    public const string CATALOG_PRODUCTS_MANAGE = 'catalog.products.manage';
    public const string CATALOG_PRODUCTS_EXPORT = 'catalog.products.export';
    public const string CATALOG_PRODUCTS_IMPORT = 'catalog.products.import';
    public const string CATALOG_CATEGORIES_MANAGE = 'catalog.categories.manage';
    public const string CATALOG_REVIEWS_MODERATE = 'catalog.reviews.moderate';

    public const string PRICING_PRICES_VIEW = 'pricing.prices.view';
    public const string PRICING_PRICES_CHANGE = 'pricing.prices.change';
    public const string PRICING_PRICES_EXPORT = 'pricing.prices.export';
    public const string PRICING_PRICES_IMPORT = 'pricing.prices.import';

    public const string INVENTORY_STOCK_VIEW = 'inventory.stock.view';
    public const string INVENTORY_STOCK_CHANGE = 'inventory.stock.change';
    public const string INVENTORY_STOCK_EXPORT = 'inventory.stock.export';
    public const string INVENTORY_STOCK_IMPORT = 'inventory.stock.import';
    public const string INVENTORY_WAREHOUSES_MANAGE = 'inventory.warehouses.manage';

    public const string ORDERS_VIEW = 'orders.view';
    public const string ORDERS_FULFIL = 'orders.fulfil';
    public const string ORDERS_CANCEL = 'orders.cancel';
    public const string ORDERS_RETURN = 'orders.return';
    public const string ORDERS_RESTOCK = 'orders.restock';
    public const string ORDERS_PENDING_PAYMENTS_VIEW = 'orders.pending_payments.view';
    public const string ORDERS_EXPORT = 'orders.export';
    public const string ORDERS_EDIT = 'orders.edit';

    public const string RETURNS_VIEW = 'returns.view';
    public const string RETURNS_DECIDE = 'returns.decide';
    public const string RETURNS_EXPORT = 'returns.export';

    public const string CUSTOMERS_VIEW = 'customers.view';
    public const string CUSTOMERS_EXPORT = 'customers.export';

    public const string FINANCE_INVOICES_VIEW = 'finance.invoices.view';
    public const string FINANCE_INVOICES_MANAGE = 'finance.invoices.manage';
    public const string FINANCE_REFUNDS_MANAGE = 'finance.refunds.manage';
    public const string FINANCE_REFUNDS_EXPORT = 'finance.refunds.export';

    public const string MARKETING_PROMOTIONS_MANAGE = 'marketing.promotions.manage';
    public const string MARKETING_PROMOTIONS_EXPORT = 'marketing.promotions.export';
    public const string MARKETING_DISCOUNT_CODES_MANAGE = 'marketing.discount_codes.manage';
    public const string MARKETING_DISCOUNT_CODES_EXPORT = 'marketing.discount_codes.export';
    public const string MARKETING_CONTENT_MANAGE = 'marketing.content.manage';

    public const string REPORTS_SALES_VIEW = 'reports.sales.view';

    public const string SYSTEM_STATUS_VIEW = 'system.status.view';
    public const string SYSTEM_SHOP_SETTINGS_MANAGE = 'system.shop_settings.manage';
    public const string SYSTEM_DELIVERY_METHODS_VIEW = 'system.delivery_methods.view';
    public const string SYSTEM_DELIVERY_METHODS_MANAGE = 'system.delivery_methods.manage';
    public const string SYSTEM_TRANSFERS_VIEW_ALL = 'system.transfers.view_all';
    public const string SYSTEM_TRANSFERS_MANAGE_ALL = 'system.transfers.manage_all';
    /** The permission of each transition of an order by the staff (the values of Ordering's StaffTransition). */
    public const array ORDER_TRANSITIONS = [
        'ship' => self::ORDERS_FULFIL,
        'deliver' => self::ORDERS_FULFIL,
        'cancel' => self::ORDERS_CANCEL,
        'return' => self::ORDERS_RETURN,
    ];
    public const string SYSTEM_AUDIT_VIEW = 'system.audit.view';
    public const string SYSTEM_AUDIT_EXPORT = 'system.audit.export';

    public const string STAFF_VIEW = 'staff.view';
    public const string STAFF_ACCOUNTS_MANAGE = 'staff.accounts.manage';
    public const string STAFF_ROLES_MANAGE = 'staff.roles.manage';
    public const string STAFF_SECURITY_MANAGE = 'staff.security.manage';
    public const string STAFF_LOGIN_POLICY_MANAGE = 'staff.login_policy.manage';

    /**
     * The groups in the order of the panel; a permission: [label, description, required permissions].
     *
     * @var array<string, array{label: string, permissions: array<string, array{0: string, 1: string, 2: list<string>}>}>
     */
    private const array GROUPS = [
        'catalog' => ['label' => 'Katalog', 'permissions' => [
            self::CATALOG_PRODUCTS_VIEW => ['Podgląd produktów', 'Produkty, kategorie, parametry filtrowalne i klasy VAT.', []],
            self::CATALOG_PRODUCTS_MANAGE => ['Zarządzanie produktami', 'Tworzenie, edycja, zdjęcia, publikacja i parametry filtrowalne.', [self::CATALOG_PRODUCTS_VIEW]],
            self::CATALOG_PRODUCTS_EXPORT => ['Eksport produktów', 'Eksport listy produktów do CSV.', [self::CATALOG_PRODUCTS_VIEW]],
            self::CATALOG_PRODUCTS_IMPORT => ['Import produktów', 'Import produktów z CSV.', [self::CATALOG_PRODUCTS_MANAGE]],
            self::CATALOG_CATEGORIES_MANAGE => ['Zarządzanie kategoriami', 'Tworzenie, edycja, przenoszenie i usuwanie kategorii.', [self::CATALOG_PRODUCTS_VIEW]],
            self::CATALOG_REVIEWS_MODERATE => ['Moderacja opinii', 'Akceptacja i odrzucanie opinii klientów.', []],
        ]],
        'pricing' => ['label' => 'Ceny', 'permissions' => [
            self::PRICING_PRICES_VIEW => ['Podgląd cen', 'Ceny wariantów i historia cen, na ekranach produktów.', [self::CATALOG_PRODUCTS_VIEW]],
            self::PRICING_PRICES_CHANGE => ['Zmiana cen', 'Zmiana ceny wariantu.', [self::PRICING_PRICES_VIEW]],
            self::PRICING_PRICES_EXPORT => ['Eksport cen', 'Eksport cen do CSV.', [self::PRICING_PRICES_VIEW]],
            self::PRICING_PRICES_IMPORT => ['Import cen', 'Import cen z CSV.', [self::PRICING_PRICES_CHANGE]],
        ]],
        'inventory' => ['label' => 'Magazyn', 'permissions' => [
            self::INVENTORY_STOCK_VIEW => ['Podgląd stanów', 'Stany, historia stanów, magazyny, przesunięcia i plan kompletacji.', []],
            self::INVENTORY_STOCK_CHANGE => ['Zmiana stanów', 'Przyjęcia, korekty i przesunięcia między magazynami.', [self::INVENTORY_STOCK_VIEW]],
            self::INVENTORY_STOCK_EXPORT => ['Eksport stanów', 'Eksport stanów i magazynów do CSV.', [self::INVENTORY_STOCK_VIEW]],
            self::INVENTORY_STOCK_IMPORT => ['Import stanów', 'Import stanów z CSV.', [self::INVENTORY_STOCK_CHANGE]],
            self::INVENTORY_WAREHOUSES_MANAGE => ['Zarządzanie magazynami', 'Dodawanie i edycja magazynów.', [self::INVENTORY_STOCK_VIEW]],
        ]],
        'orders' => ['label' => 'Zamówienia', 'permissions' => [
            self::ORDERS_VIEW => ['Podgląd zamówień', 'Lista i karta zamówienia, płatności i notatki wewnętrzne.', []],
            self::ORDERS_FULFIL => ['Realizacja zamówień', 'Wysyłka według planu kompletacji, doręczenie i numer przesyłki.', [self::ORDERS_VIEW, self::INVENTORY_STOCK_VIEW]],
            self::ORDERS_CANCEL => ['Anulowanie zamówień', 'Anulowanie zamówienia.', [self::ORDERS_VIEW]],
            self::ORDERS_RETURN => ['Zwroty zamówień', 'Przyjęcie zwrotu zamówienia i jego wycena.', [self::ORDERS_VIEW]],
            self::ORDERS_RESTOCK => ['Przyjęcie zwrotu na stan', 'Przyjęcie towaru ze zwrotu z powrotem na stan wybranego magazynu.', [self::ORDERS_VIEW, self::INVENTORY_STOCK_VIEW]],
            self::ORDERS_PENDING_PAYMENTS_VIEW => ['Oczekujące płatności', 'Zamówienia oczekujące na płatność.', [self::ORDERS_VIEW]],
            self::ORDERS_EXPORT => ['Eksport zamówień', 'Eksport listy zamówień do CSV.', [self::ORDERS_VIEW]],
            self::ORDERS_EDIT => ['Edycja danych zamówienia', 'Zmiana danych kontaktowych, adresu dostawy, punktu odbioru i danych do faktury przed wysyłką.', [self::ORDERS_VIEW]],
        ]],
        'returns' => ['label' => 'Zwroty i reklamacje', 'permissions' => [
            self::RETURNS_VIEW => ['Podgląd zgłoszeń', 'Zgłoszenia zwrotów i reklamacji z danymi ich zamówień.', [self::ORDERS_VIEW]],
            self::RETURNS_DECIDE => ['Decyzje w zgłoszeniach', 'Akceptacja i odrzucenie zgłoszenia; akceptacja rejestruje zwrot zamówienia.', [self::RETURNS_VIEW, self::ORDERS_RETURN]],
            self::RETURNS_EXPORT => ['Eksport zgłoszeń', 'Eksport zgłoszeń do CSV.', [self::RETURNS_VIEW]],
        ]],
        'customers' => ['label' => 'Klienci', 'permissions' => [
            self::CUSTOMERS_VIEW => ['Podgląd klientów', 'Lista i karta klienta z zapamiętanymi danymi do faktury.', []],
            self::CUSTOMERS_EXPORT => ['Eksport klientów', 'Eksport listy klientów do CSV.', [self::CUSTOMERS_VIEW]],
        ]],
        'finance' => ['label' => 'Finanse', 'permissions' => [
            self::FINANCE_INVOICES_VIEW => ['Podgląd faktur', 'Lista i karta faktury, pliki PDF, XML i UPO, dokumenty zamówienia.', []],
            self::FINANCE_INVOICES_MANAGE => ['Operacje na fakturach', 'Korekta danych nabywcy i ponowna wysyłka do KSeF.', [self::FINANCE_INVOICES_VIEW]],
            self::FINANCE_REFUNDS_MANAGE => ['Zwroty pieniędzy', 'Realizacja zwrotu pieniędzy za zamówienie i zwrotu płatności.', [self::ORDERS_VIEW]],
            self::FINANCE_REFUNDS_EXPORT => ['Eksport zwrotów płatności', 'Eksport zwrotów płatności do CSV.', [self::FINANCE_REFUNDS_MANAGE]],
        ]],
        'marketing' => ['label' => 'Marketing', 'permissions' => [
            self::MARKETING_PROMOTIONS_MANAGE => ['Promocje', 'Tworzenie, edycja i usuwanie promocji; wybór kategorii i wariantów z cenami.', [self::CATALOG_PRODUCTS_VIEW, self::PRICING_PRICES_VIEW]],
            self::MARKETING_PROMOTIONS_EXPORT => ['Eksport promocji', 'Eksport promocji do CSV.', [self::MARKETING_PROMOTIONS_MANAGE]],
            self::MARKETING_DISCOUNT_CODES_MANAGE => ['Kody rabatowe', 'Tworzenie i edycja kodów rabatowych.', []],
            self::MARKETING_DISCOUNT_CODES_EXPORT => ['Eksport kodów rabatowych', 'Eksport kodów rabatowych do CSV.', [self::MARKETING_DISCOUNT_CODES_MANAGE]],
            self::MARKETING_CONTENT_MANAGE => ['Treści sklepu', 'Banery, sekcje strony głównej, polecane kategorie i strony informacyjne.', [self::CATALOG_PRODUCTS_VIEW]],
        ]],
        'reports' => ['label' => 'Raporty', 'permissions' => [
            self::REPORTS_SALES_VIEW => ['Raport sprzedaży', 'Raport sprzedaży i sprzedaż na pulpicie.', []],
        ]],
        'system' => ['label' => 'System', 'permissions' => [
            self::SYSTEM_STATUS_VIEW => ['Stan systemu', 'Stan usług, kolejek i indeksu na pulpicie.', []],
            self::SYSTEM_SHOP_SETTINGS_MANAGE => ['Ustawienia sklepu', 'Dane sklepu i ustawienia sprzedaży.', []],
            self::SYSTEM_DELIVERY_METHODS_VIEW => ['Podgląd metod dostawy', 'Lista metod dostawy.', []],
            self::SYSTEM_DELIVERY_METHODS_MANAGE => ['Zarządzanie metodami dostawy', 'Dodawanie i edycja metod dostawy.', [self::SYSTEM_DELIVERY_METHODS_VIEW]],
            self::SYSTEM_TRANSFERS_VIEW_ALL => ['Podgląd eksportów i importów innych', 'Lista, szczegóły i pobieranie plików eksportów i importów innych pracowników, tylko w typach, do których pracownik ma uprawnienie.', []],
            self::SYSTEM_TRANSFERS_MANAGE_ALL => ['Zarządzanie eksportami i importami innych', 'Zatwierdzanie, anulowanie i usuwanie eksportów i importów innych pracowników.', [self::SYSTEM_TRANSFERS_VIEW_ALL]],
            self::SYSTEM_AUDIT_VIEW => ['Podgląd dziennika zmian', 'Dziennik zmian wykonanych w panelu: kto, kiedy, co i z jakiego adresu.', []],
            self::SYSTEM_AUDIT_EXPORT => ['Eksport dziennika zmian', 'Eksport dziennika zmian do pliku CSV.', [self::SYSTEM_AUDIT_VIEW]],
        ]],
        'staff' => ['label' => 'Pracownicy i uprawnienia', 'permissions' => [
            self::STAFF_VIEW => ['Podgląd pracowników', 'Pracownicy, role, członkowie ról i historia zmian dostępu.', []],
            self::STAFF_ACCOUNTS_MANAGE => ['Konta pracowników', 'Zakładanie, edycja, aktywacja i dezaktywacja kont oraz zaproszenia, wobec kont o węższym dostępie.', [self::STAFF_VIEW]],
            self::STAFF_ROLES_MANAGE => ['Zarządzanie rolami', 'Role, przypisania ról i uprawnienia indywidualne, w granicach własnych uprawnień.', [self::STAFF_VIEW]],
            self::STAFF_SECURITY_MANAGE => ['Bezpieczeństwo kont', 'Zwolnienie z TOTP i reset TOTP pracowników, wobec kont o węższym dostępie.', [self::STAFF_VIEW]],
            self::STAFF_LOGIN_POLICY_MANAGE => ['Zasady logowania', 'Włączanie i wyłączanie obowiązku TOTP dla wszystkich pracowników.', [self::STAFF_VIEW]],
        ]],
    ];

    /**
     * @return list<string> every permission, in the order of the catalog
     */
    public static function all(): array
    {
        $all = [];
        foreach (self::GROUPS as $group) {
            foreach (array_keys($group['permissions']) as $key) {
                $all[] = $key;
            }
        }

        return $all;
    }

    public static function has(string $permission): bool
    {
        foreach (self::GROUPS as $group) {
            if (isset($group['permissions'][$permission])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string> what the permission requires directly
     */
    public static function requires(string $permission): array
    {
        foreach (self::GROUPS as $group) {
            if (isset($group['permissions'][$permission])) {
                return $group['permissions'][$permission][2];
            }
        }

        return [];
    }

    /**
     * The name of the permission shown in the panel; the key itself for an unknown one.
     */
    public static function label(string $permission): string
    {
        foreach (self::GROUPS as $group) {
            if (isset($group['permissions'][$permission])) {
                return $group['permissions'][$permission][0];
            }
        }

        return $permission;
    }

    /**
     * The one rule of a stored set: the permissions the set requires but lacks, in the order of the catalog. Empty for
     * a closed set. Unknown keys are not reported here (see unknown()).
     *
     * @param list<string> $permissions
     *
     * @return list<string>
     */
    public static function missing(array $permissions): array
    {
        $required = [];
        foreach ($permissions as $permission) {
            foreach (self::requires($permission) as $requirement) {
                $required[$requirement] = true;
            }
        }

        return array_values(array_filter(self::all(), static fn (string $key): bool => isset($required[$key]) && !\in_array($key, $permissions, true)));
    }

    /**
     * @param list<string> $permissions
     *
     * @return list<string> the keys that are not in the catalog
     */
    public static function unknown(array $permissions): array
    {
        return array_values(array_filter($permissions, static fn (string $key): bool => !self::has($key)));
    }

    /**
     * The known permissions of the set, without duplicates, in the order of the catalog.
     *
     * @param iterable<string> $permissions
     *
     * @return list<string>
     */
    public static function ordered(iterable $permissions): array
    {
        $set = [];
        foreach ($permissions as $permission) {
            $set[$permission] = true;
        }

        return array_values(array_filter(self::all(), static fn (string $key): bool => isset($set[$key])));
    }

    /**
     * The tree of the panel.
     *
     * @return list<array{key: string, label: string, permissions: list<array{key: string, label: string, description: string, requires: list<string>}>}>
     */
    public static function groups(): array
    {
        $groups = [];
        foreach (self::GROUPS as $key => $group) {
            $permissions = [];
            foreach ($group['permissions'] as $permission => [$label, $description, $requires]) {
                $permissions[] = ['key' => $permission, 'label' => $label, 'description' => $description, 'requires' => $requires];
            }
            $groups[] = ['key' => $key, 'label' => $group['label'], 'permissions' => $permissions];
        }

        return $groups;
    }
}
