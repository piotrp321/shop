import { Activity, ChartLine, FileDown, FileText, FileUp, History, KeyRound, LayoutDashboard, Package, Percent, Settings, ShieldCheck, ShoppingCart, Ticket, Truck, UserCog, Users, Warehouse } from "lucide-vue-next";
import type { Component } from "vue";
import type { RouteLocationNormalizedLoaded, RouteLocationRaw } from "vue-router";
import { can, type Permission } from "@/auth/permissions";
import { canExportAny } from "@/csv/csvExport";
import { canImportAny } from "@/csv/csvImport";
import type { StaffMe } from "@/stores/auth";

type Staff = StaffMe | null;
type CurrentRoute = Pick<RouteLocationNormalizedLoaded, "name" | "query">;

interface Visibility {
  /** Whether the staff member sees the entry; without it everyone does. Only hides: the API checks the access. */
  visible?: (staff: Staff) => boolean;
}

export interface MenuLeaf extends Visibility {
  kind: "leaf";
  id: string;
  label: string;
  to: RouteLocationRaw;
  icon?: Component;
  /** Whether the route is this item (forms and details belong to the item of their list). */
  matches: (route: CurrentRoute) => boolean;
  /** Of several matching items the one with the highest priority is the current one (default 0). */
  priority?: number;
}

export interface MenuGroup extends Visibility {
  kind: "group";
  id: string;
  label: string;
  icon?: Component;
  children: MenuEntry[];
}

export type MenuEntry = MenuLeaf | MenuGroup;

export interface MenuSection {
  id: string;
  title: string;
  entries: MenuEntry[];
}

const named =
  (...names: string[]) =>
  (route: CurrentRoute) =>
    typeof route.name === "string" && names.includes(route.name);

/** The entry is for the staff who have the permission (docs/features/staff-rbac/spec.md, „Panel”). */
const allowed = (permission: Permission) => (staff: Staff) => can(staff, permission);

const refundsToDo = (route: CurrentRoute) => route.name === "orders" && (route.query.refund === "pending" || route.query.refund === "overdue");

/** The menu of the panel (docs/features/admin-design/spec.md, „Powłoka”). */
export const MENU: MenuSection[] = [
  {
    id: "main",
    title: "Główne",
    entries: [{ kind: "leaf", id: "dashboard", label: "Pulpit", to: { name: "dashboard" }, icon: LayoutDashboard, matches: named("dashboard") }],
  },
  {
    id: "shop",
    title: "Sklep",
    entries: [
      {
        kind: "group",
        id: "catalog",
        label: "Katalog",
        icon: Package,
        children: [
          {
            kind: "leaf",
            id: "product-list",
            label: "Produkty",
            to: { name: "products" },
            matches: named("products", "product", "product-new", "product-edit"),
            visible: allowed("catalog.products.view"),
          },
          // The views hide the changes of the categories and the parameters from the staff without their permission.
          { kind: "leaf", id: "categories", label: "Kategorie", to: { name: "categories" }, matches: named("categories"), visible: allowed("catalog.products.view") },
          {
            kind: "leaf",
            id: "filterable-parameters",
            label: "Parametry filtrowalne",
            to: { name: "filterable-parameters" },
            matches: named("filterable-parameters"),
            visible: allowed("catalog.products.view"),
          },
          { kind: "leaf", id: "reviews", label: "Opinie", to: { name: "reviews" }, matches: named("reviews"), visible: allowed("catalog.reviews.moderate") },
        ],
      },
      {
        kind: "group",
        id: "warehouse",
        label: "Magazyn",
        icon: Warehouse,
        children: [
          // The views hide adding and changing warehouses and transfers from the staff without their permission.
          { kind: "leaf", id: "warehouses", label: "Magazyny", to: { name: "warehouses" }, matches: named("warehouses"), visible: allowed("inventory.stock.view") },
          { kind: "leaf", id: "inventory", label: "Stany magazynowe", to: { name: "inventory" }, matches: named("inventory"), visible: allowed("inventory.stock.view") },
          {
            kind: "leaf",
            id: "stock-transfers",
            label: "Przesunięcia",
            to: { name: "stock-transfers" },
            matches: named("stock-transfers", "stock-transfer-new", "stock-transfer"),
            visible: allowed("inventory.stock.view"),
          },
        ],
      },
      {
        kind: "group",
        id: "orders",
        label: "Zamówienia",
        icon: ShoppingCart,
        children: [
          { kind: "leaf", id: "order-list", label: "Lista zamówień", to: { name: "orders" }, matches: named("orders", "order-detail"), visible: allowed("orders.view") },
          {
            kind: "leaf",
            id: "return-requests",
            label: "Zgłoszenia",
            to: { name: "return-requests" },
            matches: named("return-requests", "return-request"),
            visible: allowed("returns.view"),
          },
          {
            kind: "leaf",
            id: "order-refunds",
            label: "Zwroty pieniędzy",
            to: { name: "orders", query: { refund: "pending" } },
            matches: refundsToDo,
            priority: 1,
            visible: allowed("finance.refunds.manage"),
          },
          {
            kind: "leaf",
            id: "payment-refunds",
            label: "Wpłaty do zwrotu",
            to: { name: "payment-refunds" },
            matches: named("payment-refunds"),
            visible: allowed("finance.refunds.manage"),
          },
          { kind: "leaf", id: "invoices", label: "Faktury", to: { name: "invoices" }, matches: named("invoices", "invoice"), visible: allowed("finance.invoices.view") },
        ],
      },
      { kind: "leaf", id: "customers", label: "Klienci", to: { name: "customers" }, icon: Users, matches: named("customers", "customer"), visible: allowed("customers.view") },
      {
        kind: "group",
        id: "reports",
        label: "Raporty",
        icon: ChartLine,
        visible: allowed("reports.sales.view"),
        children: [{ kind: "leaf", id: "reports-sales", label: "Sprzedaż", to: { name: "reports-sales" }, matches: named("reports-sales") }],
      },
    ],
  },
  {
    id: "marketing",
    title: "Marketing",
    entries: [
      {
        kind: "leaf",
        id: "promotions",
        label: "Promocje",
        to: { name: "promotions" },
        icon: Percent,
        matches: named("promotions", "promotion-new", "promotion"),
        visible: allowed("marketing.promotions.manage"),
      },
      {
        kind: "leaf",
        id: "discount-codes",
        label: "Kody rabatowe",
        to: { name: "discount-codes" },
        icon: Ticket,
        matches: named("discount-codes", "discount-code-new", "discount-code"),
        visible: allowed("marketing.discount_codes.manage"),
      },
      {
        kind: "group",
        id: "content",
        label: "Treści",
        icon: FileText,
        visible: allowed("marketing.content.manage"),
        children: [
          { kind: "leaf", id: "content-banners", label: "Banery", to: { name: "content-banners" }, matches: named("content-banners", "content-banner-new", "content-banner") },
          {
            kind: "leaf",
            id: "content-sections",
            label: "Sekcje strony głównej",
            to: { name: "content-sections" },
            matches: named("content-sections", "content-section-new", "content-section"),
          },
          { kind: "leaf", id: "content-pages", label: "Strony informacyjne", to: { name: "content-pages" }, matches: named("content-pages", "content-page") },
        ],
      },
    ],
  },
  {
    id: "system",
    title: "System",
    entries: [
      { kind: "leaf", id: "exports", label: "Eksporty", to: { name: "exports" }, icon: FileDown, matches: named("exports"), visible: canExportAny },
      { kind: "leaf", id: "imports", label: "Importy", to: { name: "imports" }, icon: FileUp, matches: named("imports"), visible: canImportAny },
      { kind: "leaf", id: "system", label: "Stan systemu", to: { name: "system" }, icon: Activity, matches: named("system"), visible: allowed("system.status.view") },
      {
        kind: "leaf",
        id: "shop-settings",
        label: "Ustawienia sklepu",
        to: { name: "shop-settings" },
        icon: Settings,
        matches: named("shop-settings"),
        visible: allowed("system.shop_settings.manage"),
      },
      { kind: "leaf", id: "audit-log", label: "Dziennik zmian", to: { name: "audit-log" }, icon: History, matches: named("audit-log"), visible: allowed("system.audit.view") },
      {
        kind: "leaf",
        id: "delivery",
        label: "Metody dostawy",
        to: { name: "delivery" },
        icon: Truck,
        matches: named("delivery", "delivery-method-new", "delivery-method"),
        visible: allowed("system.delivery_methods.view"),
      },
    ],
  },
  {
    // D2 of docs/features/staff-rbac/spec.md: the accounts, the roles and the rules of signing in, together.
    id: "staff-access",
    title: "Pracownicy i uprawnienia",
    entries: [
      { kind: "leaf", id: "staff", label: "Pracownicy", to: { name: "staff" }, icon: UserCog, matches: named("staff", "staff-new", "staff-member"), visible: allowed("staff.view") },
      {
        kind: "leaf",
        id: "roles",
        label: "Role i uprawnienia",
        to: { name: "roles" },
        icon: ShieldCheck,
        matches: named("roles", "role", "role-new", "role-edit"),
        visible: allowed("staff.view"),
      },
      {
        kind: "leaf",
        id: "login-settings",
        label: "Zasady logowania",
        to: { name: "login-settings" },
        icon: KeyRound,
        matches: named("login-settings"),
        visible: allowed("staff.login_policy.manage"),
      },
    ],
  },
];

function visibleEntries(entries: MenuEntry[], staff: Staff): MenuEntry[] {
  return entries.flatMap((entry): MenuEntry[] => {
    if (entry.visible !== undefined && !entry.visible(staff)) {
      return [];
    }
    if (entry.kind === "leaf") {
      return [entry];
    }
    const children = visibleEntries(entry.children, staff);
    return children.length === 0 ? [] : [{ ...entry, children }];
  });
}

/** The menu for a staff member (null until `/me` is loaded: only what every staff member may read). */
export function menuFor(staff: Staff): MenuSection[] {
  return MENU.map((section) => ({ ...section, entries: visibleEntries(section.entries, staff) })).filter((section) => section.entries.length > 0);
}

/** The leaves of the menu in order, each with the ids of the groups it sits in (outermost first). */
export function leavesOf(sections: MenuSection[]): { leaf: MenuLeaf; groups: string[] }[] {
  const found: { leaf: MenuLeaf; groups: string[] }[] = [];
  const walk = (entries: MenuEntry[], groups: string[]) => {
    for (const entry of entries) {
      if (entry.kind === "leaf") {
        found.push({ leaf: entry, groups });
      } else {
        walk(entry.children, [...groups, entry.id]);
      }
    }
  };
  for (const section of sections) {
    walk(section.entries, []);
  }
  return found;
}

/** The current item: of the matching ones the highest priority, the first on a tie; null when none matches. */
export function currentLeaf(sections: MenuSection[], route: CurrentRoute): { leaf: MenuLeaf; groups: string[] } | null {
  let best: { leaf: MenuLeaf; groups: string[] } | null = null;
  for (const candidate of leavesOf(sections)) {
    if (candidate.leaf.matches(route) && (best === null || (candidate.leaf.priority ?? 0) > (best.leaf.priority ?? 0))) {
      best = candidate;
    }
  }
  return best;
}
