import { flushPromises, mount } from "@vue/test-utils";
import { createPinia, setActivePinia } from "pinia";
import { afterEach, beforeEach, describe, expect, it, type MockInstance, vi } from "vitest";
import { toast } from "vue-sonner";
import { createMemoryHistory, createRouter } from "vue-router";
import type { components } from "@/api/schema";
import { type StaffMe, useAuthStore } from "@/stores/auth";
import ContentBannersView from "@/views/ContentBannersView.vue";
import ContentPagesView from "@/views/ContentPagesView.vue";
import ContentSectionsView from "@/views/ContentSectionsView.vue";
import { conflict, variants } from "./contentSupport";

type Banner = components["schemas"]["BannerResponse"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), put: vi.fn(), del: vi.fn() }));
vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, PUT: mocks.put, DELETE: mocks.del }) }));

const CATEGORY = "11111111-1111-4111-8111-111111111111";
const OTHER = "22222222-2222-4222-8222-222222222222";

function banner(index: number, overrides: Partial<Banner> = {}): Banner {
  return {
    id: `banner-${index}`,
    position: index,
    imageKey: "originals/a.jpg",
    imageAlt: "Zdjęcie",
    image: { alt: "Zdjęcie", size: "thumbnail", aspectRatio: "4:5", variants },
    eyebrow: null,
    title: `Baner ${index}`,
    text: null,
    linkPath: null,
    linkLabel: null,
    active: true,
    display: "visible",
    visibleFrom: null,
    visibleUntil: null,
    version: 1,
    ...overrides,
  };
}

/** Answers by path; a value is the data of a 200, a function the whole answer. */
function serve(answers: Record<string, unknown>) {
  mocks.get.mockImplementation(async (path: string) => {
    const answer = answers[path];
    if (answer === undefined) {
      return { data: undefined, error: {}, response: { status: 500 } };
    }
    return typeof answer === "function" ? answer() : { data: answer, response: { status: 200 } };
  });
}

async function mountList(view: object, roles: StaffMe["roles"] = ["marketing"]) {
  const pinia = createPinia();
  setActivePinia(pinia);
  useAuthStore().staff = { id: "u1", username: "anna", roles };
  const empty = { template: "<div />" };
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: "/", name: "dashboard", component: empty },
      { path: "/content/banners", name: "content-banners", component: view },
      { path: "/content/banners/new", name: "content-banner-new", component: empty },
      { path: "/content/banners/:id", name: "content-banner", component: empty },
      { path: "/content/home-sections", name: "content-sections", component: view },
      { path: "/content/home-sections/new", name: "content-section-new", component: empty },
      { path: "/content/home-sections/:id", name: "content-section", component: empty },
      { path: "/content/pages", name: "content-pages", component: view },
      { path: "/content/pages/:slug", name: "content-page", component: empty },
    ],
  });
  await router.push("/content/banners");
  const wrapper = mount(view, { attachTo: document.body, global: { plugins: [pinia, router] } });
  await flushPromises();
  return wrapper;
}

describe("the lists of the content", () => {
  let wrapper: Awaited<ReturnType<typeof mountList>> | undefined;

  let successToast: MockInstance<typeof toast.success>;
  const flat = (text: string) => text.replace(/\s+/g, " ").trim();
  const confirmButton = (name: string) => [...document.body.querySelectorAll<HTMLButtonElement>("[role=alertdialog] button")].find((button) => flat(button.textContent ?? "") === name)!;

  beforeEach(() => {
    mocks.get.mockReset();
    mocks.put.mockReset();
    mocks.del.mockReset();
    successToast = vi.spyOn(toast, "success").mockImplementation(() => 1);
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
  });

  describe("banners", () => {
    it("lists the banners in the order of the API with the thumbnail, the state and the window, and counts them against the limit", async () => {
      serve({
        "/api/v1/admin/content/banners": {
          items: [banner(0, { visibleFrom: "2026-12-01T00:00:00Z", visibleUntil: "2026-12-31T00:00:00Z" }), banner(1, { active: false, display: "inactive" })],
        },
      });
      wrapper = await mountList(ContentBannersView);

      expect(wrapper.get("h1").text()).toBe("Banery");
      expect(wrapper.findAll("[data-testid=banner-row]").map((row) => row.get("[data-testid=banner-link]").text())).toEqual(["Baner 0", "Baner 1"]);
      expect(wrapper.get("[data-testid=banner-image]").attributes("src")).toBe("https://img.example.com/a-320.webp");
      expect(wrapper.findAll("[data-testid=banner-status]").map((badge) => badge.text())).toEqual(["Widoczny", "Nieaktywny"]);
      expect(wrapper.get("[data-testid=banner-window]").text()).toBe("od 01.12.2026, 01:00 do 31.12.2026, 01:00");
      expect(wrapper.get("[data-testid=banner-count]").text()).toBe("Banery: 2 z 10");
      expect(wrapper.find("[data-testid=add-banner]").exists()).toBe(true);
    });

    it("takes the add button away at the limit of ten", async () => {
      serve({ "/api/v1/admin/content/banners": { items: Array.from({ length: 10 }, (_, index) => banner(index)) } });
      wrapper = await mountList(ContentBannersView);

      expect(wrapper.get("[data-testid=banner-count]").text()).toContain("limit osiągnięty");
      expect(wrapper.find("[data-testid=add-banner]").exists()).toBe(false);
    });

    it("shows the empty state with the way to the first banner, and the error with a retry", async () => {
      serve({ "/api/v1/admin/content/banners": { items: [] } });
      wrapper = await mountList(ContentBannersView);
      expect(wrapper.get("[data-testid=empty]").text()).toContain("Brak banerów");
      expect(wrapper.find("[data-testid=empty-add-banner]").exists()).toBe(true);
      wrapper.unmount();

      serve({ "/api/v1/admin/content/banners": () => ({ data: undefined, error: {}, response: { status: 500 } }) });
      wrapper = await mountList(ContentBannersView);
      expect(wrapper.get("[data-testid=banner-error]").text()).toContain("Nie udało się pobrać banerów (HTTP 500).");
    });

    it("deletes a banner at its version after the confirmation, reads the list again and puts the focus on the heading", async () => {
      let items = [banner(0, { version: 3 }), banner(1)];
      serve({ "/api/v1/admin/content/banners": () => ({ data: { items }, response: { status: 200 } }) });
      mocks.del.mockImplementation(async () => {
        items = [items[1]!];
        return { data: undefined, response: { status: 204 } };
      });
      wrapper = await mountList(ContentBannersView);

      const trigger = wrapper.findAll("[data-testid=banner-delete]")[0]!;
      expect(trigger.attributes("aria-label")).toBe("Usuń: Baner 0");
      (trigger.element as HTMLElement).focus();
      await trigger.trigger("click");
      await flushPromises();
      expect(flat(document.body.querySelector("[role=alertdialog]")!.textContent ?? "")).toContain("Usunąć baner „Baner 0”?");
      expect(mocks.del).not.toHaveBeenCalled();
      confirmButton("Usuń baner").click();
      await flushPromises();

      expect(mocks.del).toHaveBeenCalledWith("/api/v1/admin/content/banners/{id}", { params: { path: { id: "banner-0" }, query: { version: 3 } } });
      expect(successToast).toHaveBeenCalledWith("Baner usunięty.");
      expect(wrapper.findAll("[data-testid=banner-row]")).toHaveLength(1);
      expect(wrapper.get("[data-testid=banner-count]").text()).toBe("Banery: 1 z 10");
      expect(document.body.querySelector("[role=alertdialog]")).toBeNull();
      expect(document.activeElement).toBe(wrapper.get("h1").element);
    });

    it("gives the add button back after a deletion at the limit", async () => {
      let items = Array.from({ length: 10 }, (_, index) => banner(index));
      serve({ "/api/v1/admin/content/banners": () => ({ data: { items }, response: { status: 200 } }) });
      mocks.del.mockImplementation(async () => {
        items = items.slice(1);
        return { data: undefined, response: { status: 204 } };
      });
      wrapper = await mountList(ContentBannersView);
      expect(wrapper.find("[data-testid=add-banner]").exists()).toBe(false);

      await wrapper.findAll("[data-testid=banner-delete]")[0]!.trigger("click");
      await flushPromises();
      confirmButton("Usuń baner").click();
      await flushPromises();

      expect(wrapper.find("[data-testid=add-banner]").exists()).toBe(true);
    });

    it("says a refusal in the dialog, keeps the banner and retries at the new version after a 409", async () => {
      let version = 1;
      serve({ "/api/v1/admin/content/banners": () => ({ data: { items: [banner(0, { version })] }, response: { status: 200 } }) });
      mocks.del.mockImplementationOnce(async () => {
        version = 2;
        return conflict("Treść została w międzyczasie zmieniona.");
      });
      mocks.del.mockResolvedValueOnce({ data: undefined, response: { status: 204 } });
      wrapper = await mountList(ContentBannersView);

      await wrapper.get("[data-testid=banner-delete]").trigger("click");
      await flushPromises();
      confirmButton("Usuń baner").click();
      await flushPromises();

      expect(document.body.querySelector("[data-testid=confirm-error]")!.textContent).toContain("została w międzyczasie zmieniona");
      expect(wrapper.findAll("[data-testid=banner-row]")).toHaveLength(1);
      expect(successToast).not.toHaveBeenCalled();
      confirmButton("Usuń baner").click();
      await flushPromises();

      expect(mocks.del).toHaveBeenLastCalledWith("/api/v1/admin/content/banners/{id}", { params: { path: { id: "banner-0" }, query: { version: 2 } } });
      expect(successToast).toHaveBeenCalledWith("Baner usunięty.");
    });

    it("says it when the deletion fails without an answer, and when the banner is gone already", async () => {
      serve({ "/api/v1/admin/content/banners": { items: [banner(0)] } });
      mocks.del.mockRejectedValueOnce(new Error("offline"));
      wrapper = await mountList(ContentBannersView);
      await wrapper.get("[data-testid=banner-delete]").trigger("click");
      await flushPromises();
      confirmButton("Usuń baner").click();
      await flushPromises();
      expect(document.body.querySelector("[data-testid=confirm-error]")!.textContent).toContain("Nie udało się usunąć. Sprawdź połączenie z API.");

      const info = vi.spyOn(toast, "info").mockImplementation(() => 1);
      mocks.del.mockResolvedValueOnce({ data: undefined, error: {}, response: { status: 404 } });
      confirmButton("Usuń baner").click();
      await flushPromises();
      expect(info).toHaveBeenCalledWith("Baner został już usunięty.");
      expect(document.body.querySelector("[role=alertdialog]")).toBeNull();
    });

    it("says there is no access for a 403", async () => {
      serve({ "/api/v1/admin/content/banners": () => ({ data: undefined, error: {}, response: { status: 403 } }) });
      wrapper = await mountList(ContentBannersView);

      expect(wrapper.text()).toContain("Nie masz dostępu do treści sklepu.");
      expect(wrapper.find("[data-testid=add-banner]").exists()).toBe(false);
    });
  });

  describe("sections and featured categories", () => {
    const featured = (version = 0, categoryIds: string[] = []) => ({ categoryIds, version });
    const categories = [
      { id: CATEGORY, name: "Namioty", children: [] },
      { id: OTHER, name: "Plecaki", children: [] },
    ];

    it("lists the sections with their kind, the name of the category and the state", async () => {
      serve({
        "/api/v1/admin/content/home-sections": {
          items: [
            { id: "s1", kind: "new", title: "Nowości", categoryId: null, position: 0, active: true, version: 1 },
            { id: "s2", kind: "category", title: "Na biwak", categoryId: CATEGORY, position: 1, active: false, version: 1 },
          ],
        },
        "/api/v1/admin/categories": categories,
        "/api/v1/admin/content/featured-categories": featured(),
      });
      wrapper = await mountList(ContentSectionsView);

      expect(wrapper.findAll("[data-testid=section-kind]").map((kind) => kind.text())).toEqual(["Najnowsze produkty", "Produkty kategorii: Namioty"]);
      expect(wrapper.findAll("[data-testid=section-status]").map((badge) => badge.text())).toEqual(["Aktywna", "Nieaktywna"]);
      expect(wrapper.get("[data-testid=section-count]").text()).toBe("Sekcje: 2 z 8");
    });

    it("deletes a section at its version after the confirmation", async () => {
      let items = [
        { id: "s1", kind: "new", title: "Nowości", categoryId: null, position: 0, active: true, version: 4 },
        { id: "s2", kind: "promotions", title: "Promocje", categoryId: null, position: 1, active: true, version: 1 },
      ];
      serve({
        "/api/v1/admin/content/home-sections": () => ({ data: { items }, response: { status: 200 } }),
        "/api/v1/admin/categories": categories,
        "/api/v1/admin/content/featured-categories": featured(),
      });
      mocks.del.mockImplementation(async () => {
        items = [items[1]!];
        return { data: undefined, response: { status: 204 } };
      });
      wrapper = await mountList(ContentSectionsView);

      await wrapper.findAll("[data-testid=section-delete]")[0]!.trigger("click");
      await flushPromises();
      expect(flat(document.body.querySelector("[role=alertdialog]")!.textContent ?? "")).toContain("Usunąć sekcję „Nowości”?");
      confirmButton("Usuń sekcję").click();
      await flushPromises();

      expect(mocks.del).toHaveBeenCalledWith("/api/v1/admin/content/home-sections/{id}", { params: { path: { id: "s1" }, query: { version: 4 } } });
      expect(successToast).toHaveBeenCalledWith("Sekcja usunięta.");
      expect(wrapper.findAll("[data-testid=section-row]")).toHaveLength(1);
      expect(document.activeElement).toBe(wrapper.get("h1").element);
    });

    it("saves the featured categories as a whole list with version 0 for the first save", async () => {
      serve({
        "/api/v1/admin/content/home-sections": { items: [] },
        "/api/v1/admin/categories": categories,
        "/api/v1/admin/content/featured-categories": featured(0, [CATEGORY, OTHER]),
      });
      mocks.put.mockResolvedValue({ data: featured(1, [OTHER, CATEGORY]), response: { status: 200 } });
      wrapper = await mountList(ContentSectionsView);
      expect(wrapper.findAll("[data-testid=featured-row]").map((row) => row.text())).toEqual(expect.arrayContaining([expect.stringContaining("Namioty")]));

      await wrapper.findAll("[data-testid=featured-down]")[0]!.trigger("click");
      await flushPromises();
      expect(wrapper.findAll("[data-testid=featured-row]")[0]!.text()).toContain("Plecaki");
      await wrapper.get("[data-testid=featured-save]").trigger("click");
      await flushPromises();

      expect(mocks.put).toHaveBeenCalledWith("/api/v1/admin/content/featured-categories", { body: { categoryIds: [OTHER, CATEGORY], version: 0 } });
    });

    it("keeps the list on a 409 and says a version moved on", async () => {
      serve({
        "/api/v1/admin/content/home-sections": { items: [] },
        "/api/v1/admin/categories": categories,
        "/api/v1/admin/content/featured-categories": featured(2, [CATEGORY]),
      });
      mocks.put.mockResolvedValue(conflict("Treść została w międzyczasie zmieniona."));
      wrapper = await mountList(ContentSectionsView);
      await wrapper.get("[data-testid=featured-remove]").trigger("click");
      await flushPromises();

      await wrapper.get("[data-testid=featured-save]").trigger("click");
      await flushPromises();

      expect(wrapper.get("[data-testid=featured-error]").text()).toContain("została w międzyczasie zmieniona");
      expect(wrapper.find("[data-testid=featured-row]").exists()).toBe(false);
    });
  });

  describe("pages", () => {
    it("lists the pages with their address and number of sections", async () => {
      serve({
        "/api/v1/admin/content/pages": {
          items: [{ slug: "kontakt", title: "Kontakt", lead: "", sections: [{ heading: "A", body: "b" }], updatedAt: "2026-12-11T12:00:00Z", version: 1 }],
        },
      });
      wrapper = await mountList(ContentPagesView);

      expect(wrapper.get("[data-testid=page-link]").text()).toBe("Kontakt");
      expect(wrapper.get("[data-testid=page-row]").text()).toContain("/kontakt");
    });

    it("explains an empty list: the pages are made by the seed", async () => {
      serve({ "/api/v1/admin/content/pages": { items: [] } });
      wrapper = await mountList(ContentPagesView);

      expect(wrapper.get("[data-testid=empty]").text()).toContain("Strony zakłada seed danych demo");
    });
  });
});
