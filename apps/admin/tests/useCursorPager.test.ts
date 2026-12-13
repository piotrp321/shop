import { flushPromises, mount } from "@vue/test-utils";
import { afterEach, describe, expect, it, vi } from "vitest";
import { defineComponent, nextTick, type Ref, ref } from "vue";
import { type PageRequest, type PageResult, useCursorPager } from "@/composables/useCursorPager";

interface Query {
  q: string;
  perPage: number;
}

type Row = { name: string };

const rows = (...names: string[]): Row[] => names.map((name) => ({ name }));

/** Pages by the `after` cursor ("" for the first page); an entry that is an error result fails that page. */
function serve(pages: Record<string, PageResult<Row>>) {
  return vi.fn(async ({ after }: PageRequest<Query>): Promise<PageResult<Row>> => pages[after ?? ""] ?? { error: "Brak strony." });
}

function mountPager(fetchPage: (request: PageRequest<Query>) => Promise<PageResult<Row>>, options: { ready?: Ref<boolean> } = {}) {
  const query = ref<Query>({ q: "", perPage: 25 });
  let pager!: ReturnType<typeof useCursorPager<Row, Query>>;
  const wrapper = mount(
    defineComponent({
      setup() {
        pager = useCursorPager<Row, Query>(fetchPage, query, options);
        return () => null;
      },
    }),
  );
  return { wrapper, pager, query };
}

const names = (pager: { items: Ref<Row[]> }) => pager.items.value.map((row) => row.name);

describe("useCursorPager", () => {
  let wrapper: ReturnType<typeof mountPager>["wrapper"] | undefined;

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
  });

  async function start(fetchPage: ReturnType<typeof serve>, options: { ready?: Ref<boolean> } = {}) {
    const mounted = mountPager(fetchPage, options);
    wrapper = mounted.wrapper;
    await flushPromises();
    return mounted;
  }

  it("without `memory` (a picker in a form) a list mounted again opens on its first page", async () => {
    const fetchPage = serve({ "": { items: rows("A"), next: "c1" }, c1: { items: rows("B"), next: null } });
    const first = await start(fetchPage);
    await first.pager.goNext();
    first.wrapper.unmount();
    fetchPage.mockClear();

    const second = await start(fetchPage);

    expect(fetchPage).toHaveBeenCalledTimes(1);
    expect(fetchPage.mock.calls[0]![0].after).toBeNull();
    expect(second.pager.pageNumber.value).toBe(1);
  });

  it("loads the first page of the query on mount", async () => {
    const fetchPage = serve({ "": { items: rows("A", "B"), next: null } });
    const { pager } = await start(fetchPage);

    expect(fetchPage).toHaveBeenCalledTimes(1);
    expect(fetchPage).toHaveBeenCalledWith({ query: { q: "", perPage: 25 }, after: null, signal: expect.any(AbortSignal) });
    expect(names(pager)).toEqual(["A", "B"]);
    expect(pager.loaded.value).toBe(true);
    expect(pager.loading.value).toBe(false);
    expect(pager.hasNext.value).toBe(false);
    expect(pager.hasPrevious.value).toBe(false);
    expect(pager.pageNumber.value).toBe(1);
  });

  it("pages forward and back with the cursors, keeping the stack of the visited ones", async () => {
    const fetchPage = serve({
      "": { items: rows("A"), next: "c1" },
      c1: { items: rows("B"), next: "c2" },
      c2: { items: rows("C"), next: null },
    });
    const { pager } = await start(fetchPage);

    await pager.goNext();
    await pager.goNext();
    expect(names(pager)).toEqual(["C"]);
    expect(pager.pageNumber.value).toBe(3);
    expect(pager.hasNext.value).toBe(false);

    await pager.goPrevious();
    expect(names(pager)).toEqual(["B"]);
    await pager.goPrevious();
    expect(names(pager)).toEqual(["A"]);
    expect(fetchPage.mock.calls.map(([request]) => request.after)).toEqual([null, "c1", "c2", "c1", null]);
    expect(pager.hasPrevious.value).toBe(false);
  });

  it("does not ask for a page that does not exist", async () => {
    const fetchPage = serve({ "": { items: rows("A"), next: null } });
    const { pager } = await start(fetchPage);

    await pager.goNext();
    await pager.goPrevious();

    expect(fetchPage).toHaveBeenCalledTimes(1);
  });

  it("numbers the rows of the page from the page number, the page size and the rows of the answer", async () => {
    const full = Array.from({ length: 25 }, (_, index) => `P${index}`);
    const fetchPage = serve({
      "": { items: rows(...full), next: "c1" },
      c1: { items: rows(...full), next: "c2" },
      c2: { items: rows("X", "Y"), next: null },
    });
    const { pager } = await start(fetchPage);
    expect(pager.range.value).toEqual({ from: 1, to: 25 });

    await pager.goNext();
    expect(pager.range.value).toEqual({ from: 26, to: 50 });

    await pager.goNext();
    expect(pager.range.value).toEqual({ from: 51, to: 52 });
  });

  it("has no range for an empty page", async () => {
    const { pager } = await start(serve({ "": { items: [], next: null } }));

    expect(pager.range.value).toBeNull();
  });

  it("goes back to the first page when the query changes, dropping the cursors, with one request", async () => {
    const fetchPage = serve({ "": { items: rows("A"), next: "c1" }, c1: { items: rows("B"), next: null } });
    const { pager, query } = await start(fetchPage);
    await pager.goNext();
    expect(pager.hasPrevious.value).toBe(true);

    query.value = { q: "x", perPage: 25 };
    await flushPromises();

    expect(fetchPage).toHaveBeenCalledTimes(3);
    expect(fetchPage).toHaveBeenLastCalledWith({ query: { q: "x", perPage: 25 }, after: null, signal: expect.any(AbortSignal) });
    expect(pager.hasPrevious.value).toBe(false);
    expect(pager.pageNumber.value).toBe(1);
    expect(names(pager)).toEqual(["A"]);
  });

  it("does not ask again for a query that is equal to the one it has", async () => {
    const fetchPage = serve({ "": { items: rows("A"), next: null } });
    const { query } = await start(fetchPage);

    query.value = { q: "", perPage: 25 };
    await flushPromises();

    expect(fetchPage).toHaveBeenCalledTimes(1);
  });

  it("numbers the rows by the page size of the page that is shown", async () => {
    const fetchPage = serve({ "": { items: rows("A", "B"), next: "c1" }, c1: { items: rows("C"), next: null } });
    const { pager, query } = await start(fetchPage);
    await pager.goNext();
    expect(pager.range.value).toEqual({ from: 26, to: 26 });

    query.value = { q: "", perPage: 10 };
    await flushPromises();
    expect(fetchPage).toHaveBeenLastCalledWith({ query: { q: "", perPage: 10 }, after: null, signal: expect.any(AbortSignal) });
    expect(pager.range.value).toEqual({ from: 1, to: 2 });
  });

  it("ignores an older response that arrives after a newer request", async () => {
    let finishFirst!: (value: PageResult<Row>) => void;
    const fetchPage = vi
      .fn<(request: PageRequest<Query>) => Promise<PageResult<Row>>>()
      .mockImplementationOnce(() => new Promise((resolve) => (finishFirst = resolve)))
      .mockImplementation(async () => ({ items: rows("Nowy"), next: null }));
    const { pager, query } = await start(fetchPage);

    query.value = { q: "x", perPage: 25 };
    await flushPromises();
    finishFirst({ items: rows("Stary"), next: null });
    await flushPromises();

    expect(names(pager)).toEqual(["Nowy"]);
    expect(pager.loading.value).toBe(false);
  });

  it("ignores a response that arrives after the query changed during a page change", async () => {
    let finishNext!: (value: PageResult<Row>) => void;
    const fetchPage = vi
      .fn<(request: PageRequest<Query>) => Promise<PageResult<Row>>>()
      .mockImplementationOnce(async () => ({ items: rows("A"), next: "c1" }))
      .mockImplementationOnce(() => new Promise((resolve) => (finishNext = resolve)))
      .mockImplementation(async () => ({ items: rows("Nowy"), next: null }));
    const { pager, query } = await start(fetchPage);

    void pager.goNext();
    query.value = { q: "x", perPage: 25 };
    await flushPromises();
    finishNext({ items: rows("B"), next: null });
    await flushPromises();

    expect(names(pager)).toEqual(["Nowy"]);
    expect(pager.pageNumber.value).toBe(1);
  });

  describe("a failed change of the query (#251 F10)", () => {
    it("shows no rows and no pager, only the error, until a retry succeeds", async () => {
      const pages: Record<string, PageResult<Row>> = { "": { items: rows("A"), next: "c1" } };
      const fetchPage = serve(pages);
      const { pager, query } = await start(fetchPage);

      pages[""] = { error: "Nie udało się." };
      query.value = { q: "x", perPage: 25 };
      await flushPromises();

      expect(pager.error.value).toBe("Nie udało się.");
      expect(pager.items.value).toEqual([]);
      expect(pager.loaded.value).toBe(false);
      expect(pager.hasNext.value).toBe(false);
      expect(pager.hasPrevious.value).toBe(false);
      expect(pager.range.value).toBeNull();

      pages[""] = { items: rows("Nowy"), next: null };
      await pager.retry();
      expect(pager.error.value).toBeNull();
      expect(names(pager)).toEqual(["Nowy"]);
      expect(pager.loaded.value).toBe(true);
      expect(fetchPage).toHaveBeenLastCalledWith({ query: { q: "x", perPage: 25 }, after: null, signal: expect.any(AbortSignal) });
    });

    it("also hides the rows when the very first load fails", async () => {
      const { pager } = await start(serve({ "": { error: "Nie udało się." } }));

      expect(pager.loaded.value).toBe(false);
      expect(pager.error.value).toBe("Nie udało się.");
    });

    it("keeps the old rows while the new query is loading", async () => {
      let finish!: (value: PageResult<Row>) => void;
      const fetchPage = vi
        .fn<(request: PageRequest<Query>) => Promise<PageResult<Row>>>()
        .mockImplementationOnce(async () => ({ items: rows("A"), next: null }))
        .mockImplementationOnce(() => new Promise((resolve) => (finish = resolve)));
      const { pager, query } = await start(fetchPage);

      query.value = { q: "x", perPage: 25 };
      await flushPromises();
      expect(pager.loading.value).toBe(true);
      expect(names(pager)).toEqual(["A"]);

      finish({ items: rows("B"), next: null });
      await flushPromises();
      expect(names(pager)).toEqual(["B"]);
    });

    it("turns a thrown error into a failure too", async () => {
      const fetchPage = vi.fn().mockRejectedValue(new Error("offline"));
      const { pager } = await start(fetchPage);

      expect(pager.error.value).not.toBeNull();
      expect(pager.loaded.value).toBe(false);
    });
  });

  describe("a failed change of the page", () => {
    it("keeps the page that is shown with its pager and retries the page that failed", async () => {
      const pages: Record<string, PageResult<Row>> = { "": { items: rows("A"), next: "c1" }, c1: { error: "Nie udało się." } };
      const { pager } = await start(serve(pages));

      await pager.goNext();
      expect(pager.error.value).toBe("Nie udało się.");
      expect(names(pager)).toEqual(["A"]);
      expect(pager.loaded.value).toBe(true);
      expect(pager.pageNumber.value).toBe(1);
      expect(pager.hasNext.value).toBe(true);

      pages.c1 = { items: rows("B"), next: null };
      await pager.retry();
      expect(pager.error.value).toBeNull();
      expect(names(pager)).toEqual(["B"]);
      expect(pager.pageNumber.value).toBe(2);
    });

    it("keeps the page when going back fails", async () => {
      const pages: Record<string, PageResult<Row>> = {
        "": { items: rows("A"), next: "c1" },
        c1: { items: rows("B"), next: null },
      };
      const { pager } = await start(serve(pages));
      await pager.goNext();

      pages[""] = { error: "Nie udało się." };
      await pager.goPrevious();

      expect(pager.error.value).toBe("Nie udało się.");
      expect(names(pager)).toEqual(["B"]);
      expect(pager.pageNumber.value).toBe(2);
    });
  });

  describe("a failed refresh of the current page", () => {
    it("reloads the page that is shown and keeps it when the reload fails", async () => {
      const pages: Record<string, PageResult<Row>> = { "": { items: rows("A"), next: "c1" }, c1: { items: rows("B"), next: null } };
      const fetchPage = serve(pages);
      const { pager } = await start(fetchPage);
      await pager.goNext();

      pages.c1 = { items: rows("B", "B2"), next: null };
      await pager.refresh();
      expect(names(pager)).toEqual(["B", "B2"]);
      expect(pager.pageNumber.value).toBe(2);
      expect(fetchPage).toHaveBeenLastCalledWith({ query: { q: "", perPage: 25 }, after: "c1", signal: expect.any(AbortSignal) });

      pages.c1 = { error: "Nie udało się." };
      await pager.refresh();
      expect(pager.error.value).toBe("Nie udało się.");
      expect(names(pager)).toEqual(["B", "B2"]);
      expect(pager.pageNumber.value).toBe(2);
    });
  });

  describe("what shows while a new request runs", () => {
    function hanging() {
      const finishers: ((value: PageResult<Row>) => void)[] = [];
      const fetchPage = vi.fn<(request: PageRequest<Query>) => Promise<PageResult<Row>>>();
      return { fetchPage, finishers, hang: () => fetchPage.mockImplementationOnce(() => new Promise((resolve) => finishers.push(resolve))) };
    }

    it("drops the error of the old query as soon as a new query starts, and shows it again if the new one fails", async () => {
      const { fetchPage, finishers, hang } = hanging();
      fetchPage.mockImplementationOnce(async () => ({ error: "Nie udało się." }));
      const { pager, query } = await start(fetchPage);
      expect(pager.error.value).toBe("Nie udało się.");

      hang();
      query.value = { q: "x", perPage: 25 };
      await flushPromises();
      expect(pager.loading.value).toBe(true);
      expect(pager.error.value).toBeNull();
      expect(pager.forbidden.value).toBe(false);

      finishers[0]!({ error: "Znowu.", forbidden: true });
      await flushPromises();
      expect(pager.error.value).toBe("Znowu.");
      expect(pager.forbidden.value).toBe(true);
    });

    it("drops the error of a failed neighbouring page when the query changes", async () => {
      const { fetchPage, finishers, hang } = hanging();
      fetchPage.mockImplementationOnce(async () => ({ items: rows("A"), next: "c1" })).mockImplementationOnce(async () => ({ error: "Nie udało się." }));
      const { pager, query } = await start(fetchPage);
      await pager.goNext();
      expect(pager.error.value).toBe("Nie udało się.");

      hang();
      query.value = { q: "x", perPage: 25 };
      await flushPromises();
      expect(pager.error.value).toBeNull();
      expect(finishers).toHaveLength(1);
    });

    it("keeps the error while a retry runs", async () => {
      const { fetchPage, hang } = hanging();
      fetchPage.mockImplementationOnce(async () => ({ error: "Nie udało się." }));
      const { pager } = await start(fetchPage);

      hang();
      void pager.retry();
      await flushPromises();
      expect(pager.loading.value).toBe(true);
      expect(pager.error.value).toBe("Nie udało się.");
    });

    it("has no range while a new query loads, since the old rows are not of its first page", async () => {
      const { fetchPage, finishers, hang } = hanging();
      fetchPage
        .mockImplementationOnce(async () => ({ items: rows("A"), next: "c1" }))
        .mockImplementationOnce(async () => ({ items: rows("B", "C"), next: null }));
      const { pager, query } = await start(fetchPage);
      await pager.goNext();
      expect(pager.range.value).toEqual({ from: 26, to: 27 });

      hang();
      query.value = { q: "x", perPage: 25 };
      await flushPromises();
      expect(pager.loading.value).toBe(true);
      expect(names(pager)).toEqual(["B", "C"]);
      expect(pager.range.value).toBeNull();

      finishers[0]!({ items: rows("N"), next: null });
      await flushPromises();
      expect(pager.range.value).toEqual({ from: 1, to: 1 });
    });

    it("keeps the range of the page that is shown while a neighbouring page loads", async () => {
      const { fetchPage, hang } = hanging();
      fetchPage.mockImplementationOnce(async () => ({ items: rows("A", "B"), next: "c1" }));
      const { pager } = await start(fetchPage);

      hang();
      void pager.goNext();
      await flushPromises();
      expect(pager.range.value).toEqual({ from: 1, to: 2 });
      expect(pager.pageNumber.value).toBe(1);
    });

    it("is loading while it waits for the query to be ready, before the first answer", async () => {
      const fetchPage = serve({ "": { items: rows("A"), next: null } });
      const ready = ref(false);
      const mounted = mountPager(fetchPage, { ready });
      wrapper = mounted.wrapper;
      await flushPromises();
      expect(fetchPage).not.toHaveBeenCalled();
      expect(mounted.pager.loading.value).toBe(true);

      ready.value = true;
      await flushPromises();
      expect(mounted.pager.loading.value).toBe(false);
      expect(mounted.pager.loaded.value).toBe(true);
    });
  });

  describe("403", () => {
    it("is reported as forbidden, and a later success clears it", async () => {
      const pages: Record<string, PageResult<Row>> = { "": { error: "Nie masz dostępu.", forbidden: true } };
      const { pager } = await start(serve(pages));

      expect(pager.forbidden.value).toBe(true);
      expect(pager.error.value).toBe("Nie masz dostępu.");

      pages[""] = { items: rows("A"), next: null };
      await pager.retry();
      expect(pager.forbidden.value).toBe(false);
      expect(pager.error.value).toBeNull();
    });
  });

  describe("ready", () => {
    it("asks for nothing until the query is ready, then once for the newest query", async () => {
      const fetchPage = serve({ "": { items: rows("A"), next: null } });
      const ready = ref(false);
      const mounted = mountPager(fetchPage, { ready });
      wrapper = mounted.wrapper;
      await flushPromises();
      expect(fetchPage).not.toHaveBeenCalled();
      expect(mounted.pager.loaded.value).toBe(false);

      mounted.query.value = { q: "x", perPage: 25 };
      await flushPromises();
      expect(fetchPage).not.toHaveBeenCalled();

      ready.value = true;
      await flushPromises();
      expect(fetchPage).toHaveBeenCalledTimes(1);
      expect(fetchPage).toHaveBeenCalledWith({ query: { q: "x", perPage: 25 }, after: null, signal: expect.any(AbortSignal) });
    });
  });

  describe("the total of the first page (decisions A3, P7)", () => {
    const total = (value: number, capped = false) => ({ value, capped });

    it("starts without a total and has the one of the first page once it came", async () => {
      const { pager } = await start(serve({ "": { items: rows("A"), next: null, total: total(1) } }));

      expect(pager.total.value).toEqual({ value: 1, capped: false });
    });

    it("keeps the total of the first page on the next pages, which have none", async () => {
      const fetchPage = serve({
        "": { items: rows("A"), next: "c1", total: total(1234) },
        c1: { items: rows("B"), next: "c2", total: null },
        c2: { items: rows("C"), next: null },
      });
      const { pager } = await start(fetchPage);

      await pager.goNext();
      expect(pager.total.value).toEqual({ value: 1234, capped: false });
      await pager.goNext();
      expect(pager.total.value).toEqual({ value: 1234, capped: false });
      await pager.goPrevious();
      expect(pager.total.value).toEqual({ value: 1234, capped: false });
    });

    it("takes the total again when it goes back to the first page", async () => {
      const pages: Record<string, PageResult<Row>> = {
        "": { items: rows("A"), next: "c1", total: total(10) },
        c1: { items: rows("B"), next: null, total: null },
      };
      const { pager } = await start(serve(pages));
      await pager.goNext();

      pages[""] = { items: rows("A"), next: "c1", total: total(11) };
      await pager.goPrevious();

      expect(pager.total.value).toEqual({ value: 11, capped: false });
    });

    it("keeps a capped total as it is", async () => {
      const { pager } = await start(serve({ "": { items: rows("A"), next: null, total: total(10_000, true) } }));

      expect(pager.total.value).toEqual({ value: 10_000, capped: true });
    });

    it("drops the total as soon as the query changes and takes the one of the new query", async () => {
      let finish!: (value: PageResult<Row>) => void;
      const fetchPage = vi
        .fn<(request: PageRequest<Query>) => Promise<PageResult<Row>>>()
        .mockImplementationOnce(async () => ({ items: rows("A"), next: "c1", total: total(50) }))
        .mockImplementationOnce(() => new Promise<PageResult<Row>>((resolve) => (finish = resolve)));
      const { pager, query } = await start(fetchPage);
      expect(pager.total.value).toEqual({ value: 50, capped: false });

      query.value = { q: "x", perPage: 25 };
      await flushPromises();
      expect(pager.total.value).toBeNull();

      finish({ items: rows("X"), next: null, total: total(1) });
      await flushPromises();
      expect(pager.total.value).toEqual({ value: 1, capped: false });
    });

    it("drops the total also when the answer to the new query is a failure", async () => {
      const pages: Record<string, PageResult<Row>> = { "": { items: rows("A"), next: null, total: total(50) } };
      const { pager, query } = await start(serve(pages));

      pages[""] = { error: "Nie udało się." };
      query.value = { q: "x", perPage: 25 };
      await flushPromises();

      expect(pager.error.value).toBe("Nie udało się.");
      expect(pager.total.value).toBeNull();

      pages[""] = { items: rows("Nowy"), next: null, total: total(7) };
      await pager.retry();
      expect(pager.total.value).toEqual({ value: 7, capped: false });
    });

    it("drops the total when the page size changes, which is a new query", async () => {
      const fetchPage = serve({ "": { items: rows("A"), next: null, total: total(3) } });
      const { pager, query } = await start(fetchPage);

      query.value = { q: "", perPage: 50 };
      await flushPromises();

      expect(fetchPage).toHaveBeenCalledTimes(2);
      expect(pager.total.value).toEqual({ value: 3, capped: false });
    });

    it("keeps the total when a change of the page fails", async () => {
      const { pager } = await start(serve({ "": { items: rows("A"), next: "c1", total: total(40) }, c1: { error: "Nie udało się." } }));

      await pager.goNext();

      expect(pager.error.value).toBe("Nie udało się.");
      expect(pager.total.value).toEqual({ value: 40, capped: false });
    });

    it("keeps the total when a later page is loaded again", async () => {
      const { pager } = await start(
        serve({ "": { items: rows("A"), next: "c1", total: total(40) }, c1: { items: rows("B"), next: null, total: null } }),
      );
      await pager.goNext();

      await pager.refresh();

      expect(pager.total.value).toEqual({ value: 40, capped: false });
    });

    it("has no total when the first page does not carry one", async () => {
      const { pager } = await start(serve({ "": { items: rows("A"), next: null } }));

      expect(pager.total.value).toBeNull();
    });
  });

  describe("aborting the requests that are no longer wanted", () => {
    /** A page source that, like `fetch`, settles an aborted request (the lists turn that failure into an error result). */
    function abortable() {
      const requests: { request: PageRequest<Query>; finish: (value: PageResult<Row>) => void }[] = [];
      const fetchPage = vi.fn(
        (request: PageRequest<Query>) =>
          new Promise<PageResult<Row>>((resolve) => {
            requests.push({ request, finish: resolve });
            request.signal.addEventListener("abort", () => resolve({ error: "Nie udało się pobrać danych." }));
          }),
      );
      return { fetchPage, requests };
    }

    const signalOf = (requests: { request: PageRequest<Query> }[], index: number) => requests[index]!.request.signal;

    it("gives every request its own signal, not aborted while the request is the wanted one", async () => {
      const { fetchPage, requests } = abortable();
      await start(fetchPage);

      expect(signalOf(requests, 0)).toBeInstanceOf(AbortSignal);
      expect(signalOf(requests, 0).aborted).toBe(false);
    });

    it("aborts the request that a new query replaces, and only that one", async () => {
      const { fetchPage, requests } = abortable();
      const { query } = await start(fetchPage);

      query.value = { q: "x", perPage: 25 };
      await flushPromises();

      expect(signalOf(requests, 0).aborted).toBe(true);
      expect(signalOf(requests, 1).aborted).toBe(false);
      expect(signalOf(requests, 1)).not.toBe(signalOf(requests, 0));
    });

    it("aborts a change of the page that another change of the page replaces", async () => {
      const { fetchPage, requests } = abortable();
      const { pager } = await start(fetchPage);
      requests[0]!.finish({ items: rows("A"), next: "c1" });
      await flushPromises();
      void pager.goNext();
      await flushPromises();
      requests[1]!.finish({ items: rows("B"), next: "c2" });
      await flushPromises();

      void pager.goNext();
      await flushPromises();
      expect(requests).toHaveLength(3);
      void pager.goPrevious();
      await flushPromises();

      expect(signalOf(requests, 2).aborted).toBe(true);
      expect(signalOf(requests, 3).aborted).toBe(false);
    });

    it("aborts the page that a new query replaces during a change of the page", async () => {
      const { fetchPage, requests } = abortable();
      const { pager, query } = await start(fetchPage);
      requests[0]!.finish({ items: rows("A"), next: "c1" });
      await flushPromises();
      void pager.goNext();
      await flushPromises();

      query.value = { q: "x", perPage: 25 };
      await flushPromises();

      expect(signalOf(requests, 1).aborted).toBe(true);
      expect(signalOf(requests, 2).aborted).toBe(false);
    });

    it("aborts the request that a retry or a refresh replaces", async () => {
      const { fetchPage, requests } = abortable();
      const { pager } = await start(fetchPage);

      void pager.retry();
      await flushPromises();
      expect(signalOf(requests, 0).aborted).toBe(true);
      expect(signalOf(requests, 1).aborted).toBe(false);

      void pager.refresh();
      await flushPromises();
      expect(signalOf(requests, 1).aborted).toBe(true);
      expect(signalOf(requests, 2).aborted).toBe(false);
    });

    it("leaves the signal of a request that has been answered alone", async () => {
      const { fetchPage, requests } = abortable();
      const { query } = await start(fetchPage);
      requests[0]!.finish({ items: rows("A"), next: null });
      await flushPromises();

      query.value = { q: "x", perPage: 25 };
      await flushPromises();

      expect(signalOf(requests, 0).aborted).toBe(false);
    });

    it("shows no error and changes nothing when a replaced request ends as aborted", async () => {
      const { fetchPage, requests } = abortable();
      const { pager, query } = await start(fetchPage);
      requests[0]!.finish({ items: rows("A"), next: null });
      await flushPromises();

      query.value = { q: "x", perPage: 25 };
      await flushPromises();
      void pager.refresh();
      await flushPromises();

      // The request of the query was aborted by the refresh and answered with a failure: that failure is not shown.
      expect(signalOf(requests, 1).aborted).toBe(true);
      expect(pager.error.value).toBeNull();
      expect(pager.forbidden.value).toBe(false);
      expect(pager.loading.value).toBe(true);
      expect(names(pager)).toEqual(["A"]);

      requests[2]!.finish({ items: rows("B"), next: null });
      await flushPromises();
      expect(pager.error.value).toBeNull();
      expect(names(pager)).toEqual(["B"]);
      expect(pager.loading.value).toBe(false);
    });

    it("aborts the request in flight when the pager is gone, and shows no error for it", async () => {
      const { fetchPage, requests } = abortable();
      const mounted = mountPager(fetchPage);
      wrapper = mounted.wrapper;
      await flushPromises();

      mounted.wrapper.unmount();
      wrapper = undefined;
      await flushPromises();

      expect(signalOf(requests, 0).aborted).toBe(true);
      expect(mounted.pager.error.value).toBeNull();
      expect(mounted.pager.loaded.value).toBe(false);
    });

    it("does not abort an answered request when the pager is gone", async () => {
      const { fetchPage, requests } = abortable();
      const mounted = mountPager(fetchPage);
      wrapper = mounted.wrapper;
      await flushPromises();
      requests[0]!.finish({ items: rows("A"), next: null });
      await flushPromises();

      mounted.wrapper.unmount();
      wrapper = undefined;

      expect(signalOf(requests, 0).aborted).toBe(false);
    });

    it("still retries a failed request, with a fresh signal, after other requests were aborted", async () => {
      const { fetchPage, requests } = abortable();
      const { pager, query } = await start(fetchPage);
      query.value = { q: "x", perPage: 25 };
      await flushPromises();
      requests[1]!.finish({ error: "Nie udało się." });
      await flushPromises();
      expect(pager.error.value).toBe("Nie udało się.");

      void pager.retry();
      await flushPromises();

      expect(requests).toHaveLength(3);
      expect(requests[2]!.request.query).toEqual({ q: "x", perPage: 25 });
      expect(signalOf(requests, 2).aborted).toBe(false);
      expect(pager.error.value).toBe("Nie udało się.");
      expect(pager.loading.value).toBe(true);

      requests[2]!.finish({ items: rows("Nowy"), next: null });
      await flushPromises();
      expect(pager.error.value).toBeNull();
      expect(names(pager)).toEqual(["Nowy"]);
    });
  });

  describe("degraded (the API read the page from the database because the search index could not answer)", () => {
    it("is false until a page says otherwise, and follows the page that is shown", async () => {
      const fetchPage = serve({
        "": { items: rows("A"), next: "c1", degraded: true },
        c1: { items: rows("B"), next: null },
      });
      const { pager } = await start(fetchPage);

      expect(pager.degraded.value).toBe(true);
      await pager.goNext();
      expect(pager.degraded.value).toBe(false);
      await pager.goPrevious();
      expect(pager.degraded.value).toBe(true);
    });

    it("is false for a page without the field", async () => {
      const { pager } = await start(serve({ "": { items: rows("A"), next: null } }));

      expect(pager.degraded.value).toBe(false);
    });

    it("stays while a failed change of the page keeps the page that is shown", async () => {
      const fetchPage = serve({ "": { items: rows("A"), next: "c1", degraded: true }, c1: { error: "Nie udało się." } });
      const { pager } = await start(fetchPage);

      await pager.goNext();

      expect(names(pager)).toEqual(["A"]);
      expect(pager.degraded.value).toBe(true);
    });

    it("is gone with the rows when the new query fails", async () => {
      const fetchPage = vi.fn(async ({ query }: PageRequest<Query>): Promise<PageResult<Row>> => (query.q === "x" ? { error: "Nie udało się." } : { items: rows("A"), next: null, degraded: true }));
      const { pager, query } = await start(fetchPage);
      expect(pager.degraded.value).toBe(true);

      query.value = { q: "x", perPage: 25 };
      await flushPromises();

      expect(pager.items.value).toEqual([]);
      expect(pager.degraded.value).toBe(false);
    });
  });

  it("ignores a response that arrives after the pager is gone", async () => {
    let finish!: (value: PageResult<Row>) => void;
    const fetchPage = vi.fn(() => new Promise<PageResult<Row>>((resolve) => (finish = resolve)));
    const mounted = mountPager(fetchPage);
    wrapper = mounted.wrapper;
    await nextTick();

    mounted.wrapper.unmount();
    wrapper = undefined;
    finish({ items: rows("A"), next: null });
    await flushPromises();

    expect(mounted.pager.items.value).toEqual([]);
    expect(mounted.pager.loaded.value).toBe(false);
  });
});
