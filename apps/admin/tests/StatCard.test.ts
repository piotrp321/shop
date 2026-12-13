import { mount } from "@vue/test-utils";
import { Package } from "lucide-vue-next";
import { describe, expect, it } from "vitest";
import StatCard from "@/components/StatCard.vue";

const props = { title: "Produkty", icon: Package, tone: "blue" as const };

describe("StatCard", () => {
  it("renders nothing without a value: a count the role does not get has no card", () => {
    const wrapper = mount(StatCard, { props: { ...props, value: null, footer: { label: "Kategorie", value: "3" } } });

    expect(wrapper.find("[data-testid=stat-card]").exists()).toBe(false);
    expect(wrapper.text()).toBe("");
  });

  it("shows the title, the value with its caption and the footer line", () => {
    const wrapper = mount(StatCard, { props: { ...props, value: "≈ 191", caption: "szacunek", hint: "Szacunek", footer: { label: "Kategorie", value: "36" } } });

    expect(wrapper.get("h2").text()).toBe("Produkty");
    expect(wrapper.get("[data-testid=stat-value]").text()).toBe("≈ 191");
    expect(wrapper.get("[data-testid=stat-value]").attributes("title")).toBe("Szacunek");
    expect(wrapper.get("[data-testid=stat-caption]").text()).toBe("szacunek");
    expect(wrapper.get("[data-testid=stat-footer]").text()).toBe("Kategorie36");
  });
});
