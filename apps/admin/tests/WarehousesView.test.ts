import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import type { components } from "@/api/schema";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import WarehousesView from "@/views/WarehousesView.vue";

type Warehouse = components["schemas"]["WarehouseResponse"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post, PUT: mocks.put }) }));

const LIST = "/api/v1/admin/warehouses";
const ONE = "/api/v1/admin/warehouses/{id}";
const TYPE = "tag:piotrp321.github.io,2026:shop/problems/";

const warehouse = (warehouseId: string, code: string, name: string, priority: number, version = 1): Warehouse => ({ warehouseId, code, name, priority, street: null, postalCode: null, city: null, contactPerson: null, email: null, phone: null, version });
const MAIN = warehouse("w-1", "GLOWNY", "Magazyn główny", 1, 3);
const KRAKOW = { ...warehouse("w-2", "KRK", "Magazyn Kraków", 20), street: "ul. Wielicka 10", postalCode: "30-552", city: "Kraków", contactPerson: "Jan Nowak", email: "krk@sklep.test", phone: null };
const listed = (items: Warehouse[]) => ({ data: { items }, response: { status: 200 } });
const problem = (status: number, body: object) => ({ data: undefined, error: body, response: { status } });

let wrapper: VueWrapper | undefined;
let successToast: MockInstance<typeof toast.success>;

beforeEach(() => {
  for (const mock of Object.values(mocks)) mock.mockReset();
  mocks.get.mockImplementation(async () => listed([MAIN, KRAKOW]));
  successToast = vi.spyOn(toast, "success").mockImplementation(() => 1);
});

afterEach(() => {
  wrapper?.unmount();
  wrapper = undefined;
  document.body.innerHTML = "";
  vi.restoreAllMocks();
});

async function mountView(roles: StaffMe["roles"] = ["admin"]) {
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = { id: "u1", username: "anna", roles };
  const empty = { template: "<div />" };
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: "/warehouses", name: "warehouses", component: empty }, { path: "/", name: "dashboard", component: empty }, { path: "/exports", name: "exports", component: empty }] });
  await router.push("/warehouses");
  const mounted = mount(WarehousesView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return mounted;
}

const rows = () => wrapper!.findAll("[data-testid=warehouse-row]");
const cells = () => rows().map((row) => [row.get("[data-testid=warehouse-code]").text(), row.get("[data-testid=warehouse-name]").text(), row.get("[data-testid=warehouse-priority]").text()]);
const dialog = () => document.body.querySelector<HTMLElement>("[data-testid=warehouse-dialog]");
const field = (id: string) => document.getElementById(id) as HTMLInputElement;

async function click(element: Element | null | undefined) {
  (element as HTMLElement).click();
  await flushPromises();
}

async function fill(id: string, value: string) {
  const input = field(id);
  input.value = value;
  input.dispatchEvent(new Event("input", { bubbles: true }));
  await flushPromises();
}

async function submit() {
  await click(dialog()!.querySelector("[data-testid=save-warehouse]"));
}

describe("WarehousesView: the screen and its states", () => {
  it("has the H1 „Magazyny”, the crumbs „Pulpit › Sklep › Katalog › Magazyny” and a row per warehouse in the order of the API", async () => {
    mocks.get.mockImplementation(async () => listed([MAIN, KRAKOW]));
    wrapper = await mountView();

    expect(wrapper.get("h1").text()).toBe("Magazyny");
    const crumbs = wrapper.get("nav[aria-label=Okruszki]");
    expect(crumbs.text()).toMatch(/^Pulpit.*Sklep.*Katalog.*Magazyny$/);
    expect(crumbs.get("[aria-current=page]").text()).toBe("Magazyny");
    expect(mocks.get).toHaveBeenCalledWith(LIST);
    expect(wrapper.get("[role=region]").attributes("aria-label")).toBe("Lista magazynów");
    expect(cells()).toEqual([
      ["GLOWNY", "Magazyn główny", "1"],
      ["KRK", "Magazyn Kraków", "20"],
    ]);
    expect(rows().map((row) => [row.get("[data-testid=warehouse-location]").text(), row.get("[data-testid=warehouse-contact]").text()])).toEqual([
      ["—", "—"],
      ["ul. Wielicka 10, 30-552 Kraków", "Jan Nowakkrk@sklep.test"],
    ]);
  });

  it("shows the skeleton while the list loads", async () => {
    mocks.get.mockImplementation(() => new Promise(() => {}));
    wrapper = await mountView();

    expect(wrapper.find("[data-testid=list-loading]").exists()).toBe(true);
    expect(rows()).toHaveLength(0);
  });

  it("says the list is empty and offers the first warehouse to those who may add one", async () => {
    mocks.get.mockImplementation(async () => listed([]));
    wrapper = await mountView();

    expect(wrapper.get("[data-testid=empty]").text()).toContain("Nie ma jeszcze żadnych magazynów.");
    expect(wrapper.find("[data-testid=empty-add-warehouse]").exists()).toBe(true);
    wrapper.unmount();
    wrapper = await mountView(["support"]);
    expect(wrapper.find("[data-testid=empty]").exists()).toBe(true);
    expect(wrapper.find("[data-testid=empty-add-warehouse]").exists()).toBe(false);
  });

  it("says the load failed in an alert with „Spróbuj ponownie”, and loads again", async () => {
    mocks.get.mockImplementationOnce(async () => ({ data: undefined, response: { status: 500 } }));
    wrapper = await mountView();

    const alert = wrapper.get("[data-testid=warehouses-error]");
    expect(alert.attributes("role")).toBe("alert");
    expect(alert.text()).toContain("Nie udało się pobrać magazynów (HTTP 500).");
    await click(wrapper.get("[data-testid=retry]").element);
    expect(wrapper.find("[data-testid=warehouses-error]").exists()).toBe(false);
    expect(rows()).toHaveLength(2);
  });
});

describe("WarehousesView: who may change the warehouses", () => {
  it.each([["admin"], ["warehouse"]] as const)("gives %s „Dodaj magazyn” and „Edytuj” per row", async (role) => {
    wrapper = await mountView([role]);

    expect(wrapper.find("[data-testid=add-warehouse]").exists()).toBe(true);
    expect(rows()[0]!.get("[data-testid=action-edit]").attributes("aria-label")).toBe("Edytuj: GLOWNY — Magazyn główny");
  });

  it.each([["support"], ["marketing"]] as const)("shows %s the list without „Dodaj magazyn” or „Edytuj”", async (role) => {
    wrapper = await mountView([role]);

    expect(rows()).toHaveLength(2);
    expect(wrapper.find("[data-testid=add-warehouse]").exists()).toBe(false);
    expect(wrapper.findAll("[data-testid=action-edit]")).toHaveLength(0);
  });
});

describe("WarehousesView: „Eksportuj CSV”", () => {
  it.each([["admin"], ["warehouse"], ["support"], ["marketing"]] as const)("starts for %s an export of the whole list, without filters", async (role) => {
    mocks.post.mockResolvedValue({ data: { id: "e1" }, response: { status: 202 } });
    wrapper = await mountView([role]);

    await click(wrapper.get("[data-testid=csv-export]").element);

    expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "warehouses", filters: {} } });
    expect(wrapper.get("[data-testid=csv-export-status]").text()).toContain("Eksport dodany do kolejki.");
  });
});

describe("WarehousesView: add a warehouse", () => {
  it("sends the code, the name and the priority, toasts, reloads the list, closes and gives the focus back", async () => {
    const created = warehouse("w-3", "WAW-1", "Magazyn Warszawa", 10);
    mocks.post.mockImplementation(async () => ({ data: created, response: { status: 201 } }));
    wrapper = await mountView();
    const add = wrapper.get("[data-testid=add-warehouse]").element as HTMLElement;
    add.focus();
    await click(add);

    expect(dialog()!.textContent).toContain("Dodaj magazyn");
    expect(document.activeElement).toBe(field("warehouse-code-input"));
    mocks.get.mockImplementation(async () => listed([MAIN, created, KRAKOW]));
    await fill("warehouse-code-input", " waw-1 ");
    await fill("warehouse-name-input", "Magazyn Warszawa");
    await fill("warehouse-priority-input", "10");
    await submit();

    expect(mocks.post).toHaveBeenCalledWith(LIST, { body: { code: "waw-1", name: "Magazyn Warszawa", priority: 10, street: null, postalCode: null, city: null, contactPerson: null, email: null, phone: null } });
    expect(successToast).toHaveBeenCalledWith("Dodano magazyn: WAW-1 — Magazyn Warszawa");
    expect(mocks.get).toHaveBeenCalledTimes(2);
    expect(cells().map(([code]) => code)).toEqual(["GLOWNY", "WAW-1", "KRK"]);
    expect(dialog()).toBeNull();
    expect(document.activeElement).toBe(add);
  });

  it("says a missing field and a priority that is no whole number at the fields, without a request", async () => {
    wrapper = await mountView();
    await click(wrapper.get("[data-testid=add-warehouse]").element);
    await fill("warehouse-priority-input", "1,5");
    await submit();

    expect(mocks.post).not.toHaveBeenCalled();
    expect(field("warehouse-code-input").getAttribute("aria-invalid")).toBe("true");
    expect(dialog()!.textContent).toContain("Podaj kod magazynu.");
    expect(dialog()!.textContent).toContain("Podaj nazwę magazynu.");
    expect(dialog()!.textContent).toContain("Priorytet musi być liczbą całkowitą.");
    expect(document.activeElement).toBe(field("warehouse-code-input"));
  });

  it("puts the violations of a 422 at their fields and focuses the first", async () => {
    mocks.post.mockImplementation(async () =>
      problem(422, { type: `${TYPE}validation`, status: 422, violations: [{ propertyPath: "priority", title: "Priorytet musi być liczbą od 1 do 10000." }] }),
    );
    wrapper = await mountView();
    await click(wrapper.get("[data-testid=add-warehouse]").element);
    await fill("warehouse-code-input", "WAW");
    await fill("warehouse-name-input", "Warszawa");
    await fill("warehouse-priority-input", "0");
    await submit();

    const priority = field("warehouse-priority-input");
    expect(priority.getAttribute("aria-invalid")).toBe("true");
    expect(document.getElementById(priority.getAttribute("aria-describedby")!.split(" ").pop()!)!.textContent).toContain("Priorytet musi być liczbą od 1 do 10000.");
    expect(document.activeElement).toBe(priority);
    expect(dialog()).not.toBeNull();
    expect(field("warehouse-name-input").value).toBe("Warszawa");
  });

  it("sends the typed address and contact, an empty one as none, and puts a violation of one at its field", async () => {
    mocks.post.mockImplementationOnce(async () =>
      problem(422, { type: `${TYPE}validation`, status: 422, violations: [{ propertyPath: "email", title: "Adres e-mail musi być poprawnym adresem do 254 znaków." }] }),
    );
    wrapper = await mountView();
    await click(wrapper.get("[data-testid=add-warehouse]").element);
    await fill("warehouse-code-input", "WAW");
    await fill("warehouse-name-input", "Warszawa");
    await fill("warehouse-priority-input", "3");
    await fill("warehouse-street-input", "ul. Długa 5");
    await fill("warehouse-city-input", "  ");
    await fill("warehouse-email-input", "zły");
    await submit();

    expect(mocks.post).toHaveBeenCalledWith(LIST, {
      body: { code: "WAW", name: "Warszawa", priority: 3, street: "ul. Długa 5", postalCode: null, city: null, contactPerson: null, email: "zły", phone: null },
    });
    const email = field("warehouse-email-input");
    expect(email.getAttribute("aria-invalid")).toBe("true");
    expect(document.getElementById(email.getAttribute("aria-describedby")!.split(" ").pop()!)!.textContent).toContain("Adres e-mail musi być poprawnym adresem");
    expect(document.activeElement).toBe(email);
  });

  it("says a 422 without violations (the limit of 500) in the window", async () => {
    mocks.post.mockImplementation(async () => problem(422, { status: 422, detail: "Osiągnięto limit 500 magazynów." }));
    wrapper = await mountView();
    await click(wrapper.get("[data-testid=add-warehouse]").element);
    await fill("warehouse-code-input", "WAW");
    await fill("warehouse-name-input", "Warszawa");
    await fill("warehouse-priority-input", "5");
    await submit();

    const alert = dialog()!.querySelector<HTMLElement>("[data-testid=dialog-error]")!;
    expect(alert.textContent).toContain("Osiągnięto limit 500 magazynów.");
    expect(document.activeElement).toBe(alert);
  });

  it("says a taken code (409) in the window, keeps the draft and reloads the list", async () => {
    mocks.post.mockImplementation(async () => problem(409, { status: 409, detail: "Magazyn o tym kodzie już istnieje." }));
    wrapper = await mountView();
    await click(wrapper.get("[data-testid=add-warehouse]").element);
    await fill("warehouse-code-input", "glowny");
    await fill("warehouse-name-input", "Drugi główny");
    await fill("warehouse-priority-input", "2");
    await submit();

    const alert = dialog()!.querySelector<HTMLElement>("[data-testid=dialog-error]")!;
    expect(alert.getAttribute("role")).toBe("alert");
    expect(alert.textContent).toContain("Magazyn o tym kodzie już istnieje.");
    expect(document.activeElement).toBe(alert);
    expect(field("warehouse-code-input").value).toBe("glowny");
    expect(mocks.get).toHaveBeenCalledTimes(2);
    expect(successToast).not.toHaveBeenCalled();
  });

  it("says an unknown result (5xx) in the window, never that the save failed, and reloads the list", async () => {
    mocks.post.mockImplementation(async () => problem(503, { status: 503 }));
    wrapper = await mountView();
    await click(wrapper.get("[data-testid=add-warehouse]").element);
    await fill("warehouse-code-input", "WAW");
    await fill("warehouse-name-input", "Warszawa");
    await fill("warehouse-priority-input", "5");
    await submit();

    expect(dialog()!.querySelector("[data-testid=dialog-error]")!.textContent).toContain("Nie wiemy, czy zapis się powiódł.");
    expect(mocks.get).toHaveBeenCalledTimes(2);
  });
});

describe("WarehousesView: edit a warehouse", () => {
  it("shows the code read-only, sends the name, the priority and the version, toasts, reloads and gives the focus back", async () => {
    const changed = { ...MAIN, name: "Magazyn centralny", priority: 5, version: 4 };
    mocks.put.mockImplementation(async () => ({ data: changed, response: { status: 200 } }));
    wrapper = await mountView(["warehouse"]);
    const edit = rows()[0]!.get("[data-testid=action-edit]").element as HTMLElement;
    edit.focus();
    await click(edit);

    const code = field("warehouse-code-input");
    expect(code.value).toBe("GLOWNY");
    expect(code.readOnly).toBe(true);
    expect(field("warehouse-name-input").value).toBe("Magazyn główny");
    expect(field("warehouse-priority-input").value).toBe("1");
    expect(document.activeElement).toBe(field("warehouse-name-input"));
    mocks.get.mockImplementation(async () => listed([changed, KRAKOW]));
    await fill("warehouse-name-input", "Magazyn centralny");
    await fill("warehouse-priority-input", "5");
    await submit();

    expect(mocks.put).toHaveBeenCalledWith(ONE, { params: { path: { id: "w-1" } }, body: { name: "Magazyn centralny", priority: 5, street: null, postalCode: null, city: null, contactPerson: null, email: null, phone: null, version: 3 } });
    expect(successToast).toHaveBeenCalledWith("Zapisano magazyn: GLOWNY — Magazyn centralny");
    expect(cells()[0]).toEqual(["GLOWNY", "Magazyn centralny", "5"]);
    expect(dialog()).toBeNull();
    expect(document.activeElement).toBe(rows()[0]!.get("[data-testid=action-edit]").element);
  });

  it("shows the stored address and contact of the warehouse in its fields", async () => {
    mocks.get.mockImplementation(async () => listed([{ ...MAIN, city: "Łódź", phone: "+48 42 555 01 02" }, KRAKOW]));
    wrapper = await mountView(["warehouse"]);
    await click(rows()[0]!.get("[data-testid=action-edit]").element);

    expect([field("warehouse-city-input").value, field("warehouse-phone-input").value, field("warehouse-street-input").value]).toEqual(["Łódź", "+48 42 555 01 02", ""]);
  });

  it("says a changed version (409) in the window, keeps the draft, reloads, and never saves the draft over the newer warehouse", async () => {
    mocks.put.mockImplementationOnce(async () => problem(409, { status: 409, detail: "Magazyn został w międzyczasie zmieniony. Odśwież go i spróbuj ponownie." }));
    wrapper = await mountView();
    await click(rows()[0]!.get("[data-testid=action-edit]").element);
    mocks.get.mockImplementation(async () => listed([{ ...MAIN, name: "Zmieniony", version: 7 }, KRAKOW]));
    await fill("warehouse-name-input", "Mój szkic");
    await submit();

    const alert = dialog()!.querySelector<HTMLElement>("[data-testid=dialog-error]")!;
    expect(alert.textContent).toContain("Magazyn został w międzyczasie zmieniony.");
    expect(document.activeElement).toBe(alert);
    expect(field("warehouse-name-input").value).toBe("Mój szkic");
    expect(cells()[0]![1]).toBe("Zmieniony");

    // The draft was made on the version the window opened with: saving it again is refused again instead of silently
    // replacing the change of the other staff member (the window has to be opened anew on the reloaded warehouse).
    await submit();
    expect(mocks.put).toHaveBeenLastCalledWith(ONE, { params: { path: { id: "w-1" } }, body: { name: "Mój szkic", priority: 1, street: null, postalCode: null, city: null, contactPerson: null, email: null, phone: null, version: 3 } });
  });
});
