import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { afterEach, describe, expect, it } from "vitest";
import { defineComponent, h, ref } from "vue";
import PermissionTree from "@/roles/PermissionTree.vue";
import type { CatalogGroup } from "@/roles/permissionTree";

const CATALOG: CatalogGroup[] = [
  {
    key: "orders",
    label: "Zamówienia",
    permissions: [
      { key: "orders.view", label: "Podgląd zamówień", description: "Lista i karty.", requires: [] },
      { key: "orders.cancel", label: "Anulowanie zamówień", description: "Przed wysyłką.", requires: ["orders.view"] },
    ],
  },
  {
    key: "staff",
    label: "Pracownicy",
    permissions: [{ key: "staff.view", label: "Podgląd pracowników", description: "", requires: [] }],
  },
];

let wrapper: VueWrapper | undefined;

afterEach(() => {
  wrapper?.unmount();
  wrapper = undefined;
  document.body.innerHTML = "";
});

/** The tree in a parent that keeps the model, as the forms do. */
async function mountTree(initial: string[], allowed: (key: string) => boolean = () => true) {
  const selected = ref(initial);
  const Host = defineComponent({
    setup: () => () => h(PermissionTree, { catalog: CATALOG, label: "Uprawnienia roli", allowed, modelValue: selected.value, "onUpdate:modelValue": (value: string[]) => (selected.value = value) }),
  });
  wrapper = mount(Host, { attachTo: document.body });
  await flushPromises();
  return { wrapper, selected };
}

const item = (key: string) => wrapper!.get(`[data-permission="${key}"]`);
const group = (key: string) => wrapper!.get(`[data-group="${key}"]`);

describe("PermissionTree", () => {
  it("is a named tree whose items say their state, with a partly checked branch as mixed", async () => {
    await mountTree(["orders.view"]);

    expect(wrapper!.get("[role=tree]").attributes("aria-label")).toBe("Uprawnienia roli");
    expect(group("orders").attributes("aria-checked")).toBe("mixed");
    expect(group("orders").attributes("aria-expanded")).toBe("true");
    expect(item("orders.view").attributes("aria-checked")).toBe("true");
    expect(item("orders.cancel").attributes("aria-checked")).toBe("false");
    expect(wrapper!.get("[data-testid=permission-group-count]").text()).toContain("1 z 2");
    // A branch without a checked permission starts collapsed.
    expect(group("staff").attributes("aria-expanded")).toBe("false");
  });

  it("checks a permission with its requirement on click and says what requires it", async () => {
    const { selected } = await mountTree(["orders.view"]);
    await item("orders.view").trigger("click");
    expect(selected.value).toEqual([]);

    await group("orders").trigger("click");
    await flushPromises();
    expect(selected.value).toEqual(["orders.view", "orders.cancel"]);
    expect(group("orders").attributes("aria-checked")).toBe("true");
    expect(item("orders.view").get("[data-testid=permission-required-by]").text()).toContain("Anulowanie zamówień");
  });

  it("toggles with Enter and Space on the focused item, and unchecks the dependants with their requirement", async () => {
    const { selected } = await mountTree(["orders.view", "orders.cancel"]);

    const view = item("orders.view").element as HTMLElement;
    view.focus();
    await item("orders.view").trigger("keydown", { key: "Enter" });
    await flushPromises();
    expect(selected.value).toEqual([]);

    await item("orders.cancel").trigger("keydown", { key: " " });
    await flushPromises();
    expect(selected.value).toEqual(["orders.view", "orders.cancel"]);
  });

  it("expands and collapses a branch by its caret without changing the selection", async () => {
    const { selected } = await mountTree([]);

    await group("staff").get("[data-caret]").trigger("click");
    await flushPromises();

    expect(group("staff").attributes("aria-expanded")).toBe("true");
    expect(wrapper!.find(`[data-permission="staff.view"]`).exists()).toBe(true);
    expect(selected.value).toEqual([]);
  });

  it("disables a permission the staff member does not have, says why, and leaves it unchanged", async () => {
    const { selected } = await mountTree(["orders.view"], (key) => key !== "orders.cancel");

    expect(item("orders.cancel").attributes("aria-disabled")).toBe("true");
    expect(item("orders.cancel").find("[data-testid=permission-not-allowed]").exists()).toBe(true);
    await item("orders.cancel").trigger("click");
    await flushPromises();
    expect(selected.value).toEqual(["orders.view"]);

    // The branch stays partly checked; a click unchecks what of it may be changed, the next one checks it again.
    await group("orders").trigger("click");
    await flushPromises();
    expect(selected.value).toEqual([]);
    await group("orders").trigger("click");
    await flushPromises();
    expect(selected.value).toEqual(["orders.view"]);
  });
});
