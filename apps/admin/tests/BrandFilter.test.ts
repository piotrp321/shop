import { mount } from "@vue/test-utils";
import { afterEach, describe, expect, it } from "vitest";
import { nextTick } from "vue";
import BrandFields from "@/products/BrandFields.vue";
import BrandFilter from "@/products/BrandFilter.vue";

afterEach(() => {
  document.body.innerHTML = "";
});

describe("BrandFilter", () => {
  it.each([
    [1, "A"],
    [2, "2 marki"],
    [4, "4 marki"],
    [5, "5 marek"],
    [12, "12 marek"],
    [14, "14 marek"],
    [22, "22 marki"],
  ])("names %i brands in Polish", (count, text) => {
    const brands = Array.from({ length: count }, (_, index) => (index === 0 ? "A" : `M${index}`));
    const wrapper = mount(BrandFilter, { props: { brands } });

    expect(wrapper.get("[data-testid=brand-filter]").text()).toContain(text);
  });
});

describe("BrandFields", () => {
  it("moves the focus to the next × after a removal, and to the field after the last one", async () => {
    const wrapper = mount(BrandFields, {
      props: { brands: ["A", "B"], onChange: (brands: string[]) => wrapper.setProps({ brands }) },
      attachTo: document.body,
    });

    await wrapper.get("button[aria-label='Usuń markę A']").trigger("click");
    await nextTick();
    expect(document.activeElement?.getAttribute("aria-label")).toBe("Usuń markę B");

    await wrapper.get("button[aria-label='Usuń markę B']").trigger("click");
    await nextTick();
    expect(document.activeElement).toBe(wrapper.get("[data-testid=brand-input]").element);
    wrapper.unmount();
  });
});
