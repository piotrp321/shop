import { can } from "@/auth/permissions";
import type { StaffMe } from "@/stores/auth";

/**
 * The name of the way into the product form for a staff member who does not change products but changes their prices or
 * stocks (the form is read-only then, with the card „Ceny i stany” working); null when they change neither.
 */
export function offerChangeLabel(staff: StaffMe | null): string | null {
  const prices = can(staff, "pricing.prices.change");
  const stock = can(staff, "inventory.stock.change");
  if (prices && stock) {
    return "Zmień ceny i stany";
  }
  return prices ? "Zmień ceny" : stock ? "Zmień stany" : null;
}
