import { flushPromises, mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { toast } from "vue-sonner";
import type { components } from "@/api/schema";
import { Select } from "@/components/ui/select";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import ReviewsView from "@/views/ReviewsView.vue";
import type { WithOptionalTotal } from "./listPage";

type ReviewList = WithOptionalTotal<components["schemas"]["BackofficeReviewList"]>;
type Review = components["schemas"]["BackofficeReview"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }) }));

const LIST = "/api/v1/admin/reviews";

function review(id: string, overrides: Partial<Review> = {}): Review {
  return {
    id,
    version: 1,
    productId: "p-1",
    productName: "Kurtka puchowa",
    authorName: "Jan K.",
    rating: 4,
    body: "Ciepła i lekka.",
    status: "pending",
    submittedAt: "2026-11-12T10:00:00+00:00",
    ...overrides,
  };
}

function serve(answer: ReviewList | number) {
  mocks.get.mockImplementation(async () => (typeof answer === "number" ? { data: undefined, response: { status: answer } } : { data: answer, response: { status: 200 } }));
}

function queries(): Record<string, unknown>[] {
  return mocks.get.mock.calls.map(([, options]) => (options as { params: { query: Record<string, unknown> } }).params.query);
}

async function mountView(path = "/reviews", roles: StaffMe["roles"] = ["admin"]) {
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
  useAuthStore().staff = { id: "u1", username: "anna", roles };
  const wrapper = mount(ReviewsView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

describe("ReviewsView", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;
  let successToast: MockInstance<typeof toast.success>;
  let errorToast: MockInstance<typeof toast.error>;

  beforeEach(() => {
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

  it("opens on the reviews to moderate under the H1 „Opinie” with the filter „Status: Do moderacji”", async () => {
    serve({ items: [review("r-1")], nextCursor: null });
    wrapper = await mountView();

    expect(mocks.get.mock.calls[0]![0]).toBe(LIST);
    expect(queries()).toEqual([{ status: "pending" }]);
    expect(wrapper.get("h1").text()).toBe("Opinie");
    expect(wrapper.get("nav[aria-label=Okruszki]").text()).toMatch(/^Pulpit.*Katalog.*Opinie$/);
    expect(wrapper.get("[data-testid=status-filter]").text()).toBe("Status: Do moderacji");
  });

  it("shows the product as a link, the author, the rating as text for the screen readers, the quoted text, the date and the status", async () => {
    serve({ items: [review("r-1"), review("r-2", { productName: null, rating: 1, body: null, status: "rejected" })], nextCursor: null });
    wrapper = await mountView("/reviews?status=all");

    expect(row(0).get("[data-testid=review-product]").text()).toBe("Kurtka puchowa");
    expect(row(0).get("[data-testid=review-product]").attributes("href")).toBe("/products/p-1");
    expect(row(0).get("[data-testid=review-author]").text()).toBe("Jan K.");
    expect(row(0).get("[data-testid=review-rating]").text()).toBe("Ocena: 4 z 5");
    expect(row(0).findAll("[data-testid=review-rating] svg.fill-current")).toHaveLength(4);
    expect(row(0).get("[data-testid=review-body]").text()).toBe("„Ciepła i lekka.”");
    expect(row(0).get("[data-testid=review-submitted-at]").text()).toBe("12.11.2026, 11:00:00");
    expect(row(0).get("[data-testid=review-status]").text()).toBe("Do moderacji");
    expect(row(1).get("[data-testid=review-product]").text()).toBe("Produkt usunięty");
    expect(row(1).get("[data-testid=review-product]").attributes("href")).toBeUndefined();
    expect(row(1).find("[data-testid=review-body]").exists()).toBe(false);
    expect(row(1).get("[data-testid=review-status]").text()).toBe("Odrzucona");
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
    expect(wrapper.get("[data-testid=status-filter]").text()).toBe("Status: Wszystkie");
  });

  it("puts a chosen status in the address and asks again, and „Wyczyść filtry” goes back to the queue", async () => {
    serve({ items: [review("r-1")], nextCursor: null });
    wrapper = await mountView();
    mocks.get.mockClear();

    wrapper.findComponent(Select).vm.$emit("update:modelValue", "approved");
    await flushPromises();
    expect(wrapper.router.currentRoute.value.query).toEqual({ status: "approved" });
    expect(queries()).toEqual([{ status: "approved" }]);

    await wrapper.get("[data-testid=clear-filters]").trigger("click");
    await flushPromises();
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
    expect(wrapper.find("[data-testid=csv-export]").exists()).toBe(false);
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

  describe("„Eksportuj CSV”", () => {
    it.each([["admin"], ["marketing"]] as const)("starts for the %s an export with the status of the list, without the paging", async (role) => {
      serve({ items: [review("r-1")], nextCursor: null });
      mocks.post.mockResolvedValue({ data: { id: "e1", type: "reviews", status: "pending" }, response: { status: 202 } });
      wrapper = await mountView("/reviews?status=approved&perPage=50", [role]);

      await wrapper.get("[data-testid=csv-export]").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "reviews", filters: { status: "approved" } } });
    });

    it("leaves out the status „Wszystkie”", async () => {
      serve({ items: [review("r-1")], nextCursor: null });
      mocks.post.mockResolvedValue({ data: { id: "e1", type: "reviews", status: "pending" }, response: { status: 202 } });
      wrapper = await mountView("/reviews?status=all");

      await wrapper.get("[data-testid=csv-export]").trigger("click");
      await flushPromises();

      expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/exports", { body: { type: "reviews", filters: {} } });
    });
  });
});
