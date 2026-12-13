import { Activity, ChartLine, FileDown, FileText, FileUp, LayoutDashboard, Package, Percent, Settings, ShoppingCart, Ticket, Truck, UserCog, Users } from "lucide-vue-next";
import type { Component } from "vue";
import type { RouteLocationNormalizedLoaded, RouteLocationRaw } from "vue-router";
import { canCompleteRefunds, canManageContent, canManageDelivery, canManageDiscountCodes, canManageInvoices, canManageProducts, canManagePromotions, canManageShopSettings, canManageStaffSecurity, canModerateReviews, canViewCustomers, canViewOrders, canViewSales, canViewSystem } from "@/auth/permissions";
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
            kind: "group",
            id: "products",
            label: "Produkty",
            children: [
              { kind: "leaf", id: "product-list", label: "Lista produktów", to: { name: "products" }, matches: named("products", "product") },
              { kind: "leaf", id: "product-new", label: "Dodaj produkt", to: { name: "product-new" }, matches: named("product-new"), visible: canManageProducts },
            ],
          },
          { kind: "leaf", id: "categories", label: "Kategorie", to: { name: "categories" }, matches: named("categories") },
          // Every staff member reads the list of filterable parameters; changing it is for admin and marketing (the view hides it).
          {
            kind: "leaf",
            id: "filterable-parameters",
            label: "Parametry filtrowalne",
            to: { name: "filterable-parameters" },
            matches: named("filterable-parameters"),
          },
          { kind: "leaf", id: "prices", label: "Ceny", to: { name: "prices" }, matches: named("prices") },
          { kind: "leaf", id: "inventory", label: "Stany magazynowe", to: { name: "inventory" }, matches: named("inventory") },
          // Every staff member reads the warehouses; adding and editing them is for admin and warehouse (the view hides it).
          { kind: "leaf", id: "warehouses", label: "Magazyny", to: { name: "warehouses" }, matches: named("warehouses") },
          // Every staff member reads the transfers; creating and changing them is for admin and warehouse (the views hide it).
          {
            kind: "leaf",
            id: "stock-transfers",
            label: "Przesunięcia",
            to: { name: "stock-transfers" },
            matches: named("stock-transfers", "stock-transfer-new", "stock-transfer"),
          },
          { kind: "leaf", id: "reviews", label: "Opinie", to: { name: "reviews" }, matches: named("reviews"), visible: canModerateReviews },
        ],
      },
      {
        kind: "group",
        id: "orders",
        label: "Zamówienia",
        icon: ShoppingCart,
        visible: canViewOrders,
        children: [
          { kind: "leaf", id: "order-list", label: "Lista zamówień", to: { name: "orders" }, matches: named("orders", "order-detail") },
          {
            kind: "leaf",
            id: "return-requests",
            label: "Zgłoszenia",
            to: { name: "return-requests" },
            matches: named("return-requests", "return-request"),
          },
          {
            kind: "leaf",
            id: "order-refunds",
            label: "Zwroty do wykonania",
            to: { name: "orders", query: { refund: "pending" } },
            matches: refundsToDo,
            priority: 1,
            visible: canCompleteRefunds,
          },
          {
            kind: "leaf",
            id: "payment-refunds",
            label: "Zwroty płatności",
            to: { name: "payment-refunds" },
            matches: named("payment-refunds"),
            visible: canCompleteRefunds,
          },
          { kind: "leaf", id: "invoices", label: "Faktury", to: { name: "invoices" }, matches: named("invoices", "invoice"), visible: canManageInvoices },
        ],
      },
      { kind: "leaf", id: "customers", label: "Klienci", to: { name: "customers" }, icon: Users, matches: named("customers", "customer"), visible: canViewCustomers },
      {
        kind: "leaf",
        id: "delivery",
        label: "Dostawa",
        to: { name: "delivery" },
        icon: Truck,
        matches: named("delivery", "delivery-method-new", "delivery-method"),
        visible: canManageDelivery,
      },
      {
        kind: "group",
        id: "reports",
        label: "Raporty",
        icon: ChartLine,
        visible: canViewSales,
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
        visible: canManagePromotions,
      },
      {
        kind: "leaf",
        id: "discount-codes",
        label: "Kody rabatowe",
        to: { name: "discount-codes" },
        icon: Ticket,
        matches: named("discount-codes", "discount-code-new", "discount-code"),
        visible: canManageDiscountCodes,
      },
      {
        kind: "group",
        id: "content",
        label: "Treści",
        icon: FileText,
        visible: canManageContent,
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
      { kind: "leaf", id: "system", label: "Stan systemu", to: { name: "system" }, icon: Activity, matches: named("system"), visible: canViewSystem },
      {
        kind: "leaf",
        id: "shop-settings",
        label: "Ustawienia sklepu",
        to: { name: "shop-settings" },
        icon: Settings,
        matches: named("shop-settings"),
        visible: canManageShopSettings,
      },
      { kind: "leaf", id: "staff", label: "Pracownicy", to: { name: "staff" }, icon: UserCog, matches: named("staff", "staff-member"), visible: canManageStaffSecurity },
      { kind: "leaf", id: "login-settings", label: "Ustawienia logowania", to: { name: "login-settings" }, icon: Settings, matches: named("login-settings"), visible: canManageStaffSecurity },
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
