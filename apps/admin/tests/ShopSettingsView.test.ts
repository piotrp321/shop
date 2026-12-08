import { flushPromises, mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { type Mock, afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter, RouterView } from "vue-router";
import { toast } from "vue-sonner";
import type { components } from "@/api/schema";
import { createAppRouter } from "@/router";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import ShopSettingsView from "@/views/ShopSettingsView.vue";

type Settings = components["schemas"]["ShopSettingsResponse"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, PUT: mocks.put }) }));

function settings(overrides: Partial<Settings> = {}): Settings {
  return {
    sellerName: "Sklep Demo sp. z o.o.",
    sellerNip: "1234563218",
    sellerStreet: "ul. Przykładowa 1",
    sellerPostalCode: "00-001",
    sellerCity: "Warszawa",
    sellerCountry: "PL",
    ksefEnabled: true,
    ksefSimulateRejections: false,
    version: 3,
    ...overrides,
  };
}

function serve(data: Settings = settings()) {
  mocks.get.mockImplementation(async () => ({ data, response: { status: 200 } }));
}

const FIELDS = ["seller-name-input", "seller-nip-input", "seller-street-input", "seller-postal-code-input", "seller-city-input", "ksef-enabled", "ksef-rejections"];

describe("ShopSettingsView", () => {
  let wrapper: ReturnType<typeof mount> | undefined;
  let successToast: Mock<typeof toast.success>;

  beforeEach(() => {
    mocks.get.mockReset();
    mocks.put.mockReset();
    successToast = vi.spyOn(toast, "success").mockImplementation(() => 1);
    serve();
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.restoreAllMocks();
  });

  async function open() {
    const pinia = createPinia();
    setActivePinia(pinia);
    useAuthStore().staff = { id: "u1", username: "anna", roles: ["admin"] };
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: "/", name: "dashboard", component: { template: "<div />" } },
        { path: "/settings", name: "shop-settings", component: ShopSettingsView },
      ],
    });
    await router.push("/settings");
    wrapper = mount({ components: { RouterView }, template: "<RouterView />" }, { attachTo: document.body, global: { plugins: [pinia, router] } });
    await flushPromises();
    return wrapper;
  }

  const value = (testid: string) => (wrapper!.get(`[data-testid=${testid}]`).element as HTMLInputElement).value;
  const checked = (testid: string) => wrapper!.get(`[data-testid=${testid}]`).attributes("aria-checked") === "true";
  const lockedFields = () => FIELDS.map((testid) => wrapper!.get(`[data-testid=${testid}]`).element.matches(":disabled"));
  const saveBar = () => document.body.querySelector("section[aria-label='Zapis formularza']");
  const click = async (testid: string) => {
    await wrapper!.get(`[data-testid=${testid}]`).trigger("click");
    await flushPromises();
  };

  it("shows the seller and KSeF as the API has them, with labelled fields, the crumbs and no save bar", async () => {
    await open();

    expect(document.body.querySelector("h1")?.textContent?.trim()).toBe("Ustawienia sklepu");
    expect([...document.body.querySelectorAll("h2")].map((h) => h.textContent?.trim())).toEqual(["Dane sprzedawcy", "Fakturowanie i KSeF"]);
    expect(FIELDS.slice(0, 5).map(value)).toEqual(["Sklep Demo sp. z o.o.", "1234563218", "ul. Przykładowa 1", "00-001", "Warszawa"]);
    expect([checked("ksef-enabled"), checked("ksef-rejections")]).toEqual([true, false]);
    for (const testid of FIELDS) {
      const id = wrapper!.get(`[data-testid=${testid}]`).attributes("id");
      expect(document.body.querySelector(`label[for="${id}"]`), testid).not.toBeNull();
    }
    expect(saveBar()).toBeNull();
  });

  it("shows the failure of the read when the API refuses it", async () => {
    mocks.get.mockResolvedValue({ data: undefined, error: {}, response: { status: 403 } });

    await open();

    expect(wrapper!.get("[data-testid=load-error]").text()).toBe("Nie masz dostępu do ustawień sklepu.");
  });

  it("sends every field as typed with the version it shows, locks the fields until the answer, then says so and focuses the H1", async () => {
    await open();
    await wrapper!.get("[data-testid=seller-nip-input]").setValue("526-025-02-74");
    await click("ksef-rejections");
    let answer: (value: unknown) => void = () => {};
    mocks.put.mockImplementation(() => new Promise((resolve) => (answer = resolve)));

    await click("save");

    expect(lockedFields()).toEqual(FIELDS.map(() => true));
    expect(mocks.put).toHaveBeenCalledWith("/api/v1/admin/shop-settings", {
      body: {
        sellerName: "Sklep Demo sp. z o.o.",
        sellerNip: "526-025-02-74",
        sellerStreet: "ul. Przykładowa 1",
        sellerPostalCode: "00-001",
        sellerCity: "Warszawa",
        ksefEnabled: true,
        ksefSimulateRejections: true,
        version: 3,
      },
    });
    answer({ data: settings({ sellerNip: "5260250274", ksefSimulateRejections: true, version: 4 }), response: { status: 200 } });
    await flushPromises();

    expect(lockedFields()).toEqual(FIELDS.map(() => false));
    expect(value("seller-nip-input")).toBe("5260250274");
    expect(successToast).toHaveBeenCalledWith("Ustawienia sklepu zapisane.");
    expect(saveBar()).toBeNull();
    expect(document.activeElement).toBe(document.body.querySelector("h1"));
  });

  it("puts the 422 violations at their fields and focuses the first one in the order of the document", async () => {
    await open();
    await wrapper!.get("[data-testid=seller-city-input]").setValue("");
    await wrapper!.get("[data-testid=seller-nip-input]").setValue("1");
    mocks.put.mockResolvedValue({
      data: undefined,
      error: {
        status: 422,
        violations: [
          { propertyPath: "sellerCity", title: "Miejscowość jest wymagana." },
          { propertyPath: "sellerNip", title: "NIP musi mieć 10 cyfr i poprawną sumę kontrolną." },
        ],
      },
      response: { status: 422 },
    });

    await click("save");

    expect(wrapper!.get("[data-testid=seller-nip-error]").text()).toBe("NIP musi mieć 10 cyfr i poprawną sumę kontrolną.");
    expect(wrapper!.get("[data-testid=seller-city-error]").text()).toBe("Miejscowość jest wymagana.");
    expect(document.activeElement).toBe(wrapper!.get("[data-testid=seller-nip-input]").element);
    expect(value("seller-nip-input")).toBe("1");
  });

  it("keeps the draft on a 409 with the focus on the message, and shows the server state only on request", async () => {
    await open();
    await wrapper!.get("[data-testid=seller-name-input]").setValue("Mój sklep");
    mocks.put.mockResolvedValue({ data: undefined, error: { type: "about:blank", status: 409, detail: "Zmienione." }, response: { status: 409 } });
    serve(settings({ sellerName: "Sklep kogoś innego", version: 4 }));
    mocks.get.mockClear();

    await click("save");

    const alert = wrapper!.get("[data-testid=form-error]");
    expect(alert.text()).toBe("Ustawienia sklepu zostały w międzyczasie zmienione. Twoje zmiany zostają w formularzu.");
    expect(document.activeElement).toBe(alert.element);
    expect(value("seller-name-input")).toBe("Mój sklep");
    expect(mocks.get).not.toHaveBeenCalled();

    await click("restore-state");

    expect(value("seller-name-input")).toBe("Sklep kogoś innego");
    expect(saveBar()).toBeNull();
  });

  it("throws away the changes with „Odrzuć” without a request", async () => {
    await open();
    await wrapper!.get("[data-testid=seller-street-input]").setValue("ul. Inna 2");

    await click("discard");

    expect(value("seller-street-input")).toBe("ul. Przykładowa 1");
    expect(mocks.put).not.toHaveBeenCalled();
    expect(document.activeElement).toBe(document.body.querySelector("h1"));
  });
});

describe("shop settings route guard", () => {
  function setup(roles: StaffMe["roles"]) {
    setActivePinia(createPinia());
    useAuthStore().staff = { id: "u1", username: "anna", roles };
    const userManager = { getUser: vi.fn().mockResolvedValue({ expired: false }), signinRedirect: vi.fn().mockResolvedValue(undefined) };
    const history = createMemoryHistory();
    return { router: createAppRouter(userManager, history), history };
  }

  beforeEach(() => {
    mocks.get.mockReset();
    serve();
  });

  it("lets admin open /settings", async () => {
    const { router } = setup(["admin"]);

    await router.push("/settings");

    expect(router.currentRoute.value.name).toBe("shop-settings");
  });

  it.each([[["marketing"]], [["support"]], [["warehouse"]], [[]]] as [StaffMe["roles"]][])("sends %j to the dashboard, marked as denied", async (roles) => {
    const { router, history } = setup(roles);

    await router.push("/settings");

    expect(router.currentRoute.value.name).toBe("dashboard");
    expect(history.state.denied).toBe(true);
  });
});
