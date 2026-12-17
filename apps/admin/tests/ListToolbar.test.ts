import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { afterEach, describe, expect, it } from "vitest";
import { h } from "vue";
import ListToolbar from "@/components/list/ListToolbar.vue";
import { Select } from "@/components/ui/select";

let wrapper: VueWrapper | undefined;

afterEach(() => {
  wrapper?.unmount();
  wrapper = undefined;
  document.body.innerHTML = "";
});

function mountToolbar(props: Record<string, unknown> = {}) {
  wrapper = mount(ListToolbar, {
    props: { search: "", searchLabel: "Szukaj po nazwie produktu", filtered: false, perPage: 25, ...props },
    slots: {
      filters: () => h("div", { "data-testid": "filters" }, "filtry"),
      actions: () => h("a", { "data-testid": "add-product" }, "Dodaj produkt"),
    },
    attachTo: document.body,
  });
  return wrapper;
}

describe("ListToolbar", () => {
  it("has a search field with an accessible name, a placeholder and the length limit", () => {
    const toolbar = mountToolbar({ searchPlaceholder: "Szukaj po nazwie", searchMax: 100 });

    const field = toolbar.get<HTMLInputElement>("[data-testid=search]");
    expect(field.attributes("type")).toBe("search");
    expect(field.attributes("aria-label")).toBe("Szukaj po nazwie produktu");
    expect(field.attributes("placeholder")).toBe("Szukaj po nazwie");
    expect(field.attributes("maxlength")).toBe("100");
  });

  it("disables the search field when the list says so, and keeps its hint as the description of the field", () => {
    const toolbar = mountToolbar({ searchDisabled: true, searchHint: "Filtr poziomu nie łączy się z wyszukiwaniem." });

    const field = toolbar.get<HTMLInputElement>("[data-testid=search]");
    expect(field.element.disabled).toBe(true);
    expect(toolbar.get("[data-testid=search-hint]").attributes("id")).toBe(field.attributes("aria-describedby"));
    expect(toolbar.get("[data-testid=search-hint]").text()).toBe("Filtr poziomu nie łączy się z wyszukiwaniem.");
  });

  it("adds the id of another text to the description of the search field", () => {
    const toolbar = mountToolbar({ searchDescribedBy: "other-text" });

    const hintId = toolbar.get("[data-testid=search-hint]").attributes("id");
    expect(toolbar.get("[data-testid=search]").attributes("aria-describedby")).toBe(`${hintId} other-text`);
  });

  it("says under the field that Enter searches when the list searches on Enter, until another hint shows", async () => {
    const toolbar = mountToolbar({ searchOnEnter: true });
    expect(toolbar.get("[data-testid=search-on-enter]").text()).toBe("Enter wyszukuje.");

    await toolbar.setProps({ searchHint: "Wpisz co najmniej 3 znaki." });
    expect(toolbar.find("[data-testid=search-on-enter]").exists()).toBe(false);
  });

  it("has an enabled search field by default", () => {
    expect(mountToolbar().get<HTMLInputElement>("[data-testid=search]").element.disabled).toBe(false);
  });

  it("reports what is typed", async () => {
    const toolbar = mountToolbar();

    await toolbar.get("[data-testid=search]").setValue("buty");

    expect(toolbar.emitted("update:search")).toEqual([["buty"]]);
  });

  it("has no search field for a list that cannot be searched", () => {
    const toolbar = mountToolbar({ search: undefined });

    expect(toolbar.find("[data-testid=search]").exists()).toBe(false);
  });

  it("shows the hint under the search, in a status region tied to the field", () => {
    const toolbar = mountToolbar({ searchHint: "Wpisz co najmniej 2 znaki, aby wyszukać." });

    const hint = toolbar.get("[data-testid=search-hint]");
    expect(hint.text()).toBe("Wpisz co najmniej 2 znaki, aby wyszukać.");
    expect(hint.attributes("role")).toBe("status");
    expect(toolbar.get("[data-testid=search]").attributes("aria-describedby")).toBe(hint.attributes("id"));
  });

  it("shows no hint text when there is none, but keeps the region", () => {
    const toolbar = mountToolbar({ searchHint: null });

    expect(toolbar.get("[data-testid=search-hint]").text()).toBe("");
  });

  it("shows the filters and the main action of the list", () => {
    const toolbar = mountToolbar();

    expect(toolbar.find("[data-testid=filters]").exists()).toBe(true);
    expect(toolbar.find("[data-testid=add-product]").exists()).toBe(true);
  });

  it("shows „Wyczyść filtry” only when a filter or a search is set", async () => {
    const toolbar = mountToolbar({ filtered: false });
    expect(toolbar.find("[data-testid=clear-filters]").exists()).toBe(false);

    await toolbar.setProps({ filtered: true });
    const clear = toolbar.get("[data-testid=clear-filters]");
    expect(clear.text()).toBe("Wyczyść filtry");

    await clear.trigger("click");
    expect(toolbar.emitted("clear")).toHaveLength(1);
  });

  it("offers 10, 25 and 50 rows with a label, and reports the choice as a number", async () => {
    const toolbar = mountToolbar({ perPage: 25 });

    const trigger = document.body.querySelector<HTMLButtonElement>("[data-testid=per-page]")!;
    expect(trigger.getAttribute("role")).toBe("combobox");
    expect(trigger.labels?.[0]?.textContent?.trim()).toBe("Wierszy na stronie");
    expect(trigger.textContent).toContain("25");

    toolbar.getComponent(Select).vm.$emit("update:modelValue", "10");
    await flushPromises();
    expect(toolbar.emitted("update:perPage")).toEqual([[10]]);
  });

  describe("the sort", () => {
    const options = [
      { value: "name", label: "Nazwa A–Z" },
      { value: "-updatedAt", label: "Ostatnio zmienione" },
    ];
    const sortTrigger = () => document.body.querySelector<HTMLButtonElement>("[data-testid=sort]");
    const open = async () => {
      sortTrigger()!.dispatchEvent(new PointerEvent("pointerdown", { bubbles: true, cancelable: true, button: 0, ctrlKey: false }));
      await flushPromises();
    };

    it("has no sort for a list that cannot be sorted", () => {
      mountToolbar();

      expect(sortTrigger()).toBeNull();
      expect(document.body.querySelector("[data-testid=sort-hint]")).toBeNull();
    });

    it("offers the orders of the list with a label, shows the one in use and reports the choice", async () => {
      const toolbar = mountToolbar({ sortOptions: options, sort: "-updatedAt" });

      expect(sortTrigger()!.getAttribute("role")).toBe("combobox");
      expect(sortTrigger()!.labels?.[0]?.textContent?.trim()).toBe("Sortuj");
      expect(sortTrigger()!.textContent).toContain("Ostatnio zmienione");
      await open();
      expect([...document.body.querySelectorAll("[role=option]")].map((option) => option.textContent?.trim())).toEqual(["Nazwa A–Z", "Ostatnio zmienione"]);

      toolbar.findAllComponents(Select)[0]!.vm.$emit("update:modelValue", "name");
      await flushPromises();
      expect(toolbar.emitted("update:sort")).toEqual([["name"]]);
    });

    it("shows the placeholder while the list is in an order of its own", () => {
      mountToolbar({ sortOptions: options, sort: null, sortPlaceholder: "Termin zwrotu" });

      expect(sortTrigger()!.textContent).toContain("Termin zwrotu");
    });

    it("disables an option the filters do not allow, with its reason on it and in a status text that describes the field", async () => {
      mountToolbar({
        sortOptions: [options[0], { value: "total", label: "Najniższa kwota", disabledReason: "Kwoty nie da się sortować przy wyszukiwaniu." }],
        sort: "name",
      });

      const hint = document.body.querySelector("[data-testid=sort-hint]")!;
      expect(hint.getAttribute("role")).toBe("status");
      expect(hint.textContent?.trim()).toBe("Kwoty nie da się sortować przy wyszukiwaniu.");
      expect(sortTrigger()!.getAttribute("aria-describedby")).toBe(hint.id);
      await open();
      const [allowed, refused] = [...document.body.querySelectorAll<HTMLElement>("[role=option]")];
      expect(allowed!.getAttribute("aria-disabled")).not.toBe("true");
      expect(refused!.getAttribute("aria-disabled")).toBe("true");
      expect(refused!.textContent).toContain("Kwoty nie da się sortować przy wyszukiwaniu.");
    });

    it("keeps the status text empty when every option can be chosen", () => {
      mountToolbar({ sortOptions: options, sort: "name" });

      expect(document.body.querySelector("[data-testid=sort-hint]")!.textContent?.trim()).toBe("");
    });
  });

  it("moves the focus to the search field on request", async () => {
    const toolbar = mountToolbar();

    (toolbar.vm as unknown as { focusSearch: () => void }).focusSearch();

    expect(document.activeElement).toBe(toolbar.get("[data-testid=search]").element);
  });

  it("reports Enter in the search field as a submit, for a list that searches on Enter", async () => {
    const toolbar = mountToolbar();

    await toolbar.get("[data-testid=search]").trigger("keydown.enter");

    expect(toolbar.emitted("submit")).toHaveLength(1);
  });

  it.each(["default", "paces"])("folds the filters, the order and the page size under „Filtry” below 640 px (%s)", async (variant) => {
    const toolbar = mountToolbar({ variant, filterCount: 2, sortOptions: [{ value: "-a", label: "Najnowsze" }], sort: "-a" });
    const toggle = toolbar.get("[data-testid=filters-toggle]");
    const folded = () => (toggle.attributes("aria-controls") ?? "").split(" ").map((id) => document.getElementById(id));

    expect(toggle.classes()).toContain("sm:hidden");
    expect(toggle.attributes("aria-expanded")).toBe("false");
    expect(toolbar.get("[data-testid=filters-count]").text()).toBe("2");
    expect(folded().every((region) => region?.classList.contains("max-sm:hidden"))).toBe(true);
    expect(folded().some((region) => region?.contains(toolbar.get("[data-testid=filters]").element))).toBe(true);
    expect(folded().some((region) => region?.contains(toolbar.get("[data-testid=per-page]").element))).toBe(true);
    expect(folded().some((region) => region?.contains(toolbar.get("[data-testid=add-product]").element))).toBe(false);

    await toggle.trigger("click");

    expect(toggle.attributes("aria-expanded")).toBe("true");
    expect(folded().some((region) => region?.classList.contains("max-sm:hidden"))).toBe(false);
  });

  it("shows no count on „Filtry” without set filters", () => {
    expect(mountToolbar({ filterCount: 0 }).find("[data-testid=filters-count]").exists()).toBe(false);
  });
});
