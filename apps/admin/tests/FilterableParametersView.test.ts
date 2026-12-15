import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { useAuthStore } from "@/stores/auth";
import FilterableParametersView from "@/views/FilterableParametersView.vue";

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), delete: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post, DELETE: mocks.delete }) }));

const LIST = "/api/v1/admin/filterable-parameters";
const ONE = "/api/v1/admin/filterable-parameters/{name}";
const TYPE = "tag:piotrp321.github.io,2026:shop/problems/";

const names = (...list: string[]) => ({ data: { items: list.map((name) => ({ name })) }, response: { status: 200 } });
const created = (...list: string[]) => ({ ...names(...list), response: { status: 201 } });
const problem = (status: number, body: object) => ({ data: undefined, error: body, response: { status } });

let wrapper: VueWrapper | undefined;

beforeEach(() => {
  for (const mock of Object.values(mocks)) mock.mockReset();
  mocks.get.mockImplementation(async () => names("Kolor", "Materiał"));
});

afterEach(() => {
  wrapper?.unmount();
  wrapper = undefined;
  document.body.innerHTML = "";
  vi.restoreAllMocks();
});

async function mountView(roles: string[] = ["admin"]) {
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = staffWith(roles);
  const empty = { template: "<div />" };
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: "/filterable-parameters", name: "filterable-parameters", component: empty }, { path: "/", name: "dashboard", component: empty }] });
  await router.push("/filterable-parameters");
  const mounted = mount(FilterableParametersView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return mounted;
}

const rowNames = () => wrapper!.findAll("[data-testid=filterable-name]").map((cell) => cell.text());
const input = () => document.getElementById("filterable-name-input") as HTMLInputElement;
const status = () => wrapper!.get("[data-testid=filterable-status]");
const confirmDialog = () => document.body.querySelector<HTMLElement>("[role=alertdialog]");

async function click(element: Element | null | undefined) {
  (element as HTMLElement).click();
  await flushPromises();
}

async function add(value: string) {
  input().value = value;
  input().dispatchEvent(new Event("input", { bubbles: true }));
  await flushPromises();
  await wrapper!.get("[data-testid=filterable-form]").trigger("submit");
  await flushPromises();
}

const removeButton = (name: string) => document.body.querySelector(`[aria-label="Usuń: ${name}"]`);
const confirmButton = () => [...confirmDialog()!.querySelectorAll("button")].find((button) => button.textContent?.trim() === "Usuń parametr");

describe("FilterableParametersView: what the staff member sees", () => {
  it("has the H1, the crumbs and a row per name in the order of the API, read once", async () => {
    wrapper = await mountView();

    expect(wrapper.get("h1").text()).toBe("Parametry filtrowalne");
    expect(wrapper.get("nav[aria-label=Okruszki]").text()).toMatch(/^Pulpit.*Sklep.*Katalog.*Parametry filtrowalne$/);
    expect(wrapper.get("[role=region]").attributes("aria-label")).toBe("Lista parametrów filtrowalnych");
    expect(rowNames()).toEqual(["Kolor", "Materiał"]);
    expect(mocks.get).toHaveBeenCalledTimes(1);
    expect(mocks.get).toHaveBeenCalledWith(LIST);
    expect(wrapper.text()).toContain("po kilku minutach");
  });

  it("says that the list is empty", async () => {
    mocks.get.mockImplementation(async () => names());
    wrapper = await mountView();

    expect(rowNames()).toEqual([]);
    expect(wrapper.text()).toContain("Lista jest pusta");
  });

  it("says that the list could not be read and reads it again on retry", async () => {
    mocks.get.mockImplementationOnce(async () => problem(500, {}));
    wrapper = await mountView();

    expect(wrapper.get("[data-testid=filterable-list-error]").text()).toContain("HTTP 500");
    await click([...document.body.querySelectorAll("button")].find((button) => /Spróbuj ponownie/.test(button.textContent ?? "")));

    expect(rowNames()).toEqual(["Kolor", "Materiał"]);
  });

  it("offers neither the form nor the removal to staff who may not manage products", async () => {
    wrapper = await mountView(["support"]);

    expect(rowNames()).toEqual(["Kolor", "Materiał"]);
    expect(wrapper.find("[data-testid=filterable-form]").exists()).toBe(false);
    expect(removeButton("Kolor")).toBeNull();
    expect(wrapper.text()).not.toContain("Akcje");
  });
});

describe("FilterableParametersView: adding", () => {
  it("adds a trimmed name, shows the list of the answer, clears the field and tells about the reindexing in the live status", async () => {
    mocks.post.mockImplementation(async () => created("Kolor", "Materiał", "Rozmiar"));
    wrapper = await mountView();

    await add("  Rozmiar ");

    expect(mocks.post).toHaveBeenCalledWith(LIST, { body: { name: "Rozmiar" } });
    expect(rowNames()).toEqual(["Kolor", "Materiał", "Rozmiar"]);
    expect(input().value).toBe("");
    expect(status().attributes("aria-live")).toBe("polite");
    expect(status().text()).toContain("Dodano parametr „Rozmiar”.");
    expect(status().text()).toContain("przeindeksowania");
    expect(mocks.get).toHaveBeenCalledTimes(1);
  });

  it("blocks the field and the button while the request runs and sends one request", async () => {
    let finish: (value: unknown) => void = () => {};
    mocks.post.mockImplementation(() => new Promise((resolve) => (finish = resolve)));
    wrapper = await mountView();

    input().value = "Rozmiar";
    input().dispatchEvent(new Event("input", { bubbles: true }));
    await wrapper.get("[data-testid=filterable-form]").trigger("submit");
    await flushPromises();
    await wrapper.get("[data-testid=filterable-form]").trigger("submit");

    expect(input().readOnly).toBe(true);
    expect(wrapper.get("[data-testid=add-filterable]").attributes("aria-disabled")).toBe("true");
    expect(mocks.post).toHaveBeenCalledTimes(1);

    finish(created("Kolor", "Materiał", "Rozmiar"));
    await flushPromises();
    expect(input().readOnly).toBe(false);
  });

  it("asks for a name without calling the API and puts the focus in the field", async () => {
    wrapper = await mountView();

    await add("   ");

    expect(mocks.post).not.toHaveBeenCalled();
    expect(wrapper.get("[data-testid=filterable-name-error]").text()).toBe("Podaj nazwę parametru.");
    expect(document.activeElement).toBe(input());
  });

  it("shows the violation of a 422 at the field and keeps the typed name", async () => {
    mocks.post.mockImplementation(async () => problem(422, { violations: [{ propertyPath: "name", title: "Nazwa nie może zawierać dwukropka." }] }));
    wrapper = await mountView();

    await add("Kolor: ciemny");

    expect(wrapper.get("[data-testid=filterable-name-error]").text()).toBe("Nazwa nie może zawierać dwukropka.");
    expect(input().value).toBe("Kolor: ciemny");
    expect(input().getAttribute("aria-invalid")).toBe("true");
    expect(document.activeElement).toBe(input());
    expect(status().text()).toBe("");
  });

  it("says by the type of the 409 that the name is already on the list, at the field, and reloads the list", async () => {
    mocks.post.mockImplementation(async () => problem(409, { type: `${TYPE}filterable-parameter-exists`, detail: "dowolny tekst" }));
    wrapper = await mountView();

    await add("kolor");

    expect(wrapper.get("[data-testid=filterable-name-error]").text()).toContain("już na liście");
    expect(wrapper.find("[data-testid=filterable-error]").exists()).toBe(false);
    expect(mocks.get).toHaveBeenCalledTimes(2);
  });

  it("says by the type of the 409 that the list is full, in an alert with the focus", async () => {
    mocks.post.mockImplementation(async () => problem(409, { type: `${TYPE}filterable-parameters-full`, detail: "dowolny tekst" }));
    wrapper = await mountView();

    await add("Rozmiar");

    const alert = wrapper.get("[data-testid=filterable-error]");
    expect(alert.text()).toContain("500 parametrów");
    expect(wrapper.find("[data-testid=filterable-name-error]").exists()).toBe(false);
    expect(document.activeElement).toBe(alert.element);
  });

  it("does not claim a failure when the result is unknown, and reloads the list", async () => {
    mocks.post.mockImplementation(async () => problem(503, {}));
    wrapper = await mountView();

    await add("Rozmiar");

    expect(wrapper.get("[data-testid=filterable-error]").text()).toContain("Nie wiemy, czy zapis się powiódł");
    expect(mocks.get).toHaveBeenCalledTimes(2);
  });
});

describe("FilterableParametersView: removing", () => {
  it("asks for confirmation first, then removes by the encoded name path and says it in the live status", async () => {
    mocks.delete.mockImplementation(async () => names("Materiał"));
    wrapper = await mountView();

    await click(removeButton("Kolor"));
    expect(confirmDialog()!.textContent).toContain("Usunąć parametr „Kolor” z filtrów?");
    expect(mocks.delete).not.toHaveBeenCalled();
    await click(confirmButton());

    expect(mocks.delete).toHaveBeenCalledWith(ONE, { params: { path: { name: "Kolor" } } });
    expect(rowNames()).toEqual(["Materiał"]);
    expect(confirmDialog()).toBeNull();
    expect(status().text()).toContain("Usunięto parametr „Kolor”.");
    expect(status().text()).toContain("przeindeksowania");
    expect(document.activeElement).not.toBe(document.body);
  });

  it("removes nothing when the staff member goes back", async () => {
    wrapper = await mountView();

    await click(removeButton("Kolor"));
    await click([...confirmDialog()!.querySelectorAll("button")].find((button) => button.textContent?.trim() === "Wróć"));

    expect(mocks.delete).not.toHaveBeenCalled();
    expect(rowNames()).toEqual(["Kolor", "Materiał"]);
  });

  it("says in the dialog that the name is gone (404) and reloads the list", async () => {
    mocks.delete.mockImplementation(async () => problem(404, { detail: "x" }));
    mocks.get.mockImplementationOnce(async () => names("Kolor", "Materiał")).mockImplementationOnce(async () => names("Materiał"));
    wrapper = await mountView();

    await click(removeButton("Kolor"));
    await click(confirmButton());

    expect(confirmDialog()!.querySelector("[data-testid=confirm-error]")!.textContent).toContain("nie ma już na liście");
    expect(rowNames()).toEqual(["Materiał"]);
  });
});
