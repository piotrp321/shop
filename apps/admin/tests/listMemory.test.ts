import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { defineComponent, h } from "vue";
import { createMemoryHistory, createRouter, type Router, RouterView } from "vue-router";
import DataTable from "@/components/list/DataTable.vue";
import { installListMemory, reopenList } from "@/composables/listMemory";
import { type PageRequest, type PageResult, useCursorPager } from "@/composables/useCursorPager";
import { type ListParam, useListUrlState } from "@/composables/useListUrlState";

// The return to a list (docs/features/admin-design/spec.md, „Powrót do listy”), tested once on the shared mechanism:
// `useListUrlState` and `useCursorPager` with the options it gives, `DataTable` and the guards of `listMemory`.

type Row = { name: string };
type Query = { q: string | null; status: string | null; sort: string; perPage: number };

const TOTAL = { value: 120, capped: false };
const FIRST: PageResult<Row> = { items: [{ name: "first" }], next: "c2", total: TOTAL };

describe("listMemory: the return to a list", () => {
  let wrapper: VueWrapper | undefined;
  let scrollTo: ReturnType<typeof vi.fn>;

  beforeEach(() => {
    scrollTo = vi.fn();
    window.scrollTo = scrollTo as unknown as typeof window.scrollTo;
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
  });

  /** A panel with a list (`/items`, a route with `meta.list`) and a record (`/items/:id`); every page has a cursor of its own. */
  async function open(address: string, pages: (after: string | null, query: Query) => PageResult<Row> = (after) => (after === null ? FIRST : { items: [{ name: after }], next: `${after}+` })) {
    const fetchPage = vi.fn(async ({ after, query }: PageRequest<Query>) => pages(after, query));
    let pager!: ReturnType<typeof useCursorPager<Row, Query>>;
    const List = defineComponent({
      setup() {
        const url = useListUrlState({
          q: { parse: (raw) => raw, fallback: null } satisfies ListParam<string, null>,
          status: { parse: (raw) => raw, fallback: null } satisfies ListParam<string, null>,
          sort: { parse: (raw) => (raw === "name" || raw === "-name" ? raw : null), fallback: "name" } satisfies ListParam<string, string>,
          perPage: { parse: (raw) => ([10, 25, 50].includes(Number(raw)) ? Number(raw) : null), fallback: 25 } satisfies ListParam<number, number>,
        });
        pager = useCursorPager<Row, Query>(fetchPage, url.query, url.pager);
        return () =>
          h(DataTable<Row>, {
            label: "Lista",
            columns: [{ key: "name", header: "Nazwa" }],
            rows: pager.items.value,
            rowKey: (row: Row) => row.name,
            loading: pager.loading.value,
            loaded: pager.loaded.value,
            error: pager.error.value,
            forbidden: pager.forbidden.value,
            retry: pager.retry,
          });
      },
    });
    const empty = { render: () => null };
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: "/", name: "dashboard", component: empty },
        { path: "/items", name: "items", component: List, meta: { list: true } },
        { path: "/items/:id", name: "item", component: empty },
        { path: "/cards/:id", name: "card", component: List, meta: { list: true } },
      ],
    });
    installListMemory(router);
    await router.push(address);
    wrapper = mount(RouterView, { global: { plugins: [router] } });
    await flushPromises();
    return { router, fetchPage, pager: () => pager };
  }

  const afters = (fetchPage: ReturnType<typeof vi.fn>) => fetchPage.mock.calls.map(([request]) => (request as PageRequest<Query>).after);

  /** Pages on twice (page 3), scrolls the window to 800 and opens a record. */
  async function leaveOnPageThree(router: Router, pager: () => ReturnType<typeof useCursorPager<Row, Query>>) {
    await pager().goNext();
    await pager().goNext();
    window.scrollY = 800;
    window.dispatchEvent(new Event("scroll"));
    await router.push({ name: "item", params: { id: "r-1" } });
    await flushPromises();
  }

  it("Back from a record shows the same page with one request, its total and the position of the window", async () => {
    const { router, fetchPage, pager } = await open("/items?status=paid&sort=-name&perPage=50");
    await leaveOnPageThree(router, pager);
    fetchPage.mockClear();

    router.back();
    await flushPromises();

    expect(router.currentRoute.value.fullPath).toBe("/items?status=paid&sort=-name&perPage=50");
    expect(afters(fetchPage)).toEqual(["c2+"]);
    expect(pager().pageNumber.value).toBe(3);
    expect(pager().range.value).toEqual({ from: 101, to: 101 });
    expect(pager().total.value).toEqual(TOTAL);
    expect(scrollTo).toHaveBeenCalledWith({ top: 800, left: 0, behavior: "instant" });
  });

  it("a link of the panel to the list (crumbs, the menu) brings back the filters, the order, the page size, the page and the position", async () => {
    const { router, fetchPage, pager } = await open("/items?q=buty&status=paid&sort=-name&perPage=10");
    await leaveOnPageThree(router, pager);
    fetchPage.mockClear();

    await router.push({ name: "items" });
    await flushPromises();

    expect(router.currentRoute.value.query).toEqual({ q: "buty", status: "paid", sort: "-name", perPage: "10" });
    expect(afters(fetchPage)).toEqual(["c2+"]);
    expect(pager().pageNumber.value).toBe(3);
    expect(scrollTo).toHaveBeenCalledWith({ top: 800, left: 0, behavior: "instant" });
  });

  it("F6: the item of the open list in the menu sends it from page 3 back to its first page with one request", async () => {
    const { fetchPage, pager } = await open("/items");
    await pager().goNext();
    await pager().goNext();
    fetchPage.mockClear();

    reopenList("items");
    await flushPromises();

    expect(afters(fetchPage)).toEqual([null]);
    expect(pager().pageNumber.value).toBe(1);
    expect(scrollTo).toHaveBeenCalledWith(expect.objectContaining({ top: 0 }));
  });

  it("F6: the item of the open list in the menu while the next page is still being read drops that request and shows the first page", async () => {
    const { fetchPage, pager } = await open("/items");
    let release!: (page: PageResult<Row>) => void;
    fetchPage.mockImplementationOnce(({ signal }: PageRequest<Query>) => new Promise((resolve) => {
      release = resolve;
      signal?.addEventListener("abort", () => resolve({ error: "aborted" }));
    }));
    void pager().goNext();
    await flushPromises();
    fetchPage.mockClear();

    reopenList("items");
    await flushPromises();
    release({ items: [{ name: "late" }], next: null });
    await flushPromises();

    expect(afters(fetchPage)).toEqual([null]);
    expect(pager().pageNumber.value).toBe(1);
    expect(pager().items.value).toEqual([{ name: "first" }]);
  });

  it("a link with parameters of its own (a task of the dashboard) opens them on the first page, at the top", async () => {
    const { router, fetchPage, pager } = await open("/items?status=paid");
    await leaveOnPageThree(router, pager);
    fetchPage.mockClear();

    await router.push({ name: "items", query: { status: "new" } });
    await flushPromises();

    expect(router.currentRoute.value.query).toEqual({ status: "new" });
    expect(afters(fetchPage)).toEqual([null]);
    expect(pager().pageNumber.value).toBe(1);
    expect(scrollTo).not.toHaveBeenCalled();
  });

  it("a link with the very parameters the list was left with is no return: first page, at the top", async () => {
    const { router, fetchPage, pager } = await open("/items?status=paid");
    await leaveOnPageThree(router, pager);
    fetchPage.mockClear();

    await router.push({ name: "items", query: { status: "paid" } });
    await flushPromises();

    expect(afters(fetchPage)).toEqual([null]);
    expect(pager().pageNumber.value).toBe(1);
    expect(scrollTo).not.toHaveBeenCalled();
  });

  it("a return whose rows never came does not scroll the filter chosen after it", async () => {
    let failing = false;
    const { router, pager } = await open("/items?status=paid", (after, query) =>
      failing && query.status === "paid" ? { error: "Nie udało się pobrać danych." } : after === null ? FIRST : { items: [{ name: after }], next: `${after}+` },
    );
    await leaveOnPageThree(router, pager);
    failing = true;
    router.back();
    await flushPromises();
    expect(pager().error.value).not.toBeNull();

    await router.replace({ name: "items", query: { status: "new" } });
    await flushPromises();

    expect(pager().loaded.value).toBe(true);
    expect(scrollTo).not.toHaveBeenCalled();
  });

  it("the parameters of a list go back only to the same path: the card of another record starts afresh", async () => {
    const { router, fetchPage } = await open("/cards/a?perPage=50");
    await router.push({ name: "item", params: { id: "r-1" } });
    fetchPage.mockClear();

    await router.push({ name: "card", params: { id: "b" } });
    await flushPromises();

    expect(router.currentRoute.value.fullPath).toBe("/cards/b");
    expect(fetchPage.mock.calls.map(([request]) => (request as PageRequest<Query>).query.perPage)).toEqual([25]);
  });

  it("Back to an older entry of the list keeps its own address (no filters) and opens it on the first page", async () => {
    const { router, fetchPage, pager } = await open("/items");
    await router.push({ name: "item", params: { id: "r-0" } });
    await router.push({ name: "items", query: { status: "paid" } });
    await flushPromises();
    await leaveOnPageThree(router, pager);
    router.back();
    await flushPromises();
    router.back();
    await flushPromises();
    router.back();
    await flushPromises();
    fetchPage.mockClear();

    expect(router.currentRoute.value.fullPath).toBe("/items");
    expect(pager().pageNumber.value).toBe(1);
  });

  it("a filter chosen on the list that came back starts from the first page, also after a failed one", async () => {
    const { router, fetchPage, pager } = await open("/items?status=paid", (after, query) =>
      query.status === "new" ? { error: "Nie udało się pobrać danych." } : after === null ? FIRST : { items: [{ name: after }], next: `${after}+` },
    );
    await leaveOnPageThree(router, pager);
    router.back();
    await flushPromises();
    fetchPage.mockClear();

    await router.replace({ name: "items", query: { status: "new" } });
    await flushPromises();
    await router.replace({ name: "items", query: { status: "paid" } });
    await flushPromises();

    expect(afters(fetchPage)).toEqual([null, null]);
    expect(pager().pageNumber.value).toBe(1);
  });

  it("a page whose cursor the API refuses opens the list on its first page, and the next return too", async () => {
    let refuse = false;
    const { router, fetchPage, pager } = await open("/items?status=paid", (after) =>
      after === null ? FIRST : refuse ? { error: "Nieprawidłowe parametry wyszukiwania (HTTP 400).", status: 400 } : { items: [{ name: after }], next: `${after}+` },
    );
    await leaveOnPageThree(router, pager);
    refuse = true;
    fetchPage.mockClear();

    router.back();
    await flushPromises();

    expect(afters(fetchPage)).toEqual(["c2+", null]);
    expect(pager().pageNumber.value).toBe(1);
    expect(pager().error.value).toBeNull();
    expect(pager().total.value).toEqual(TOTAL);
  });

  it("a page that fails for a moment (a 5xx) shows the failure, not the first page, and a retry brings it with its total", async () => {
    let failing = false;
    const { router, fetchPage, pager } = await open("/items?status=paid", (after) =>
      after === null ? FIRST : failing ? { error: "Nie udało się pobrać danych (HTTP 503).", status: 503 } : { items: [{ name: after }], next: `${after}+` },
    );
    await leaveOnPageThree(router, pager);
    failing = true;
    fetchPage.mockClear();

    router.back();
    await flushPromises();

    expect(afters(fetchPage)).toEqual(["c2+"]);
    expect(pager().error.value).toBe("Nie udało się pobrać danych (HTTP 503).");
    expect(pager().loaded.value).toBe(false);

    failing = false;
    await pager().retry();

    expect(afters(fetchPage)).toEqual(["c2+", "c2+"]);
    expect(pager().pageNumber.value).toBe(3);
    expect(pager().total.value).toEqual(TOTAL);
  });

  it("a page that got no answer (the network) stays in the memory: the next return asks for it again", async () => {
    let failing = false;
    const { router, fetchPage, pager } = await open("/items?status=paid", (after) =>
      after === null ? FIRST : failing ? { error: "Nie udało się pobrać danych. Sprawdź połączenie z API." } : { items: [{ name: after }], next: `${after}+` },
    );
    await leaveOnPageThree(router, pager);
    failing = true;
    router.back();
    await flushPromises();
    expect(pager().error.value).not.toBeNull();
    await router.push({ name: "item", params: { id: "r-1" } });
    await flushPromises();
    failing = false;
    fetchPage.mockClear();

    router.back();
    await flushPromises();

    expect(afters(fetchPage)).toEqual(["c2+"]);
    expect(pager().pageNumber.value).toBe(3);
    expect(pager().total.value).toEqual(TOTAL);
  });

  it("a reload of the panel (an empty memory) opens the list from its address on the first page", async () => {
    const { fetchPage, pager } = await open("/items?status=paid&perPage=50");

    expect(afters(fetchPage)).toEqual([null]);
    expect(pager().pageNumber.value).toBe(1);
    expect(scrollTo).not.toHaveBeenCalled();
  });
});
