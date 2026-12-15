import { flushPromises, mount } from "@vue/test-utils";
import { staffWith } from "./staffAccess";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import type { components } from "@/api/schema";
import { useAuthStore } from "@/stores/auth";
import ReviewsView from "@/views/ReviewsView.vue";
import type { WithOptionalTotal } from "./listPage";

type ReviewList = WithOptionalTotal<components["schemas"]["BackofficeReviewList"]>;
type Review = components["schemas"]["BackofficeReview"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

const LIST = "/api/v1/admin/reviews";
const SUMMARY = "/api/v1/admin/reviews/summary";
type Summary = components["schemas"]["RatingSummary"];

const SUMMARY_DATA: Summary = {
  average: 4.2,
  count: 6,
  stars: [
    { rating: 5, count: 4, percent: 67 },
    { rating: 4, count: 1, percent: 17 },
    { rating: 3, count: 0, percent: 0 },
    { rating: 2, count: 0, percent: 0 },
    { rating: 1, count: 1, percent: 17 },
  ],
};

function review(id: string, overrides: Partial<Review> = {}): Review {
  return {
    id,
    version: 1,
    productId: "p-1",
    productName: "Kurtka puchowa",
    productImage: null,
    authorName: "Jan K.",
    rating: 4,
    body: "Ciepła i lekka.",
    status: "pending",
    submittedAt: "2026-11-12T10:00:00+00:00",
    ...overrides,
  };
}

let summaryAnswer: Summary | number = SUMMARY_DATA;

function serve(answer: ReviewList | number) {
  mocks.get.mockImplementation(async (path: string) => {
    const body = path === SUMMARY ? summaryAnswer : answer;
    return typeof body === "number" ? { data: undefined, response: { status: body } } : { data: body, response: { status: 200 } };
  });
}

/** The queries of the list, without the requests of the summary. */
function queries(): Record<string, unknown>[] {
  return mocks.get.mock.calls.filter(([path]) => path === LIST).map(([, options]) => (options as { params: { query: Record<string, unknown> } }).params.query);
}

async function openExportMenuAndPickCsv(wrapper: { get: (selector: string) => { trigger: (event: string, options?: object) => Promise<void> } }) {
  await wrapper.get("[data-testid=csv-export-menu]").trigger("keydown", { key: "Enter" });
  await flushPromises();
  (document.querySelector("[data-testid=csv-export]") as HTMLElement).click();
  await flushPromises();
}

const summaryRequests = () => mocks.get.mock.calls.filter(([path]) => path === SUMMARY).length;

/** Opens the status menu and picks an option. */
async function pickStatus(wrapper: { get: (selector: string) => { trigger: (event: string, options?: object) => Promise<void> } }, value: string) {
  await wrapper.get("[data-testid=status-filter]").trigger("keydown", { key: "Enter" });
  await flushPromises();
  (document.querySelector(`[data-testid=status-option-${value}]`) as HTMLElement).click();
  await flushPromises();
}

async function mountView(path = "/reviews", roles: string[] = ["admin"]) {
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/exports", name: "exports", component: empty },
      { path: "/products/:id", name: "product", component: empty },
      { path: "/reviews", name: "reviews", component: ReviewsView },
    ],
  });
  await router.push(path);
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = staffWith(roles);
  const wrapper = mount(ReviewsView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

describe("ReviewsView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;
  let successToast: MockInstance<typeof toast.success>;
  let errorToast: MockInstance<typeof toast.error>;

  beforeEach(() => {
    summaryAnswer = SUMMARY_DATA;
    mocks.get.mockReset();
    mocks.post.mockReset();
    successToast = vi.spyOn(toast, "success").mockImplementation(() => 1);
    errorToast = vi.spyOn(toast, "error").mockImplementation(() => 1);
    // The table (a screen from 640 px), not the cards of a phone.
    vi.stubGlobal("matchMedia", (query: string) => ({
      matches: query === "(min-width: 640px)",
      media: query,
      addEventListener: () => {},
      removeEventListener: () => {},
      addListener: () => {},
      removeListener: () => {},
    }));
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
  });

  const row = (index = 0) => wrapper!.findAll("[data-testid=review-row]")[index]!;

  it("narrows the list to the product of the address, names it in a chip and clears it with „Wyczyść filtry”", async () => {
    const id = "0192f0c4-1111-7000-8000-000000000001";
    serve({ items: [review("r-1", { productId: id })], nextCursor: null });
    wrapper = await mountView(`/reviews?product=${id}`);

    expect(queries()).toEqual([{ status: "pending", productId: id }]);
    expect(wrapper.get("[data-testid=product-chip]").text()).toBe("Produkt: Kurtka puchowa");
    mocks.post.mockResolvedValue({ data: { id: "e1", type: "reviews", status: "pending" }, response: { status: 202 } });
    await openExportMenuAndPickCsv(wrapper);
    expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "reviews", filters: { status: "pending", productId: id } } });

    await wrapper.get("[data-testid=clear-filters]").trigger("click");
    await flushPromises();

    expect(wrapper.router.currentRoute.value.query.product).toBeUndefined();
    expect(queries().at(-1)).toEqual({ status: "pending" });
    expect(wrapper.find("[data-testid=product-chip]").exists()).toBe(false);
  });

  it("ignores a product in the address that is not a UUID", async () => {
    serve({ items: [review("r-1")], nextCursor: null });
    wrapper = await mountView("/reviews?product=nie-uuid");

    expect(queries()).toEqual([{ status: "pending" }]);
    expect(wrapper.find("[data-testid=product-chip]").exists()).toBe(false);
  });

  it("opens on the reviews to moderate under the H1 „Opinie” with the status menu „Do moderacji”", async () => {
    serve({ items: [review("r-1")], nextCursor: null });
    wrapper = await mountView();

    expect(queries()).toEqual([{ status: "pending" }]);
    expect(wrapper.get("h1").text()).toBe("Opinie");
    expect(wrapper.get("nav[aria-label=Okruszki]").text()).toMatch(/^Pulpit.*Katalog.*Opinie$/);
    expect(wrapper.get("[data-testid=status-filter]").text()).toBe("Do moderacji");
    expect(wrapper.get("[data-testid=status-filter]").attributes("aria-label")).toBe("Status: Do moderacji");
    expect(wrapper.find("[data-testid=clear-filters]").exists()).toBe(false);
  });

  describe("the summary of the ratings", () => {
    it("shows the average with a decimal comma, the count and the distribution 5 to 1 with the counts", async () => {
      serve({ items: [review("r-1")], nextCursor: null });
      wrapper = await mountView();

      expect(summaryRequests()).toBe(1);
      expect(wrapper.get("[data-testid=review-summary-average]").text()).toBe("Średnia ocena: 4,2");
      expect(wrapper.get("[data-testid=review-summary-count]").text()).toBe("Na podstawie 6 opublikowanych opinii");
      const rows = wrapper.findAll("[data-testid=review-summary-row]").map((row) => row.text().replace(/\s+/g, " ").replace(/(gwiazd\S*:)(\d)/, "$1 $2"));
      expect(rows).toEqual(["5 gwiazdek: 4 (67%)", "4 gwiazdki: 1 (17%)", "3 gwiazdki: 0 (0%)", "2 gwiazdki: 0 (0%)", "1 gwiazdka: 1 (17%)"]);
    });

    it("says there are no ratings yet", async () => {
      summaryAnswer = { average: null, count: 0, stars: SUMMARY_DATA.stars.map((row) => ({ ...row, count: 0, percent: 0 })) };
      serve({ items: [], nextCursor: null });
      wrapper = await mountView();

      expect(wrapper.get("[data-testid=review-summary-average]").text()).toBe("Brak ocen");
      expect(wrapper.get("[data-testid=review-summary-count]").text()).toBe("Na podstawie 0 opublikowanych opinii");
    });

    it("shows its own error with a retry and leaves the moderation working", async () => {
      summaryAnswer = 500;
      serve({ items: [review("r-1")], nextCursor: null });
      wrapper = await mountView();

      expect(wrapper.get("[data-testid=review-summary-error]").text()).toContain("Nie udało się pobrać podsumowania ocen (HTTP 500).");
      expect(wrapper.findAll("[data-testid=review-row]")).toHaveLength(1);
      expect(wrapper.find("[data-testid=approve-review]").exists()).toBe(true);

      summaryAnswer = SUMMARY_DATA;
      await wrapper.get("[data-testid=review-summary-retry]").trigger("click");
      await flushPromises();
      expect(wrapper.find("[data-testid=review-summary-error]").exists()).toBe(false);
      expect(wrapper.get("[data-testid=review-summary-average]").text()).toBe("Średnia ocena: 4,2");
    });

    it("is asked again after a decision, which changes the ratings", async () => {
      serve({ items: [review("r-1")], nextCursor: null });
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: {}, response: { ok: true, status: 200 } });

      await row().get("[data-testid=approve-review]").trigger("click");
      await flushPromises();

      expect(summaryRequests()).toBe(2);
    });
  });

  it("shows the product as a link, the author, the rating as text for the screen readers, the quoted text, the date and the status", async () => {
    serve({ items: [review("r-1"), review("r-2", { productName: null, rating: 1, body: null, status: "rejected" })], nextCursor: null });
    wrapper = await mountView("/reviews?status=all");

    expect(row(0).get("[data-testid=review-product]").text()).toBe("Kurtka puchowa");
    expect(row(0).get("[data-testid=review-product]").attributes("href")).toBe("/products/p-1");
    expect(row(0).find("[data-testid=review-product-placeholder]").exists()).toBe(true);
    expect(row(0).get("[data-testid=review-author]").text()).toBe("Jan K.");
    expect(row(0).text()).toContain("JK");
    expect(row(0).get("[data-testid=review-rating]").text()).toBe("Ocena: 4 z 5");
    expect(row(0).findAll("[data-testid=review-rating] svg.fill-current")).toHaveLength(4);
    expect(row(0).get("[data-testid=review-body]").text()).toBe("„Ciepła i lekka.”");
    expect(row(0).get("[data-testid=review-submitted-at]").text().replace(/\s+/g, " ")).toBe("12.11.2026 11:00");
    expect(row(0).get("[data-testid=review-status]").text()).toBe("Do moderacji");
    expect(row(1).get("[data-testid=review-product]").text()).toBe("Produkt usunięty");
    expect(row(1).get("[data-testid=review-product]").attributes("href")).toBeUndefined();
    expect(row(1).find("[data-testid=review-body]").exists()).toBe(false);
    expect(row(1).get("[data-testid=review-status]").text()).toBe("Odrzucona");
  });

  it("shows the thumbnail of the product from its signed variants", async () => {
    const productImage = {
      alt: "Kurtka na wieszaku",
      size: "thumbnail",
      aspectRatio: "1:1",
      variants: { avif: [{ width: 96, url: "https://img/a96" }], webp: [{ width: 96, url: "https://img/w96" }, { width: 192, url: "https://img/w192" }] },
    };
    serve({ items: [review("r-1", { productImage })], nextCursor: null });
    wrapper = await mountView();

    const image = row().get("[data-testid=review-product-image]");
    expect(image.attributes("src")).toBe("https://img/w96");
    expect(image.attributes("srcset")).toBe("https://img/w96 96w, https://img/w192 192w");
    // The name of the product stands next to it: the thumbnail is decoration.
    expect(image.attributes("alt")).toBe("");
  });

  it("offers only the decisions that change the review", async () => {
    serve({ items: [review("r-1"), review("r-2", { status: "approved" }), review("r-3", { status: "rejected" })], nextCursor: null });
    wrapper = await mountView("/reviews?status=all");

    const actions = (index: number) => row(index).findAll("[data-testid=approve-review], [data-testid=reject-review]").map((button) => button.attributes("aria-label"));
    expect(actions(0)).toEqual(["Opublikuj: opinia o Kurtka puchowa, Jan K.", "Odrzuć: opinia o Kurtka puchowa, Jan K."]);
    expect(actions(1)).toEqual(["Odrzuć: opinia o Kurtka puchowa, Jan K."]);
    expect(actions(2)).toEqual(["Opublikuj: opinia o Kurtka puchowa, Jan K."]);
  });

  it("takes the status and the page size from the address, „Wszystkie” leaving the status out", async () => {
    serve({ items: [review("r-1")], nextCursor: null });
    wrapper = await mountView("/reviews?status=all&perPage=10");

    expect(queries()).toEqual([{ perPage: 10 }]);
    expect(wrapper.get("[data-testid=status-filter]").text()).toBe("Wszystkie");
  });

  it("puts a status chosen in the menu in the address and asks again, and „Do moderacji” goes back to the queue", async () => {
    serve({ items: [review("r-1")], nextCursor: null });
    wrapper = await mountView();
    mocks.get.mockClear();

    await pickStatus(wrapper, "approved");
    expect(wrapper.router.currentRoute.value.query).toEqual({ status: "approved" });
    expect(queries()).toEqual([{ status: "approved" }]);
    expect(wrapper.get("[data-testid=status-filter]").text()).toBe("Opublikowane");

    await pickStatus(wrapper, "pending");
    expect(wrapper.router.currentRoute.value.fullPath).toBe("/reviews");
    expect(queries()[1]).toEqual({ status: "pending" });
  });

  it("says nothing waits for moderation, and that no review has another status", async () => {
    serve({ items: [], nextCursor: null });
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=empty]").text()).toBe("Nie ma opinii do moderacji.");
    wrapper.unmount();

    wrapper = await mountView("/reviews?status=rejected");
    expect(wrapper.get("[data-testid=empty]").text()).toContain("Brak wyników dla wybranych filtrów.");
  });

  it("shows the error with a retry, and tells a role without access that it has none", async () => {
    serve(500);
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=reviews-error]").text()).toContain("Nie udało się pobrać opinii (HTTP 500).");
    wrapper.unmount();

    serve(403);
    wrapper = await mountView();
    expect(wrapper.get("[data-testid=reviews-error]").text()).toBe("Nie masz dostępu do opinii.");
    expect(wrapper.find("[data-testid=retry]").exists()).toBe(false);
    expect(wrapper.find("[data-testid=csv-export-menu]").exists()).toBe(false);
    expect(wrapper.find("[data-testid=review-summary]").exists()).toBe(false);
  });

  describe("moderation on the list", () => {
    it("publishes with the version of the row and loads the list again: the row leaves the queue, a toast and the live region say so, the focus goes to the heading", async () => {
      serve({ items: [review("r-1", { version: 3 })], nextCursor: null });
      wrapper = await mountView();
      serve({ items: [], nextCursor: null });
      mocks.post.mockResolvedValue({ data: {}, response: { ok: true, status: 200 } });

      await row().get("[data-testid=approve-review]").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/reviews/{reviewId}/approval", { params: { path: { reviewId: "r-1" } }, body: { expectedVersion: 3 } });
      expect(queries()).toHaveLength(2);
      expect(wrapper.findAll("[data-testid=review-row]")).toHaveLength(0);
      expect(successToast).toHaveBeenCalledWith("Opinia opublikowana.");
      expect(wrapper.get("[data-testid=reviews-announcement]").text()).toBe("Opinia opublikowana.");
      expect(document.activeElement).toBe(wrapper.get("h1").element);
    });

    it("rejects: the button is gone with the decision, so the focus goes to the heading, never to the body", async () => {
      serve({ items: [review("r-1", { status: "approved" })], nextCursor: null });
      wrapper = await mountView("/reviews?status=all");
      serve({ items: [review("r-1", { status: "rejected", version: 2 })], nextCursor: null });
      mocks.post.mockResolvedValue({ data: {}, response: { ok: true, status: 200 } });

      await row().get("[data-testid=reject-review]").trigger("click");
      await flushPromises();

      expect(mocks.post.mock.calls[0]![0]).toBe("/api/v1/admin/reviews/{reviewId}/rejection");
      expect(successToast).toHaveBeenCalledWith("Opinia odrzucona.");
      expect(row().get("[data-testid=review-status]").text()).toBe("Odrzucona");
      expect(row().find("[data-testid=reject-review]").exists()).toBe(false);
      expect(document.activeElement).toBe(wrapper.get("h1").element);
    });

    it.each([
      [409, "Ta opinia zmieniła się w międzyczasie – lista została odświeżona."],
      [404, "Nie znaleźliśmy tej opinii – lista została odświeżona."],
    ])("after a %i loads the list again and says why, with the focus on the message", async (status, message) => {
      serve({ items: [review("r-1")], nextCursor: null });
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: undefined, error: {}, response: { ok: false, status } });

      await row().get("[data-testid=approve-review]").trigger("click");
      await flushPromises();

      expect(queries()).toHaveLength(2);
      expect(summaryRequests()).toBe(2);
      const conflict = wrapper.get("[data-testid=reviews-conflict]");
      expect(conflict.text()).toBe(message);
      expect(document.activeElement).toBe(conflict.element);
      expect(successToast).not.toHaveBeenCalled();
    });

    it("says another failure in a toast and the live region, without loading the list again", async () => {
      serve({ items: [review("r-1")], nextCursor: null });
      wrapper = await mountView();
      mocks.post.mockResolvedValue({ data: undefined, error: {}, response: { ok: false, status: 500 } });

      await row().get("[data-testid=reject-review]").trigger("click");
      await flushPromises();

      expect(queries()).toHaveLength(1);
      expect(errorToast).toHaveBeenCalledWith("Nie udało się zapisać decyzji (HTTP 500).");
      expect(wrapper.get("[data-testid=reviews-announcement]").text()).toBe("Nie udało się zapisać decyzji (HTTP 500).");
    });

    it("sends one decision at a time", async () => {
      serve({ items: [review("r-1"), review("r-2")], nextCursor: null });
      wrapper = await mountView();
      let answer: (value: unknown) => void = () => {};
      mocks.post.mockReturnValue(new Promise((resolve) => (answer = resolve)));

      await row(0).get("[data-testid=approve-review]").trigger("click");
      await row(1).get("[data-testid=approve-review]").trigger("click");
      answer({ data: {}, response: { ok: true, status: 200 } });
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledTimes(1);
    });
  });

  describe("„Eksportuj ▾” › „Eksportuj jako CSV”", () => {
    it.each([["admin"], ["marketing"]] as const)("starts for the %s an export with the status of the list, without the paging", async (role) => {
      serve({ items: [review("r-1")], nextCursor: null });
      mocks.post.mockResolvedValue({ data: { id: "e1", type: "reviews", status: "pending" }, response: { status: 202 } });
      wrapper = await mountView("/reviews?status=approved&perPage=50", [role]);

      await openExportMenuAndPickCsv(wrapper);

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "reviews", filters: { status: "approved" } } });
    });

    it("leaves out the status „Wszystkie”", async () => {
      serve({ items: [review("r-1")], nextCursor: null });
      mocks.post.mockResolvedValue({ data: { id: "e1", type: "reviews", status: "pending" }, response: { status: 202 } });
      wrapper = await mountView("/reviews?status=all");

      await openExportMenuAndPickCsv(wrapper);

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "reviews", filters: {} } });
    });
  });
});
