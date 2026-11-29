import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import DegradedNotice, { DEGRADED_MESSAGE } from "@/components/list/DegradedNotice.vue";

describe("DegradedNotice", () => {
  it("is a polite live region that is in the page before it has anything to say", () => {
    const wrapper = mount(DegradedNotice, { props: { degraded: false } });

    const region = wrapper.get("[data-testid=degraded-notice]");
    expect(region.attributes("role")).toBe("status");
    expect(region.attributes("aria-live")).toBe("polite");
    expect(region.text()).toBe("");
  });

  it("says in Polish that the list comes from the database when the API says it degraded", async () => {
    const wrapper = mount(DegradedNotice, { props: { degraded: false } });

    await wrapper.setProps({ degraded: true });

    const region = wrapper.get("[data-testid=degraded-notice]");
    expect(region.text()).toBe(DEGRADED_MESSAGE);
    expect(DEGRADED_MESSAGE).toMatch(/Wyszukiwarka.*niedostępna/);
    // A page read from the database holds every write (spec admin-queries, D12): the note never says it may be stale.
    expect(DEGRADED_MESSAGE).not.toMatch(/zmian sprzed chwili/);
  });

  it("is the same element before and after, so that a screen reader announces the change", async () => {
    const wrapper = mount(DegradedNotice, { props: { degraded: false } });
    const before = wrapper.get("[data-testid=degraded-notice]").element;

    await wrapper.setProps({ degraded: true });
    expect(wrapper.get("[data-testid=degraded-notice]").element).toBe(before);

    await wrapper.setProps({ degraded: false });
    expect(wrapper.get("[data-testid=degraded-notice]").element).toBe(before);
    expect(before.textContent?.trim()).toBe("");
  });
});
