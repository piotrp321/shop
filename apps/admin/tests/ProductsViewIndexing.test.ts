import { flushPromises, mount } from "@vue/test-utils";
import { staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import type { components } from "@/api/schema";
import { ownWrites } from "@/products/ownWrites";
import { CHECK_INTERVAL_MS, GIVE_UP_AFTER_MS, LATE_MESSAGE, WAITING_MESSAGE } from "@/products/useIndexingConfirmation";
import { useAuthStore } from "@/stores/auth";
import ProductsView from "@/views/ProductsView.vue";

type ProductListItem = components["schemas"]["ProductListItemResponse"];

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get }) }));

const PRODUCTS = "/api/v1/admin/products";
const CATEGORIES = "/api/v1/admin/categories";
const STATUS = "/api/v1/admin/products/{id}/search-status";

function item(name: string): ProductListItem {
  return { id: `id-${name}`, publicId: 4711, code: `K-${name}`.toUpperCase(), name, slug: name.toLowerCase(), status: "published", mainCategory: { id: "c-1", name: "Sport" }, variantCount: 1, image: null, updatedAt: "2026-11-01T12:30:00+00:00", ...{ brand: null, publishedAt: null, price: null, purchasable: false, rating: null } };
}

type StatusCall = { id: string; version: number; signal: AbortSignal };
type StatusAnswer = boolean | "unavailable" | "network" | "pending";

/** The answers of the status of the products, in the order of the requests; the last one repeats. */
function serve(answers: Record<string, StatusAnswer[]>, degraded = false) {
  const calls: StatusCall[] = [];
  const resolvers: ((answer: { data: { indexed: boolean }; response: { status: number } }) => void)[] = [];
  mocks.get.mockImplementation(async (path: string, options?: { params?: { path?: { id: string }; query?: { version?: number } }; signal?: AbortSignal }) => {
    if (path === CATEGORIES) {
      return { data: [], response: { status: 200 } };
    }
    if (path === "/api/v1/admin/dashboard") {
      return { data: undefined, response: { status: 500 } };
    }
    if (path === PRODUCTS) {
      return { data: { items: [item("Buty")], next: null, total: { value: 1, capped: false }, degraded }, response: { status: 200 } };
    }
    expect(path).toBe(STATUS);
    const id = options!.params!.path!.id;
    calls.push({ id, version: options!.params!.query!.version!, signal: options!.signal! });
    const mine = calls.filter((call) => call.id === id).length;
    const list = answers[id] ?? [false];
    const answer = list[Math.min(mine, list.length) - 1]!;
    if (answer === "network") {
      throw new TypeError("Failed to fetch");
    }
    if (answer === "unavailable") {
      return { data: undefined, response: { status: 503 } };
    }
    if (answer === "pending") {
      return new Promise((resolve) => resolvers.push(resolve));
    }
    return { data: { indexed: answer }, response: { status: 200 } };
  });
  return { calls, resolvers };
}

const listRequests = () => mocks.get.mock.calls.filter(([path]) => path === PRODUCTS).length;

async function settle() {
  await vi.advanceTimersByTimeAsync(0);
  await flushPromises();
}

async function mountView() {
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = staffWith(["admin"]);
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/products", name: "products", component: empty },
      { path: "/products/new", name: "product-new", component: empty },
      { path: "/products/:id", name: "product", component: empty },
      { path: "/products/:id/edit", name: "product-edit", component: empty },
      { path: "/", name: "dashboard", component: empty },
    ],
  });
  await router.push("/products");
  const wrapper = mount(ProductsView, { global: { plugins: [pinia, router] }, attachTo: document.body });
  await settle();
  return wrapper;
}

describe("ProductsView: the list shows the writes of the staff member once the index has them", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;

  beforeEach(() => {
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout", "Date"] });
    mocks.get.mockReset();
    ownWrites.clear();
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.useRealTimers();
  });

  const notice = () => wrapper!.get("[data-testid=indexing-notice]");
  const statusCalls = () => mocks.get.mock.calls.filter(([path]) => path === STATUS).length;

  it("has a live region, empty, and asks for nothing when the staff member wrote nothing", async () => {
    serve({});
    wrapper = await mountView();
    await vi.advanceTimersByTimeAsync(5000);

    expect(notice().attributes("role")).toBe("status");
    expect(notice().attributes("aria-live")).toBe("polite");
    expect(notice().text()).toBe("");
    expect(statusCalls()).toBe(0);
  });

  it("does not wait for the index when the list was read from the database: the page already holds the write", async () => {
    const { calls } = serve({ "id-Buty": [false] }, true);
    ownWrites.record("id-Buty", 4);
    wrapper = await mountView();
    await vi.advanceTimersByTimeAsync(GIVE_UP_AFTER_MS);

    expect(notice().text()).toBe("");
    expect(calls.length).toBeLessThanOrEqual(1);
    expect(listRequests()).toBe(1);
    expect(ownWrites.list.value).toEqual([]);
  });

  it("tells in the live region that the list will refresh, asks every second with the version of the write, and refreshes the list once when the index has it", async () => {
    const { calls } = serve({ "id-Buty": [false, false, true] });
    ownWrites.record("id-Buty", 4);
    wrapper = await mountView();

    expect(notice().text()).toBe(WAITING_MESSAGE);
    expect(WAITING_MESSAGE).toBe("Lista odświeży się po zaindeksowaniu zmiany.");
    expect(calls).toHaveLength(1);
    expect(calls[0]).toMatchObject({ id: "id-Buty", version: 4 });
    expect(mocks.get).toHaveBeenCalledWith(STATUS, expect.objectContaining({ params: { path: { id: "id-Buty" }, query: { version: 4 } } }));
    expect(listRequests()).toBe(1);

    await vi.advanceTimersByTimeAsync(CHECK_INTERVAL_MS - 1);
    expect(calls).toHaveLength(1);
    await vi.advanceTimersByTimeAsync(1);
    expect(calls).toHaveLength(2);
    expect(listRequests()).toBe(1);
    expect(notice().text()).toBe(WAITING_MESSAGE);

    await vi.advanceTimersByTimeAsync(CHECK_INTERVAL_MS);
    await flushPromises();

    expect(calls).toHaveLength(3);
    expect(listRequests()).toBe(2);
    expect(notice().text()).toBe("");
    expect(ownWrites.list.value).toEqual([]);

    await vi.advanceTimersByTimeAsync(10_000);
    expect(calls).toHaveLength(3);
    expect(listRequests()).toBe(2);
  });

  it("refreshes the list once for several writes, after the last of them is in the index", async () => {
    const { calls } = serve({ "id-A": [true], "id-B": [false, true] });
    ownWrites.record("id-A", 2);
    ownWrites.record("id-B", 5);
    wrapper = await mountView();

    expect(listRequests()).toBe(1);
    expect(notice().text()).toBe(WAITING_MESSAGE);
    await vi.advanceTimersByTimeAsync(CHECK_INTERVAL_MS);
    await flushPromises();

    expect(listRequests()).toBe(2);
    expect(notice().text()).toBe("");
    expect(calls.filter((call) => call.id === "id-A")).toHaveLength(1);
  });

  it("checks only the newest version when the product is written again, and drops the check in flight", async () => {
    const { calls, resolvers } = serve({ "id-Buty": ["pending", false] });
    ownWrites.record("id-Buty", 3);
    wrapper = await mountView();
    expect(calls).toHaveLength(1);
    expect(calls[0]!.signal.aborted).toBe(false);

    ownWrites.record("id-Buty", 4);
    await settle();

    expect(calls[0]!.signal.aborted).toBe(true);
    expect(calls).toHaveLength(2);
    expect(calls[1]).toMatchObject({ id: "id-Buty", version: 4 });
    expect(calls[1]!.signal.aborted).toBe(false);
    // The answer of the dropped check, if it still comes, confirms nothing: the newest version is not in the index yet.
    resolvers[0]!({ data: { indexed: true }, response: { status: 200 } });
    await settle();
    expect(ownWrites.list.value.map(({ version }) => version)).toEqual([4]);
    expect(listRequests()).toBe(1);
    expect(notice().text()).toBe(WAITING_MESSAGE);
    expect(statusCalls()).toBe(2);
  });

  it("gives up after 30 seconds with a message and a button, and asks no more", async () => {
    const { calls } = serve({ "id-Buty": [false] });
    ownWrites.record("id-Buty", 4);
    wrapper = await mountView();

    await vi.advanceTimersByTimeAsync(GIVE_UP_AFTER_MS - 1);
    expect(notice().text()).toBe(WAITING_MESSAGE);
    await vi.advanceTimersByTimeAsync(1000);
    await flushPromises();

    expect(GIVE_UP_AFTER_MS).toBe(30_000);
    expect(notice().text()).toContain(LATE_MESSAGE);
    expect(notice().get("[data-testid=indexing-refresh]").text()).toBe("Odśwież listę");
    const asked = calls.length;
    await vi.advanceTimersByTimeAsync(20_000);
    expect(calls).toHaveLength(asked);
    expect(listRequests()).toBe(1);
  });

  it("refreshes the list with the button, once, drops the message and leaves the focus in the page", async () => {
    serve({ "id-Buty": [false] });
    ownWrites.record("id-Buty", 4);
    wrapper = await mountView();
    await vi.advanceTimersByTimeAsync(GIVE_UP_AFTER_MS + 1000);
    await flushPromises();

    const button = notice().get<HTMLButtonElement>("[data-testid=indexing-refresh]");
    button.element.focus();
    await button.trigger("click");
    await settle();

    expect(listRequests()).toBe(2);
    expect(notice().text()).toBe("");
    expect(wrapper.find("[data-testid=indexing-refresh]").exists()).toBe(false);
    expect(ownWrites.list.value).toEqual([]);
    expect(document.activeElement).not.toBe(document.body);
    expect(wrapper.element.contains(document.activeElement)).toBe(true);
  });

  it.each([
    ["an unavailable index (503)", "unavailable"],
    ["a failure of the network", "network"],
  ] as const)("stops at once and offers the refresh on %s", async (_name, answer) => {
    const { calls } = serve({ "id-Buty": [answer] });
    ownWrites.record("id-Buty", 4);
    wrapper = await mountView();

    expect(notice().text()).toContain(LATE_MESSAGE);
    expect(notice().find("[data-testid=indexing-refresh]").exists()).toBe(true);
    await vi.advanceTimersByTimeAsync(10_000);
    expect(calls).toHaveLength(1);
    expect(listRequests()).toBe(1);
  });

  it("drops the check when the view is left and asks no more", async () => {
    const { calls } = serve({ "id-Buty": ["pending"] });
    ownWrites.record("id-Buty", 4);
    wrapper = await mountView();
    expect(calls[0]!.signal.aborted).toBe(false);

    wrapper.unmount();
    wrapper = undefined;
    await vi.advanceTimersByTimeAsync(60_000);

    expect(calls[0]!.signal.aborted).toBe(true);
    expect(calls).toHaveLength(1);
    expect(listRequests()).toBe(1);
  });

  it("keeps the write for the next time the list is opened, and stops asking for what was confirmed", async () => {
    serve({ "id-Buty": [false] });
    ownWrites.record("id-Buty", 4);
    wrapper = await mountView();
    wrapper.unmount();

    // Back on the list, the write is still being waited for.
    const { calls } = serve({ "id-Buty": [true] });
    wrapper = await mountView();
    expect(calls).toHaveLength(1);
    await flushPromises();
    expect(ownWrites.list.value).toEqual([]);

    wrapper.unmount();
    wrapper = await mountView();
    expect(calls).toHaveLength(1);
    expect(notice().text()).toBe("");
  });

  it("forgets a write older than 30 seconds without asking: the index has had its time", async () => {
    const { calls } = serve({});
    ownWrites.record("id-Buty", 4, Date.now() - GIVE_UP_AFTER_MS - 1);
    wrapper = await mountView();

    expect(calls).toHaveLength(0);
    expect(notice().text()).toBe("");
    expect(ownWrites.list.value).toEqual([]);
  });

  it("counts the 30 seconds from the write, not from the opening of the list", async () => {
    const { calls } = serve({ "id-Buty": [false] });
    ownWrites.record("id-Buty", 4, Date.now() - 20_000);
    wrapper = await mountView();
    expect(notice().text()).toBe(WAITING_MESSAGE);

    await vi.advanceTimersByTimeAsync(10_000);
    await flushPromises();

    expect(notice().text()).toContain(LATE_MESSAGE);
    expect(calls.length).toBeLessThanOrEqual(11);
  });
});
