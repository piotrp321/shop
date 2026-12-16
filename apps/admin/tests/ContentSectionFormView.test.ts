import { flushPromises } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import type { components } from "@/api/schema";
import ContentSectionFormView from "@/views/ContentSectionFormView.vue";
import { conflict, mountContent, violations } from "./contentSupport";

type Section = components["schemas"]["HomeSectionResponse"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }));
vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post, PUT: mocks.put }) }));

const CATEGORY = "11111111-1111-4111-8111-111111111111";

function section(overrides: Partial<Section> = {}): Section {
  return { id: "section-1", kind: "category", title: "Namioty", categoryId: CATEGORY, position: 1, active: true, version: 3, ...overrides };
}

describe("ContentSectionFormView", () => {
  let mounted: Awaited<ReturnType<typeof mountContent>> | undefined;

  beforeEach(() => {
    for (const mock of Object.values(mocks)) {
      mock.mockReset();
    }
    mocks.get.mockImplementation(async (path: string) =>
      path === "/api/v1/admin/categories"
        ? { data: [{ id: CATEGORY, name: "Namioty", children: [] }], response: { status: 200 } }
        : { data: section(), response: { status: 200 } },
    );
  });

  afterEach(() => {
    mounted?.wrapper.unmount();
    mounted = undefined;
    document.body.innerHTML = "";
  });

  async function open(path = "/content/home-sections/section-1", route = "/content/home-sections/:id", name = "content-section") {
    mounted = await mountContent(ContentSectionFormView, path, route, name);
    return mounted.wrapper;
  }

  it("saves a section of a category with its category and the version", async () => {
    const wrapper = await open();
    await wrapper.get("[data-testid=title-input]").setValue("Namioty i śpiwory");
    mocks.put.mockResolvedValue({ data: section(), response: { status: 200 } });

    await wrapper.get("[data-testid=save]").trigger("click");
    await flushPromises();

    expect(mocks.put).toHaveBeenCalledWith("/api/v1/admin/content/home-sections/{id}", {
      params: { path: { id: "section-1" } },
      body: { kind: "category", title: "Namioty i śpiwory", categoryId: CATEGORY, position: 1, active: true, version: 3 },
    });
  });

  it("creates a section of another kind without a category and shows the category field only for a category", async () => {
    const wrapper = await open("/content/home-sections/new", "/content/home-sections/new", "content-section-new");
    expect(wrapper.find("[data-testid=category-input]").exists()).toBe(false);
    mocks.post.mockResolvedValue({ data: section({ id: "s-2", kind: "promotions", categoryId: null }), response: { status: 201 } });
    await wrapper.get("[data-testid=kind-promotions]").trigger("click");
    await wrapper.get("[data-testid=title-input]").setValue("Promocje");

    await wrapper.get("[data-testid=save]").trigger("click");
    await flushPromises();

    expect(mocks.post).toHaveBeenCalledWith("/api/v1/admin/content/home-sections", {
      body: { kind: "promotions", title: "Promocje", categoryId: null, position: 0, active: true },
    });
  });

  it("asks for a category before a request is sent, and shows the 422 of the API and the 409 of the limit", async () => {
    const wrapper = await open("/content/home-sections/new", "/content/home-sections/new", "content-section-new");
    await wrapper.get("[data-testid=kind-category]").trigger("click");
    await wrapper.get("[data-testid=title-input]").setValue("X");

    await wrapper.get("[data-testid=save]").trigger("click");
    await flushPromises();
    expect(wrapper.get("[data-testid=category-error]").text()).toBe("Wybierz kategorię sekcji.");
    expect(mocks.post).not.toHaveBeenCalled();

    await wrapper.get("[data-testid=kind-new]").trigger("click");
    mocks.post.mockResolvedValue(violations(["title", "Tytuł jest za długi."]));
    await wrapper.get("[data-testid=save]").trigger("click");
    await flushPromises();
    expect(wrapper.get("[data-testid=title-error]").text()).toBe("Tytuł jest za długi.");

    mocks.post.mockResolvedValue(conflict("Sekcji strony głównej może być najwyżej 8. Zmień istniejącą sekcję."));
    await wrapper.get("[data-testid=save]").trigger("click");
    await flushPromises();
    expect(wrapper.get("[data-testid=form-error]").text()).toBe("Sekcji strony głównej może być najwyżej 8. Zmień istniejącą sekcję.");
  });
});
