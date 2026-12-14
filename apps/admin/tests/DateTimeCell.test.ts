import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import DateTimeCell from "@/components/list/DateTimeCell.vue";

describe("DateTimeCell", () => {
  it("shows the day and, under it, the time in Polish time, across midnight", () => {
    const wrapper = mount(DateTimeCell, { props: { moment: "2026-12-31T23:30:00Z", testid: "placed-at" } });

    const time = wrapper.get("[data-testid=placed-at]");
    expect(time.attributes("datetime")).toBe("2026-12-31T23:30:00Z");
    expect(time.get("span").text()).toBe("01.01.2027");
    expect(time.get("small").text()).toBe("00:30");
  });
});
