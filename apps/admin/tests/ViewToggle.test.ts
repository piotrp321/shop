import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import ViewToggle from "@/components/list/ViewToggle.vue";

describe("ViewToggle", () => {
  it("marks the active view with aria-pressed and emits the other one when it is pressed", async () => {
    const wrapper = mount(ViewToggle, { props: { view: "list" } });

    expect(wrapper.get("[data-testid=view-list]").attributes("aria-pressed")).toBe("true");
    expect(wrapper.get("[data-testid=view-grid]").attributes("aria-pressed")).toBe("false");
    expect(wrapper.get("[data-testid=view-grid]").attributes("aria-label")).toBe("Siatka");

    await wrapper.get("[data-testid=view-grid]").trigger("click");
    expect(wrapper.emitted("update:view")).toEqual([["grid"]]);
  });
});
