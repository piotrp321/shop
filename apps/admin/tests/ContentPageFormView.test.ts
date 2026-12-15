import { flushPromises } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { components } from "@/api/schema";
import ContentPageFormView from "@/views/ContentPageFormView.vue";
import { conflict, mountContent, violations } from "./contentSupport";

type Page = components["schemas"]["InfoPageResponse"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn() }));
vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, PUT: mocks.put }) }));

function page(overrides: Partial<Page> = {}): Page {
  return {
    slug: "kontakt",
    title: "Kontakt",
    lead: "Napisz do nas.",
    sections: [
      { heading: "Adres", body: "ul. Testowa 1\n\nWarszawa" },
      { heading: "E-mail", body: "demo@example.com" },
    ],
    updatedAt: "2026-12-11T12:00:00Z",
    version: 2,
    ...overrides,
  };
}

describe("ContentPageFormView", () => {
  let mounted: Awaited<ReturnType<typeof mountContent>> | undefined;

  beforeEach(() => {
    mocks.get.mockReset();
    mocks.put.mockReset();
    mocks.get.mockResolvedValue({ data: page(), response: { status: 200 } });
  });

  afterEach(() => {
    mounted?.wrapper.unmount();
    mounted = undefined;
    document.body.innerHTML = "";
  });

  async function open() {
    mounted = await mountContent(ContentPageFormView, "/content/pages/kontakt", "/content/pages/:slug", "content-page");
    return mounted.wrapper;
  }
  type Wrapper = Awaited<ReturnType<typeof open>>;
  const headings = (wrapper: Wrapper) => wrapper.findAll("[data-testid=section-heading]").map((field) => (field.element as HTMLInputElement).value);
  const click = async (wrapper: Wrapper, testid: string, index = 0) => {
    await wrapper.findAll(`[data-testid=${testid}]`)[index]!.trigger("click");
    await flushPromises();
  };

  it("shows the page with its sections and the hint of the text format", async () => {
    const wrapper = await open();

    expect(wrapper.get("h1").text()).toBe("Kontakt");
    expect(headings(wrapper)).toEqual(["Adres", "E-mail"]);
    expect(wrapper.text()).toContain("Pusta linia oddziela akapity");
    expect(wrapper.text()).toContain("zamieniane w linki");
  });

  it("links to the page in the store, in a new tab", async () => {
    const wrapper = await open();

    const link = wrapper.get("[data-testid=store-link]");
    expect(link.attributes("href")).toMatch(/\/kontakt$/);
    expect(link.attributes("target")).toBe("_blank");
    expect(link.attributes("aria-label")).toContain("otwiera się w nowej karcie");
  });

  it("adds, moves and removes sections and saves the list in its order with the version", async () => {
    const wrapper = await open();

    await click(wrapper, "add-section");
    expect(document.activeElement).toBe(wrapper.findAll("[data-testid=section-heading]")[2]!.element);
    await wrapper.findAll("[data-testid=section-heading]")[2]!.setValue("Godziny");
    await wrapper.findAll("[data-testid=section-body]")[2]!.setValue("Pn–Pt 9–17");
    await click(wrapper, "section-up", 2);
    await click(wrapper, "section-remove", 0);
    expect(headings(wrapper)).toEqual(["Godziny", "E-mail"]);
    mocks.put.mockResolvedValue({ data: page(), response: { status: 200 } });

    await click(wrapper, "save");

    expect(mocks.put).toHaveBeenCalledWith("/api/v1/admin/content/pages/{slug}", {
      params: { path: { slug: "kontakt" } },
      body: {
        title: "Kontakt",
        lead: "Napisz do nas.",
        sections: [
          { heading: "Godziny", body: "Pn–Pt 9–17" },
          { heading: "E-mail", body: "demo@example.com" },
        ],
        version: 2,
      },
    });
  });

  it("puts a 422 at the heading of the section it names", async () => {
    const wrapper = await open();
    await wrapper.findAll("[data-testid=section-heading]")[1]!.setValue("");
    mocks.put.mockResolvedValue(violations(["sections[1].heading", "Podaj nagłówek."]));

    await click(wrapper, "save");

    const errors = wrapper.findAll("[data-testid=section-heading-error]");
    expect(errors.map((error) => error.text())).toEqual(["Podaj nagłówek."]);
    expect(document.activeElement).toBe(wrapper.findAll("[data-testid=section-heading]")[1]!.element);
  });

  it("keeps the draft on a 409", async () => {
    const wrapper = await open();
    await wrapper.get("[data-testid=title-input]").setValue("Zmiana");
    mocks.put.mockResolvedValue(conflict("Treść została w międzyczasie zmieniona."));

    await click(wrapper, "save");

    expect(wrapper.get("[data-testid=form-error]").text()).toContain("w międzyczasie zmieniona");
    expect((wrapper.get("[data-testid=title-input]").element as HTMLInputElement).value).toBe("Zmiana");
  });
});
