import { getApiClient } from "@/api/client";
import { problemDetail, violationsOf } from "@/api/problem";
import type { components } from "@/api/schema";
import { can, type Permission } from "@/auth/permissions";
import { OVERLOAD_MESSAGE } from "@/composables/listOverload";
import type { StaffMe } from "@/stores/auth";

export type ExportJob = components["schemas"]["ExportResponse"];

/** The grids with a CSV export (docs/features/csv-transfer/spec.md, „Gridy i kolumny”). */
export type ExportType =
  | "products"
  | "prices"
  | "stock"
  | "orders"
  | "customers"
  | "payment_refunds"
  | "return_requests"
  | "reviews"
  | "promotions"
  | "discount_codes"
  | "warehouses"
  | "sales_report"
  | "audit";

/** The filters of a grid by the names of its query parameters, every value a text. */
export type ExportFilters = Record<string, string>;

/** Each grid with the permission its export needs (docs/features/staff-rbac/spec.md, „Katalog”). */
const TYPES: Record<ExportType, { label: string; permission: Permission }> = {
  products: { label: "Produkty", permission: "catalog.products.export" },
  prices: { label: "Ceny", permission: "pricing.prices.export" },
  stock: { label: "Stany magazynowe", permission: "inventory.stock.export" },
  orders: { label: "Zamówienia", permission: "orders.export" },
  customers: { label: "Klienci", permission: "customers.export" },
  payment_refunds: { label: "Wpłaty do zwrotu", permission: "finance.refunds.export" },
  return_requests: { label: "Zgłoszenia", permission: "returns.export" },
  reviews: { label: "Opinie", permission: "catalog.reviews.moderate" },
  promotions: { label: "Promocje", permission: "marketing.promotions.export" },
  discount_codes: { label: "Kody rabatowe", permission: "marketing.discount_codes.export" },
  warehouses: { label: "Magazyny", permission: "inventory.stock.export" },
  sales_report: { label: "Raport sprzedaży", permission: "reports.sales.view" },
  audit: { label: "Dziennik zmian", permission: "system.audit.export" },
};

/** The Polish name of a grid; a type the panel does not know is shown as the API sent it. */
export function exportTypeLabel(type: string): string {
  return type in TYPES ? TYPES[type as ExportType].label : type;
}

/** The grids the staff member may export (U2), in the order of the list of the exports; only hides choices, the API checks it. */
export function exportTypesFor(staff: StaffMe | null): { value: ExportType; label: string }[] {
  return (Object.keys(TYPES) as ExportType[]).filter((type) => canExport(staff, type)).map((type) => ({ value: type, label: TYPES[type].label }));
}

/** Whether the value is a grid the panel knows: the address of the list of the exports is closed to these. */
export const isExportType = (value: string): value is ExportType => Object.hasOwn(TYPES, value);

export type TransferBadgeVariant = "info" | "warning" | "success" | "danger" | "neutral";

/** The statuses of an export job with their Polish names and the colour of their badge: the list and its filter use these. */
export const EXPORT_STATUSES: Record<ExportJob["status"], { label: string; variant: TransferBadgeVariant }> = {
  pending: { label: "W kolejce", variant: "neutral" },
  running: { label: "W toku", variant: "info" },
  completed: { label: "Gotowy", variant: "success" },
  failed: { label: "Błąd", variant: "danger" },
  cancelled: { label: "Anulowany", variant: "neutral" },
};

/** Whether the staff member may export the grid (U2); only hides the button, the API checks it. */
export function canExport(staff: StaffMe | null, type: ExportType): boolean {
  return can(staff, TYPES[type].permission);
}

/** Whether the staff member may export any grid: the menu item and the route „Eksporty”. */
export function canExportAny(staff: StaffMe | null): boolean {
  return (Object.keys(TYPES) as ExportType[]).some((type) => canExport(staff, type));
}

/** Hands a file to the browser to save under the given name (the files of an invoice). */
export function saveFile(file: Blob, fileName: string): void {
  const url = URL.createObjectURL(file);
  const link = document.createElement("a");
  link.href = url;
  link.download = fileName;
  link.hidden = true;
  document.body.append(link);
  link.click();
  link.remove();
  // The browser reads the address when the download starts, after this task: it is released a moment later.
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}

/** The query of a list as filters of an export: every value a text, the empty ones left out. */
export function exportFilters(query: object): ExportFilters {
  return Object.fromEntries(
    Object.entries(query).flatMap(([name, value]: [string, unknown]) => ((typeof value === "string" && value !== "") || typeof value === "number" ? [[name, String(value)]] : [])),
  );
}

export const STORAGE_FULL_MESSAGE = "Pliki eksportów zajmują całe miejsce. Usuń stare eksporty.";
export const TOO_MANY_MESSAGE = "Masz już 3 eksporty w toku. Poczekaj na ich zakończenie.";

function failureMessage(status: number, body: unknown): string {
  switch (status) {
    case 400:
    case 422:
      return violationsOf(body)[0]?.title ?? problemDetail(body) ?? `Nieprawidłowe filtry eksportu (HTTP ${status}).`;
    case 403:
      return "Nie masz uprawnień do eksportu tej listy.";
    case 404:
      return problemDetail(body) ?? "Wybrana kategoria już nie istnieje. Wybierz inną.";
    case 409:
      return STORAGE_FULL_MESSAGE;
    case 429:
      return TOO_MANY_MESSAGE;
    case 503:
      return OVERLOAD_MESSAGE;
    default:
      return `Nie udało się dodać eksportu (HTTP ${status}).`;
  }
}

/** How the creation of an export ended: the job, or what the panel says. */
export type CreateExportResult = { job: ExportJob } | { error: string };

/**
 * Starts the CSV export of a grid with its filters (docs/features/csv-transfer/spec.md, E1, P1): `POST /api/v1/admin/exports`.
 * The API checks the filters with the rules of the list and answers 202 with a pending job; the file is written by the
 * workers and downloaded from „Eksporty”.
 */
export async function createExport(type: string, filters: ExportFilters): Promise<CreateExportResult> {
  try {
    const result = await getApiClient().POST("/api/v1/admin/exports", { body: { type, filters } });
    if (result.data) {
      return { job: result.data };
    }
    return { error: failureMessage(result.response.status, result.error) };
  } catch {
    return { error: "Nie udało się dodać eksportu. Sprawdź połączenie z API." };
  }
}
