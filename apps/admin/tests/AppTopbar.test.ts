import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { roleSummary, SUPER_ADMIN_LABEL } from "@/layout/account";
import AppTopbar from "@/layout/AppTopbar.vue";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import { staffWith } from "./staffAccess";

const mocks = vi.hoisted(() => ({ signoutRedirect: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: vi.fn().mockResolvedValue({ data: { unread: 0, items: [] } }) }) }));
vi.mock("@/auth/userManager", () => ({ getUserManager: () => ({ signoutRedirect: mocks.signoutRedirect }) }));

const HINT = "Wpisz od 2 do 100 znaków.";
const empty = { template: "<div />" };

let wrapper: VueWrapper | undefined;

async function mountTopbar(staff: StaffMe | null = staffWith(["support", "warehouse"], { username: "jan.admin" }), path = "/") {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/products", name: "products", component: empty },
      { path: "/profile", name: "profile", component: empty },
      { path: "/notifications", name: "notifications", component: empty },
    ],
  });
  await router.push(path);
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = staff;
  wrapper = mount(AppTopbar, { global: { plugins: [pinia, router] }, attachTo: document.body });
  return { wrapper, router };
}

async function search(topbar: VueWrapper, text: string) {
  const input = topbar.get("input[type=search]");
  await input.setValue(text);
  await topbar.get("form[role=search]").trigger("submit");
  await flushPromises();
}

describe("AppTopbar: search", () => {
  beforeEach(() => {
    mocks.signoutRedirect.mockReset().mockResolvedValue(undefined);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
  });

  it("is a search form with a searchbox named „Szukaj produktu”", async () => {
    const { wrapper: topbar } = await mountTopbar();

    const input = topbar.get("form[role=search] input[type=search]");
    expect(input.attributes("aria-label") ?? topbar.get(`label[for='${input.attributes("id")}']`).text()).toBe("Szukaj produktu");
    expect(input.attributes("placeholder")).toBe("Szukaj produktu…");
  });

  it("goes to the product list with the trimmed phrase of 2 to 100 characters", async () => {
    const { wrapper: topbar, router } = await mountTopbar();

    await search(topbar, "  buty  ");

    expect(router.currentRoute.value.fullPath).toBe("/products?q=buty");
    expect(topbar.get("[role=status]").text()).toBe("");
  });

  it("goes to the product list also when it is already open, with the new phrase", async () => {
    const { wrapper: topbar, router } = await mountTopbar(undefined, "/products?q=namiot");

    await search(topbar, "buty");

    expect(router.currentRoute.value.fullPath).toBe("/products?q=buty");
  });

  it.each([
    ["two characters", "ab"],
    ["a hundred characters", "a".repeat(100)],
    ["Polish letters", "żółć"],
    ["two code points that are four UTF-16 units", "😀😀"],
    ["a hundred code points of two UTF-16 units each", "😀".repeat(100)],
  ])("accepts %s", async (_name, phrase) => {
    const { wrapper: topbar, router } = await mountTopbar();

    await search(topbar, phrase);

    expect(router.currentRoute.value.name).toBe("products");
    expect(router.currentRoute.value.query.q).toBe(phrase);
  });

  it.each([
    ["one character", "b"],
    ["one code point of two UTF-16 units", "😀"],
    ["a hundred and one characters", "a".repeat(101)],
    ["a hundred and one code points", "😀".repeat(101)],
    ["a letter among control characters", "\u0000b "],
  ])("does not navigate for %s: it says „Wpisz od 2 do 100 znaków.” and keeps the focus in the field", async (_name, phrase) => {
    const { wrapper: topbar, router } = await mountTopbar();
    (topbar.get("input[type=search]").element as HTMLInputElement).focus();

    await search(topbar, phrase);

    expect(router.currentRoute.value.name).toBe("dashboard");
    const hint = topbar.get("[role=status]");
    expect(hint.text()).toBe(HINT);
    expect(topbar.get("input[type=search]").attributes("aria-describedby")).toBe(hint.attributes("id"));
    expect(hint.attributes("id")).toBeTruthy();
    expect(document.activeElement).toBe(topbar.get("input[type=search]").element);
  });

  it.each([
    ["empty", ""],
    ["spaces", "   "],
    ["no-break and ideographic spaces", " 　"],
    ["control characters and line separators", "\u0000  \t"],
  ])("does nothing for a %s phrase: no navigation and no hint", async (_name, phrase) => {
    const { wrapper: topbar, router } = await mountTopbar();

    await search(topbar, phrase);

    expect(router.currentRoute.value.name).toBe("dashboard");
    expect(topbar.get("[role=status]").text()).toBe("");
    expect(topbar.get("input[type=search]").attributes("aria-describedby")).toBeUndefined();
  });

  it("treats a control character inside the phrase as a separator", async () => {
    const { wrapper: topbar, router } = await mountTopbar();

    await search(topbar, "bu\u0000ty");

    expect(router.currentRoute.value.query.q).toBe("bu ty");
  });

  it("removes the hint when the staff member types again", async () => {
    const { wrapper: topbar } = await mountTopbar();
    await search(topbar, "b");
    expect(topbar.get("[role=status]").text()).toBe(HINT);

    await topbar.get("input[type=search]").setValue("bu");

    expect(topbar.get("[role=status]").text()).toBe("");
    expect(topbar.get("input[type=search]").attributes("aria-describedby")).toBeUndefined();
  });
});

describe("AppTopbar: store link, menu button and account", () => {
  beforeEach(() => {
    mocks.signoutRedirect.mockReset().mockResolvedValue(undefined);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
  });

  it("links the store from VITE_STORE_URL in a new tab, with a name that says so", async () => {
    const { wrapper: topbar } = await mountTopbar();

    const link = topbar.get("a[target=_blank]");
    expect(link.attributes("href")).toBe("http://store.test");
    expect(link.attributes("rel")).toContain("noopener");
    expect(link.attributes("aria-label")).toBe("Sklep (otwiera się w nowej karcie)");
    // An icon of the topbar: the name is the label, and the tooltip shows it.
    expect(link.find("svg[aria-hidden=true]").exists()).toBe(true);
  });

  it("has the button „Menu” only below 1024 px, which asks the layout to open the drawer", async () => {
    const { wrapper: topbar } = await mountTopbar();

    const button = topbar.get("button[aria-label=Menu]");
    expect(button.classes()).toContain("lg:hidden");

    await button.trigger("click");

    expect(topbar.emitted("open-menu")).toHaveLength(1);
  });

  it("shows the login, the default graphic avatar, the first role with „+N” and every role on hover and in the menu", async () => {
    const { wrapper: topbar } = await mountTopbar();

    expect(topbar.get("[data-testid=username]").text()).toBe("jan.admin");
    expect(topbar.find("[data-testid=avatar-default]").exists()).toBe(true);
    const roles = topbar.get("[data-testid=roles]");
    expect(roles.get("[aria-hidden=true]").text()).toBe("Magazyn +1");
    expect(roles.attributes("title")).toBe("Magazyn, Obsługa klienta");
    expect(roles.get(".sr-only").text()).toBe("Role: Magazyn, Obsługa klienta");

    await topbar.get("[data-testid=account]").trigger("keydown", { key: "Enter" });
    await flushPromises();
    const menu = document.body.querySelector("[data-testid=account-roles]");
    expect(menu?.textContent).toContain("Twoje role");
    expect(menu?.textContent).toContain("Magazyn");
    expect(menu?.textContent).toContain("Obsługa klienta");
    expect(document.body.textContent).not.toContain("Witaj ponownie");
  });

  it("shows one role without „+N” and the superadministrator by that name", async () => {
    const { wrapper: one } = await mountTopbar(staffWith(["marketing"]));
    expect(one.get("[data-testid=roles] [aria-hidden=true]").text()).toBe("Marketing");
    one.unmount();
    document.body.innerHTML = "";

    const { wrapper: superAdmin } = await mountTopbar(staffWith(["admin"]));
    expect(superAdmin.get("[data-testid=roles] [aria-hidden=true]").text()).toBe(SUPER_ADMIN_LABEL);
  });

  it("names the account button from its content, so the name holds every word it shows (WCAG 2.5.3, axe label-content-name-mismatch)", async () => {
    const { wrapper: topbar } = await mountTopbar();

    const button = topbar.get("[data-testid=account]");
    // The visible text is the login and the roles; a label of its own would have to repeat all of it.
    expect(button.attributes("aria-label")).toBeUndefined();
    const words = button.get("[data-testid=username]").element.closest(".sr-only") as HTMLElement;
    // Narrow screens hide the words from the eye but keep them in the name (`sr-only`), they do not remove them (`hidden`).
    expect(words.classList).toContain("sr-only");
    expect(words.classList).not.toContain("hidden");
    expect(words.textContent).toContain("jan.admin");
    expect(button.text()).toContain("Konto");
  });

  it("opens the account menu without hiding the rest of the page from assistive technology (axe aria-hidden-focus)", async () => {
    const { wrapper: topbar } = await mountTopbar();

    await topbar.get("[data-testid=account]").trigger("keydown", { key: "Enter" });
    await flushPromises();

    expect(document.body.querySelector("[role=menu]")).not.toBeNull();
    expect(document.body.querySelectorAll("[data-aria-hidden]")).toHaveLength(0);
  });

  it("signs out through „Wyloguj” in the account menu", async () => {
    const { wrapper: topbar } = await mountTopbar();

    await topbar.get("[data-testid=account]").trigger("keydown", { key: "Enter" });
    await flushPromises();
    const item = [...document.body.querySelectorAll("[role=menuitem]")].find((candidate) => candidate.textContent?.includes("Wyloguj"));
    expect(item).toBeDefined();
    (item as HTMLElement).click();
    await flushPromises();

    expect(mocks.signoutRedirect).toHaveBeenCalledTimes(1);
  });

  it("shows the full name and leads to the profile from the account menu", async () => {
    const { wrapper: topbar, router } = await mountTopbar({ ...staffWith(["warehouse"], { username: "jan.admin" }), name: "Jan Kowalski" });
    expect(topbar.get("[data-testid=username]").text()).toBe("Jan Kowalski");

    await topbar.get("[data-testid=account]").trigger("keydown", { key: "Enter" });
    await flushPromises();
    document.body.querySelector<HTMLElement>("[data-testid=profile-link]")!.click();
    await flushPromises();

    expect(router.currentRoute.value.name).toBe("profile");
  });

  it("renders the account and „Wyloguj” without a staff member while it loads or when it cannot be read", async () => {
    const { wrapper: topbar } = await mountTopbar(null);

    expect(topbar.get("[data-testid=account]").text()).toContain("Konto");
    expect(topbar.find("[data-testid=roles]").exists()).toBe(false);

    await topbar.get("[data-testid=account]").trigger("keydown", { key: "Enter" });
    await flushPromises();
    expect(document.body.textContent).toContain("Wyloguj");
  });
});

describe("AppTopbar: theme", () => {
  let systemDark = false;

  beforeEach(() => {
    localStorage.clear();
    document.documentElement.className = "";
    systemDark = true;
    vi.stubGlobal("matchMedia", (query: string) => ({
      matches: query === "(prefers-color-scheme: dark)" && systemDark,
      media: query,
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
    }));
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.unstubAllGlobals();
    localStorage.clear();
    document.documentElement.className = "";
  });

  async function choose(topbar: VueWrapper, label: string) {
    await topbar.get("[data-testid=theme]").trigger("keydown", { key: "Enter" });
    await flushPromises();
    const item = [...document.body.querySelectorAll("[role=menuitemradio]")].find((candidate) => candidate.textContent?.includes(label));
    expect(item).toBeDefined();
    (item as HTMLElement).click();
    await flushPromises();
  }

  const dark = () => document.documentElement.classList.contains("dark");

  it("switches light, dark and the system's theme, remembers the choice and restores it after a reload", async () => {
    const { wrapper: topbar } = await mountTopbar();

    await choose(topbar, "Ciemny");
    expect([dark(), localStorage.getItem("worf-admin-theme")]).toEqual([true, "dark"]);

    await choose(topbar, "Jasny");
    expect([dark(), localStorage.getItem("worf-admin-theme")]).toEqual([false, "light"]);

    await choose(topbar, "Systemowy");
    expect([dark(), localStorage.getItem("worf-admin-theme")]).toEqual([true, "auto"]);

    localStorage.setItem("worf-admin-theme", "dark");
    systemDark = false;
    topbar.unmount();
    document.documentElement.className = "";
    await mountTopbar();
    expect(dark()).toBe(true);
  });
});

describe("roleSummary", () => {
  it("keeps the order of the API, counts the roles after the first and names none for an account without roles", () => {
    const roles = [
      { id: "a", name: "Finanse" },
      { id: "b", name: "Magazyn" },
      { id: "c", name: "Zarząd" },
    ];

    expect(roleSummary({ superAdmin: false, roles })).toEqual({ first: "Finanse", more: 2, all: ["Finanse", "Magazyn", "Zarząd"] });
    expect(roleSummary({ superAdmin: false, roles: [] })).toEqual({ first: null, more: 0, all: [] });
  });

  it("names the superadministrator alone, whatever roles the account has", () => {
    expect(roleSummary({ superAdmin: true, roles: [{ id: "a", name: "Finanse" }] })).toEqual({ first: SUPER_ADMIN_LABEL, more: 0, all: [SUPER_ADMIN_LABEL] });
  });
});
