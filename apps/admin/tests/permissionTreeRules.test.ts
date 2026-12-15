import { describe, expect, it } from "vitest";
import { type CatalogGroup, groupState, permissionLabel, requiredBy, toggle, toggleGroup, withDependants, withRequirements } from "@/roles/permissionTree";

// A catalog with a chain across groups: cancel requires view, refund requires cancel and the invoices view.
const CATALOG: CatalogGroup[] = [
  {
    key: "orders",
    label: "Zamówienia",
    permissions: [
      { key: "orders.view", label: "Podgląd", description: "", requires: [] },
      { key: "orders.cancel", label: "Anulowanie", description: "", requires: ["orders.view"] },
      { key: "orders.export", label: "Eksport", description: "", requires: ["orders.view"] },
    ],
  },
  {
    key: "finance",
    label: "Finanse",
    permissions: [
      { key: "finance.invoices.view", label: "Faktury", description: "", requires: [] },
      { key: "finance.refunds.manage", label: "Zwroty", description: "", requires: ["orders.cancel", "finance.invoices.view"] },
    ],
  },
];

describe("permission tree rules", () => {
  it("closes the requirements and the dependants transitively", () => {
    expect([...withRequirements(CATALOG, "finance.refunds.manage")].sort()).toEqual(["finance.invoices.view", "finance.refunds.manage", "orders.cancel", "orders.view"]);
    expect([...withDependants(CATALOG, "orders.view")].sort()).toEqual(["finance.refunds.manage", "orders.cancel", "orders.export", "orders.view"]);
  });

  it("checks a permission with everything it requires, in catalog order whatever the order of clicks", () => {
    expect(toggle(CATALOG, [], "finance.refunds.manage", true)).toEqual(["orders.view", "orders.cancel", "finance.invoices.view", "finance.refunds.manage"]);
    expect(toggle(CATALOG, ["finance.invoices.view"], "orders.view", true)).toEqual(["orders.view", "finance.invoices.view"]);
  });

  it("unchecks a permission with everything that depends on it, and keeps the rest", () => {
    const all = ["orders.view", "orders.cancel", "orders.export", "finance.invoices.view", "finance.refunds.manage"];

    expect(toggle(CATALOG, all, "orders.cancel", false)).toEqual(["orders.view", "orders.export", "finance.invoices.view"]);
    expect(toggle(CATALOG, all, "orders.view", false)).toEqual(["finance.invoices.view"]);
  });

  it("refuses a change whose cascade touches a permission the staff member may not give or take", () => {
    const allowed = (key: string) => key !== "finance.invoices.view";
    const full = ["orders.view", "orders.cancel", "finance.invoices.view", "finance.refunds.manage"];

    expect(toggle(CATALOG, [], "finance.refunds.manage", true, allowed)).toEqual([]);
    expect(toggle(CATALOG, full, "finance.invoices.view", false, allowed)).toEqual(full);
    expect(toggle(CATALOG, [], "orders.cancel", true, allowed)).toEqual(["orders.view", "orders.cancel"]);
  });

  it("checks and unchecks a whole branch with the requirements outside it, skipping what is not allowed", () => {
    expect(toggleGroup(CATALOG, [], "finance", true)).toEqual(["orders.view", "orders.cancel", "finance.invoices.view", "finance.refunds.manage"]);
    expect(toggleGroup(CATALOG, ["orders.view", "orders.cancel", "finance.invoices.view", "finance.refunds.manage"], "orders", false)).toEqual(["finance.invoices.view"]);
    expect(toggleGroup(CATALOG, [], "orders", true, (key) => key !== "orders.export")).toEqual(["orders.view", "orders.cancel"]);
  });

  it("says whether a branch is checked, unchecked or partly checked", () => {
    const orders = CATALOG[0]!;

    expect(groupState(orders, [])).toBe(false);
    expect(groupState(orders, ["orders.view"])).toBe("indeterminate");
    expect(groupState(orders, ["orders.view", "orders.cancel", "orders.export"])).toBe(true);
  });

  it("names the checked permissions that require a permission, and labels a key with its group", () => {
    expect(requiredBy(CATALOG, ["orders.view", "orders.cancel", "finance.invoices.view", "finance.refunds.manage"], "orders.cancel")).toEqual(["Zwroty"]);
    expect(requiredBy(CATALOG, ["orders.view"], "orders.view")).toEqual([]);
    expect(permissionLabel(CATALOG, "orders.cancel")).toBe("Zamówienia: Anulowanie");
    expect(permissionLabel(CATALOG, "gone.key")).toBe("gone.key");
  });
});
