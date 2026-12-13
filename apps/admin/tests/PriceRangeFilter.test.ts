import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import PriceRangeFilter from "@/products/PriceRangeFilter.vue";
import { groszeText, parsePriceRange } from "@/products/priceRange";

describe("the price range", () => {
  it("turns the złoty of the fields into grosze on the digits of the text, and an empty field into an open end", () => {
    expect(parsePriceRange("199,99", "1 250")).toEqual({ ok: true, range: { min: 19999, max: 125000 } });
    expect(parsePriceRange("", "10.5")).toEqual({ ok: true, range: { min: null, max: 1050 } });
    expect(parsePriceRange("", "")).toEqual({ ok: true, range: { min: null, max: null } });
    expect(groszeText(19999)).toBe("199,99");
    expect(groszeText(125000)).toBe("1250");
  });

  it("refuses „od” above „do” and a text that is not an amount", () => {
    expect(parsePriceRange("50", "49,99")).toMatchObject({ ok: false });
    expect(parsePriceRange("50", "50")).toMatchObject({ ok: true });
    expect(parsePriceRange("abc", "")).toMatchObject({ ok: false });
  });
});

describe("PriceRangeFilter", () => {
  it("emits the range in grosze on „Zastosuj” and says why it does not when „od” is above „do”", async () => {
    const wrapper = mount(PriceRangeFilter, { props: { min: null, max: null, inline: true } });

    await wrapper.get("[data-testid=price-from]").setValue("100");
    await wrapper.get("[data-testid=price-to]").setValue("20,5");
    await wrapper.get("form").trigger("submit");
    expect(wrapper.emitted("apply")).toBeUndefined();
    expect(wrapper.get("[data-testid=price-error]").text()).toContain("nie może być wyższa");

    await wrapper.get("[data-testid=price-to]").setValue("250,50");
    await wrapper.get("form").trigger("submit");
    expect(wrapper.emitted("apply")).toEqual([[{ min: 10000, max: 25050 }]]);
    expect(wrapper.find("[data-testid=price-error]").exists()).toBe(false);
  });

  it("shows the range of the address in the fields and clears it with „Wyczyść”", async () => {
    const wrapper = mount(PriceRangeFilter, { props: { min: 1500, max: 99900, inline: true } });

    expect((wrapper.get("[data-testid=price-from]").element as HTMLInputElement).value).toBe("15");
    expect((wrapper.get("[data-testid=price-to]").element as HTMLInputElement).value).toBe("999");

    await wrapper.get("[data-testid=price-clear]").trigger("click");
    expect(wrapper.emitted("apply")).toEqual([[{ min: null, max: null }]]);
  });
});
