import { AlertTriangle, BanknoteArrowDown, ClipboardList, CreditCard, FileX, ImageOff, MessageSquare, MessageSquareWarning, PackageCheck, PackageMinus, PackageSearch, Percent, Ticket, Undo2 } from "lucide-vue-next";
import type { Component } from "vue";
import type { RouteLocationRaw } from "vue-router";
import { can, type Permission } from "@/auth/permissions";
import type { StaffMe } from "@/stores/auth";
import type { KpiTone } from "./KpiTile.vue";
import type { Dashboard } from "./useDashboard";

type Queues = Dashboard["queues"];
type Count = NonNullable<Queues[keyof Queues]>;

export interface TodoItem {
  id: string;
  label: string;
  description: string;
  to: RouteLocationRaw;
  icon: Component;
  tone: KpiTone;
  /** The permission of the screen the row leads to; the card only hides it, the screen is guarded by the API. */
  permission: Permission;
  /** The queue of the dashboard whose count the row shows; a row without one is a plain link. */
  queue?: keyof Queues;
}

/** A row with the count of its queue as text (`null` while the dashboard is not loaded, and for a row without a queue). */
export interface TodoRow extends TodoItem {
  count: string | null;
}

/**
 * The rows of „Do obsługi” (docs/features/admin-design/spec.md, „Pulpit i Stan systemu”): each queue links to its
 * filtered list and shows its count.
 */
export const TODO: TodoItem[] = [
  {
    id: "paid",
    label: "Opłacone do wysłania",
    description: "Zamówienia opłacone, które czekają na wysyłkę.",
    to: { name: "orders", query: { status: "paid" } },
    icon: PackageCheck,
    tone: "blue",
    permission: "orders.view",
    queue: "paidToShip",
  },
  {
    id: "new",
    label: "Czekają na płatność",
    description: "Zamówienia złożone, ale jeszcze nieopłacone.",
    to: { name: "orders", query: { status: "new" } },
    icon: CreditCard,
    tone: "amber",
    permission: "orders.pending_payments.view",
    queue: "awaitingPayment",
  },
  {
    id: "return-requests",
    label: "Zgłoszenia do decyzji",
    description: "Zwroty i reklamacje klientów, które czekają na decyzję.",
    to: { name: "return-requests" },
    icon: ClipboardList,
    tone: "blue",
    permission: "returns.view",
    queue: "returnRequests",
  },
  {
    id: "overdue-complaints",
    label: "Reklamacje po terminie",
    description: "Reklamacje bez odpowiedzi po 14 dniach (art. 7a).",
    to: { name: "return-requests", query: { kind: "complaint" } },
    icon: MessageSquareWarning,
    tone: "amber",
    permission: "returns.view",
    queue: "overdueComplaints",
  },
  {
    id: "refunds",
    label: "Zwroty pieniędzy",
    description: "Zwroty pieniędzy, które trzeba jeszcze wykonać.",
    to: { name: "orders", query: { refund: "pending" } },
    icon: Undo2,
    tone: "violet",
    permission: "finance.refunds.manage",
    queue: "pendingRefunds",
  },
  {
    id: "overdue-refunds",
    label: "Zwroty po terminie",
    description: "Zwroty pieniędzy, których termin już minął.",
    to: { name: "orders", query: { refund: "overdue" } },
    icon: AlertTriangle,
    tone: "amber",
    permission: "finance.refunds.manage",
    queue: "overdueRefunds",
  },
  {
    id: "payment-refunds",
    label: "Wpłaty do zwrotu",
    description: "Płatności, które trzeba oddać klientowi.",
    to: { name: "payment-refunds" },
    icon: BanknoteArrowDown,
    tone: "violet",
    permission: "finance.refunds.manage",
    queue: "paymentRefunds",
  },
  {
    id: "ksef-rejected",
    label: "Odrzucone w KSeF",
    description: "Faktury, których KSeF nie przyjął.",
    to: { name: "invoices", query: { ksefStatus: "rejected" } },
    icon: FileX,
    tone: "amber",
    permission: "finance.invoices.manage",
    queue: "rejectedInKsef",
  },
  {
    id: "inventory",
    label: "Stany magazynowe",
    description: "Warianty, których nie ma na stanie.",
    to: { name: "inventory", query: { level: "out_of_stock" } },
    icon: PackageMinus,
    tone: "teal",
    permission: "inventory.stock.change",
    queue: "outOfStockVariants",
  },
  {
    id: "low-stock",
    label: "Niski stan",
    description: "Warianty z kilkoma ostatnimi sztukami.",
    to: { name: "inventory", query: { level: "low_stock" } },
    icon: PackageSearch,
    tone: "amber",
    permission: "inventory.stock.change",
    queue: "lowStockVariants",
  },
  {
    id: "without-images",
    label: "Produkty bez zdjęć",
    description: "Produkty, którym trzeba dodać zdjęcia.",
    to: { name: "products", query: { images: "none" } },
    icon: ImageOff,
    tone: "violet",
    permission: "catalog.products.manage",
    queue: "productsWithoutImages",
  },
  {
    id: "reviews",
    label: "Opinie do moderacji",
    description: "Opinie klientów, które czekają na publikację.",
    to: { name: "reviews" },
    icon: MessageSquare,
    tone: "amber",
    permission: "catalog.reviews.moderate",
    queue: "pendingReviews",
  },
  {
    id: "promotions",
    label: "Aktywne promocje",
    description: "Promocje, które trwają teraz.",
    to: { name: "promotions", query: { status: "active" } },
    icon: Percent,
    tone: "green",
    permission: "marketing.promotions.manage",
  },
  {
    id: "discount-codes",
    label: "Kody rabatowe",
    description: "Kody rabatowe, które można teraz wykorzystać.",
    to: { name: "discount-codes", query: { status: "active" } },
    icon: Ticket,
    tone: "blue",
    permission: "marketing.discount_codes.manage",
  },
];

/** A count of a queue as text: the number, and „1000+” when the API stopped counting at its limit. */
export function formatCount(count: Count): string {
  return count.capped ? `${count.value}+` : String(count.value);
}

/**
 * The rows for a staff member, in the order of the list; a row shows when the member has its permission. With the
 * dashboard loaded a queue the API gave null (the member has no access to it) has no row and the others carry their
 * count; before that (loading, or the request failed) the rows of the permissions show without counts.
 */
export function todoFor(staff: StaffMe | null, queues: Queues | null = null): TodoRow[] {
  if (staff === null) {
    return [];
  }
  return TODO.filter((item) => can(staff, item.permission))
    .filter((item) => queues === null || item.queue === undefined || queues[item.queue] !== null)
    .map((item) => {
      const count = queues === null || item.queue === undefined ? null : queues[item.queue];
      return { ...item, count: count === null ? null : formatCount(count) };
    });
}
