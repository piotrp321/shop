import { flushPromises, mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { createMemoryHistory, createRouter } from "vue-router";
import { Select } from "@/components/ui/select";
import { useAuthStore } from "@/stores/auth";
import OrdersView from "@/views/OrdersView.vue";
import { staffWith } from "./staffAccess";

const mocks = vi.hoisted(() => ({ get: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get }) }));

function queries(): Record<string, unknown>[] {
  return mocks.get.mock.calls.filter(([path]) => path === "/api/v1/admin/orders").map(([, options]) => (options as { params: { query: Record<string, unknown> } }).params.query);
}

async function mountView(path = "/orders") {
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/orders", name: "orders", component: empty },
      { path: "/orders/:orderId", name: "order-detail", component: empty },
      { path: "/return-requests", name: "return-requests", component: empty },
    ],
  });
  await router.push(path);
  const pinia = createPinia();
  setActivePinia(pinia);
  // The filter „Dostawa” needs its permission: with it, the selects keep the order the tests count on.
  useAuthStore().staff = staffWith(["admin"]);
  const wrapper = mount(OrdersView, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return Object.assign(wrapper, { router });
}

describe("OrdersView: the search by fragment and the range of days", () => {
  let wrapper: Awaited<ReturnType<typeof mountView>> | undefined;

  beforeEach(() => {
    mocks.get.mockReset();
    mocks.get.mockResolvedValue({ data: { items: [], nextCursor: null, total: { value: 0, capped: false } }, response: { status: 200 } });
    vi.stubGlobal("matchMedia", (query: string) => ({
      matches: query === "(min-width: 640px)",
      media: query,
      addEventListener: () => undefined,
      removeEventListener: () => undefined,
      addListener: () => undefined,
      removeListener: () => undefined,
    }));
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.unstubAllGlobals();
  });

  const from = () => wrapper!.get("[data-testid=range-from]");
  const to = () => wrapper!.get("[data-testid=range-to]");
  const value = (input: ReturnType<typeof from>) => (input.element as HTMLInputElement).value;
  // The selects of the toolbar: status, payment, delivery, the days, the sort and the page size.
  const daySelect = () => wrapper!.findAllComponents(Select)[3]!;
  const paymentSelect = () => wrapper!.findAllComponents(Select)[1]!;

  describe("the search field", () => {
    it("keeps the label and says what it takes: a number, an email or a fragment from 3 characters", async () => {
      wrapper = await mountView();

      const search = wrapper.get("[data-testid=search]");
      expect(search.attributes("aria-label")).toBe("Szukaj po numerze zamówienia lub e-mailu");
      // The rule is the accessible description of the field, not a permanent hint under it; the status region stays.
      const hint = wrapper.get("[data-testid=search-hint]");
      expect(hint.text()).toBe("");
      expect(hint.attributes("role")).toBe("status");
      const [rule, status] = search.attributes("aria-describedby")!.split(" ");
      expect(document.getElementById(rule!)?.textContent).toBe("Numer, e-mail albo fragment (od 3 znaków) numeru, e-maila lub nazwiska. Enter wyszukuje.");
      expect(status).toBe(hint.attributes("id"));
    });

    it("says a text of 1 or 2 characters is too short, asks nothing on Enter, and goes back to the hint with a longer one", async () => {
      wrapper = await mountView();
      const search = wrapper.get("[data-testid=search]");

      await search.setValue("ab");
      expect(wrapper.get("[data-testid=search-hint]").text()).toBe("Wpisz co najmniej 3 znaki, aby wyszukać.");
      await search.trigger("keydown.enter");
      await flushPromises();
      expect(queries()).toEqual([{}]);
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders");

      await search.setValue("abc");
      expect(wrapper.get("[data-testid=search-hint]").text()).toBe("");
      await search.trigger("keydown.enter");
      await flushPromises();
      expect(queries()).toEqual([{}, { q: "abc" }]);
    });
  });

  describe("the select „Data” and the days „Od” and „Do”", () => {
    afterEach(() => vi.useRealTimers());

    it("sets the days of a preset counted from today on the Polish clock, and drops them with „Wszystkie”", async () => {
      vi.useFakeTimers({ toFake: ["Date"] });
      vi.setSystemTime(new Date("2026-12-31T23:30:00Z"));
      wrapper = await mountView();
      expect(wrapper.get("[data-testid=day-filter]").text()).toBe("Data");
      expect(wrapper.find("[data-testid=custom-range]").exists()).toBe(false);

      for (const [preset, days, text] of [
        ["today", { placedFrom: "2027-01-01", placedTo: "2027-01-01" }, "Dziś"],
        ["7d", { placedFrom: "2026-12-26", placedTo: "2027-01-01" }, "Ostatnie 7 dni"],
        ["30d", { placedFrom: "2026-12-03", placedTo: "2027-01-01" }, "Ostatnie 30 dni"],
        ["year", { placedFrom: "2027-01-01", placedTo: "2027-01-01" }, "Dziś"],
      ] as const) {
        daySelect().vm.$emit("update:modelValue", preset);
        await flushPromises();
        expect(queries().at(-1)).toEqual(days);
        expect(wrapper.get("[data-testid=day-filter]").text()).toBe(text);
      }

      daySelect().vm.$emit("update:modelValue", "all");
      await flushPromises();
      expect(queries().at(-1)).toEqual({});
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders");
    });

    it("says „Własny zakres” after midnight for the days of „Dziś”, which stay in the address", async () => {
      vi.useFakeTimers({ toFake: ["Date", "setInterval", "clearInterval"] });
      vi.setSystemTime(new Date("2026-12-31T22:58:30Z"));
      wrapper = await mountView();
      daySelect().vm.$emit("update:modelValue", "today");
      await flushPromises();
      expect(wrapper.get("[data-testid=day-filter]").text()).toBe("Dziś");

      vi.advanceTimersByTime(2 * 60_000);
      await flushPromises();

      expect(queries().at(-1)).toEqual({ placedFrom: "2026-12-31", placedTo: "2026-12-31" });
      expect(wrapper.get("[data-testid=day-filter]").text()).toBe("Własny zakres");
    });

    it("closes an empty „Własny zakres” when the address changes from outside to one without days", async () => {
      wrapper = await mountView();
      daySelect().vm.$emit("update:modelValue", "custom");
      await flushPromises();
      expect(wrapper.find("[data-testid=custom-range]").exists()).toBe(true);

      await wrapper.router.push("/orders?status=paid");
      await flushPromises();

      expect(wrapper.find("[data-testid=custom-range]").exists()).toBe(false);
    });

    it("shows two date fields with their labels, in a group with a name, for „Własny zakres”", async () => {
      wrapper = await mountView();

      daySelect().vm.$emit("update:modelValue", "custom");
      await flushPromises();

      const group = wrapper.get("[data-testid=custom-range]");
      expect(group.element.tagName).toBe("FIELDSET");
      expect(group.get("legend").text()).toBe("Własny zakres dat zamówienia");
      for (const [input, label] of [
        [from(), "Od"],
        [to(), "Do"],
      ] as const) {
        expect(input.attributes("type")).toBe("date");
        expect(group.get(`label[for="${input.attributes("id")}"]`).text()).toBe(label);
        expect(input.attributes("tabindex")).toBeUndefined();
      }
      expect(queries()).toEqual([{}]);
    });

    it("puts the days of the address into the fields and asks with them", async () => {
      wrapper = await mountView("/orders?placedFrom=2026-11-01&placedTo=2026-11-30");

      expect(value(from())).toBe("2026-11-01");
      expect(value(to())).toBe("2026-11-30");
      expect(queries()).toEqual([{ placedFrom: "2026-11-01", placedTo: "2026-11-30" }]);
      expect(wrapper.find("[data-testid=clear-filters]").exists()).toBe(true);
    });

    it("writes a chosen day to the address and asks from the first page, both ways", async () => {
      wrapper = await mountView();
      daySelect().vm.$emit("update:modelValue", "custom");
      await flushPromises();

      await from().setValue("2026-11-05");
      await flushPromises();
      await to().setValue("2026-11-20");
      await flushPromises();

      expect(queries()).toEqual([{}, { placedFrom: "2026-11-05" }, { placedFrom: "2026-11-05", placedTo: "2026-11-20" }]);
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders?placedFrom=2026-11-05&placedTo=2026-11-20");

      await wrapper.router.push("/orders?placedTo=2026-12-24");
      await flushPromises();
      expect(value(from())).toBe("");
      expect(value(to())).toBe("2026-12-24");
      expect(queries().at(-1)).toEqual({ placedTo: "2026-12-24" });
    });

    it("clears a day with the field, and „Wyczyść filtry” clears both and puts the focus into the search", async () => {
      wrapper = await mountView("/orders?placedFrom=2026-11-01&placedTo=2026-11-30");

      await from().setValue("");
      await flushPromises();
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders?placedTo=2026-11-30");

      await wrapper.get("[data-testid=clear-filters]").trigger("click");
      await flushPromises();
      expect(wrapper.find("[data-testid=custom-range]").exists()).toBe(false);
      expect(wrapper.get("[data-testid=day-filter]").text()).toBe("Data");
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders");
      expect(document.activeElement).toBe(wrapper.get("[data-testid=search]").element);
    });

    it("limits one field by the other, and tells an end before the start instead of asking", async () => {
      wrapper = await mountView("/orders?placedFrom=2026-11-10");
      expect(to().attributes("min")).toBe("2026-11-10");

      await to().setValue("2026-11-01");
      await flushPromises();

      expect(queries()).toEqual([{ placedFrom: "2026-11-10" }]);
      const error = wrapper.get("[data-testid=range-error]");
      expect(error.text()).toBe("Data „Do” nie może być wcześniejsza niż data „Od”.");
      expect(error.attributes("role")).toBe("alert");
      expect(to().attributes("aria-invalid")).toBe("true");
      expect(to().attributes("aria-describedby")).toContain(error.attributes("id"));

      await to().setValue("2026-11-12");
      await flushPromises();
      expect(wrapper.find("[data-testid=range-error]").exists()).toBe(false);
      expect(to().attributes("aria-invalid")).toBeUndefined();
      expect(queries().at(-1)).toEqual({ placedFrom: "2026-11-10", placedTo: "2026-11-12" });
      expect(from().attributes("max")).toBe("2026-11-12");
    });

    it("tells an end before the applied start also while a year is being typed in the start, and bounds the fields to the years the API takes", async () => {
      wrapper = await mountView("/orders?placedFrom=2026-11-01");
      expect(from().attributes("min")).toBe("2000-01-01");
      expect(to().attributes("max")).toBe("2999-12-31");

      await from().setValue("0202-11-05");
      await to().setValue("2026-10-15");
      await flushPromises();

      expect(queries()).toEqual([{ placedFrom: "2026-11-01" }]);
      expect(wrapper.get("[data-testid=range-error]").text()).toBe("Data „Do” nie może być wcześniejsza niż data „Od”.");
      expect(to().attributes("aria-invalid")).toBe("true");
      expect(to().attributes("min")).toBe("2026-11-01");
    });

    it("disables „Data” for the refunds to do and says why, and drops the days the address had with them", async () => {
      wrapper = await mountView("/orders?refund=pending&placedFrom=2026-11-01");

      expect(queries()).toEqual([{ refund: "pending" }]);
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders?refund=pending");
      expect(wrapper.get("[data-testid=day-filter]").attributes("disabled")).toBeDefined();
      expect(wrapper.get("[data-testid=day-filter]").text()).toBe("Data");
      expect(wrapper.find("[data-testid=custom-range]").exists()).toBe(false);
      const reason = wrapper.get("[data-testid=range-hint]");
      expect(reason.text()).toBe("Zwroty pieniędzy nie łączą się z zakresem dat.");
      expect(reason.attributes("role")).toBe("status");
      expect(wrapper.get("[data-testid=day-filter]").attributes("aria-describedby")).toContain(reason.attributes("id"));

      paymentSelect().vm.$emit("update:modelValue", "all");
      await flushPromises();
      expect(wrapper.get("[data-testid=day-filter]").attributes("disabled")).toBeUndefined();
      expect(wrapper.find("[data-testid=range-hint]").text()).toBe("");
      expect(queries().at(-1)).toEqual({});
    });

    it("drops „Ostatnie 7 dni” when the refunds to do are chosen: the select, the address and the request show no days", async () => {
      wrapper = await mountView();
      daySelect().vm.$emit("update:modelValue", "7d");
      await flushPromises();
      expect(wrapper.get("[data-testid=day-filter]").text()).toBe("Ostatnie 7 dni");

      paymentSelect().vm.$emit("update:modelValue", "refund:pending");
      await flushPromises();

      expect(wrapper.get("[data-testid=day-filter]").text()).toBe("Data");
      expect(wrapper.router.currentRoute.value.fullPath).toBe("/orders?refund=pending");
      expect(queries().at(-1)).toEqual({ refund: "pending" });
    });

    it("says why the amount cannot be sorted while a range is applied", async () => {
      wrapper = await mountView("/orders?placedTo=2026-11-30");

      expect(wrapper.get("[data-testid=sort-hint]").text()).toBe("Kwoty nie da się sortować przy zakresie dat.");
    });
  });
});
