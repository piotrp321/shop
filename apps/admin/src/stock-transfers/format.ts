import type { components } from "@/api/schema";

export type StockTransferStatus = components["schemas"]["StockTransferResponse"]["status"];
export type WarehouseRef = components["schemas"]["WarehouseRefResponse"];

/** The variants of `Badge` that are the status colours of the panel. */
type BadgeVariant = "info" | "success" | "neutral" | "warning";

const statuses: Record<StockTransferStatus, { label: string; variant: BadgeVariant }> = {
  created: { label: "Utworzone", variant: "info" },
  in_transit: { label: "W drodze", variant: "warning" },
  received: { label: "Przyjęte", variant: "success" },
  cancelled: { label: "Anulowane", variant: "neutral" },
};

/** The label and the `Badge` variant of a status the API reports; a status the panel does not know is shown as it came. */
export function statusLabel(status: StockTransferStatus): { label: string; variant: BadgeVariant } {
  return statuses[status] ?? { label: status, variant: "neutral" };
}

export const STATUS_FILTER_OPTIONS: { label: string; value: "all" | StockTransferStatus }[] = [
  { label: "Wszystkie", value: "all" },
  { label: "Utworzone", value: "created" },
  { label: "W drodze", value: "in_transit" },
  { label: "Przyjęte", value: "received" },
  { label: "Anulowane", value: "cancelled" },
];

/** A warehouse of a transfer as the panel names it: its code, then its name. */
export function warehouseRefLabel(warehouse: WarehouseRef): string {
  return `${warehouse.code} — ${warehouse.name}`;
}

/** The route of a transfer: „źródło → cel” by the codes of the warehouses. */
export function routeLabel(source: WarehouseRef, destination: WarehouseRef): string {
  return `${source.code} → ${destination.code}`;
}

/** The lines and the units of a transfer as the API counted them. */
export function formatSize(lineCount: number, totalQuantity: number): string {
  return `${lineCount} poz. / ${totalQuantity} szt.`;
}

/** Who made a step; the demo data has no staff member. */
export function actorLabel(actorName: string | null): string {
  return actorName ?? "Dane demo";
}
