import { flushPromises } from "@vue/test-utils";
import { type Mock, afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { toast } from "vue-sonner";
import type { components } from "@/api/schema";
import ContentBannerFormView from "@/views/ContentBannerFormView.vue";
import { conflict, mountContent, variants, violations } from "./contentSupport";

type Banner = components["schemas"]["BannerResponse"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }));
vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post, PUT: mocks.put }) }));

const BANNER = "/api/v1/admin/content/banners/{id}";

function banner(overrides: Partial<Banner> = {}): Banner {
  return {
    id: "banner-1",
    position: 2,
    imageKey: "originals/a.jpg",
    imageAlt: "Turysta na szlaku",
    image: { alt: "Turysta na szlaku", size: "thumbnail", aspectRatio: "4:5", variants },
    eyebrow: "Nowa kolekcja",
    title: "Sprzęt na wyprawę",
    text: "Wszystko w drodze.",
    linkPath: "/turystyka",
    linkLabel: "Zobacz",
    active: true,
    display: "visible",
    visibleFrom: "2026-12-01T00:00:00Z",
    visibleUntil: null,
    version: 4,
    ...overrides,
  };
}

function serve(data: Banner | null = banner()) {
  mocks.get.mockImplementation(async (path: string) => {
    if (path === "/api/v1/admin/product-images/limits") {
      return { data: { maxBytes: 1000 }, response: { status: 200 } };
    }
    return data ? { data, response: { status: 200 } } : { data: undefined, error: {}, response: { status: 404 } };
  });
}

describe("ContentBannerFormView", () => {
  let mounted: Awaited<ReturnType<typeof mountContent>> | undefined;
  let successToast: Mock<typeof toast.success>;

  beforeEach(() => {
    for (const mock of Object.values(mocks)) {
      mock.mockReset();
    }
    successToast = vi.spyOn(toast, "success").mockImplementation(() => 1);
    serve();
  });

  afterEach(() => {
    mounted?.wrapper.unmount();
    mounted = undefined;
    document.body.innerHTML = "";
    vi.restoreAllMocks();
  });

  async function open(path = "/content/banners/banner-1", route = "/content/banners/:id", name = "content-banner") {
    mounted = await mountContent(ContentBannerFormView, path, route, name);
    return mounted.wrapper;
  }
  type Wrapper = Awaited<ReturnType<typeof open>>;
  const input = (wrapper: Wrapper, testid: string) => wrapper.get(`[data-testid=${testid}]`).element as HTMLInputElement;
  const click = async (wrapper: Wrapper, testid: string) => {
    await wrapper.get(`[data-testid=${testid}]`).trigger("click");
    await flushPromises();
  };

  it("shows the banner with its times in Polish time and the preview of the photo", async () => {
    const wrapper = await open();

    expect(wrapper.get("h1").text()).toBe("Sprzęt na wyprawę");
    expect(input(wrapper, "title-input").value).toBe("Sprzęt na wyprawę");
    expect(input(wrapper, "visible-from-input").value).toBe("2026-12-01T01:00");
    expect(input(wrapper, "visible-until-input").value).toBe("");
    expect(wrapper.get("[data-testid=banner-preview]").attributes("src")).toBe("https://img.example.com/a-320.webp");
  });

  it("saves the whole banner with the version it shows, the times as moments, and goes back to the list with a toast", async () => {
    const wrapper = await open();
    await wrapper.get("[data-testid=title-input]").setValue("Nowy tytuł");
    await wrapper.get("[data-testid=visible-until-input]").setValue("2026-12-31T23:30");
    await wrapper.get("[data-testid=text-input]").setValue("   ");
    mocks.put.mockResolvedValue({ data: banner({ title: "Nowy tytuł" }), response: { status: 200 } });

    await click(wrapper, "save");

    expect(mocks.put).toHaveBeenCalledWith(BANNER, {
      params: { path: { id: "banner-1" } },
      body: {
        position: 2,
        imageKey: "originals/a.jpg",
        imageAlt: "Turysta na szlaku",
        eyebrow: "Nowa kolekcja",
        title: "Nowy tytuł",
        text: null,
        linkPath: "/turystyka",
        linkLabel: "Zobacz",
        active: true,
        visibleFrom: "2026-12-01T00:00:00Z",
        visibleUntil: "2026-12-31T22:30:00Z",
        version: 4,
      },
    });
    expect(successToast).toHaveBeenCalledWith("Baner zapisany.");
    expect(mounted!.router.currentRoute.value.name).toBe("content-banners");
  });

  it("puts a 422 at the field it names and moves the focus there, keeping the draft", async () => {
    const wrapper = await open();
    await wrapper.get("[data-testid=link-label-input]").setValue("");
    mocks.put.mockResolvedValue(violations(["linkLabel", "Podaj etykietę przycisku."]));

    await click(wrapper, "save");

    expect(wrapper.get("[data-testid=link-label-error]").text()).toBe("Podaj etykietę przycisku.");
    expect(input(wrapper, "link-label-input").getAttribute("aria-invalid")).toBe("true");
    expect(document.activeElement).toBe(input(wrapper, "link-label-input"));
    expect(mounted!.router.currentRoute.value.name).toBe("content-banner");
  });

  it("keeps the draft on a 409 of an older version and offers the state of the server", async () => {
    const wrapper = await open();
    await wrapper.get("[data-testid=title-input]").setValue("Moja zmiana");
    mocks.put.mockResolvedValue(conflict("Treść została w międzyczasie zmieniona. Odśwież ją i spróbuj ponownie."));

    await click(wrapper, "save");

    expect(wrapper.get("[data-testid=form-error]").text()).toContain("została w międzyczasie zmieniona");
    expect(input(wrapper, "title-input").value).toBe("Moja zmiana");
    expect(wrapper.text()).toContain("Odrzuć moje zmiany i pokaż stan z serwera");
  });

  it("locks the fields from the save to its answer", async () => {
    const wrapper = await open();
    await wrapper.get("[data-testid=title-input]").setValue("Inny");
    let answer: (value: unknown) => void = () => {};
    mocks.put.mockReturnValue(new Promise((resolve) => (answer = resolve)));

    await wrapper.get("[data-testid=save]").trigger("click");
    await flushPromises();
    expect(input(wrapper, "title-input").matches(":disabled")).toBe(true);

    answer({ data: banner(), response: { status: 200 } });
    await flushPromises();
  });

  it("uploads the photo of a new banner like a product photo, shows the preview and creates the banner with its key", async () => {
    const wrapper = await open("/content/banners/new", "/content/banners/new", "content-banner-new");
    mocks.post.mockImplementation(async (path: string) =>
      path === "/api/v1/admin/product-images"
        ? { data: { key: "originals/new.jpg", preview: { variants } }, response: { status: 200 } }
        : { data: banner({ id: "banner-2" }), response: { status: 201 } },
    );
    await wrapper.get("[data-testid=title-input]").setValue("Baner");
    await wrapper.get("[data-testid=alt-input]").setValue("Opis");

    const file = new File(["x"], "foto.jpg", { type: "image/jpeg" });
    const field = wrapper.get("[data-testid=banner-image-input]");
    Object.defineProperty(field.element, "files", { value: [file], configurable: true });
    await field.trigger("change");
    await flushPromises();

    expect(wrapper.find("[data-testid=banner-preview]").exists()).toBe(true);
    await click(wrapper, "save");

    const create = mocks.post.mock.calls.find(([path]) => path === "/api/v1/admin/content/banners");
    expect(create?.[1].body).toMatchObject({ imageKey: "originals/new.jpg", imageAlt: "Opis", title: "Baner", position: 0, linkPath: null, visibleFrom: null });
  });

  it("asks for a photo before a request is sent when a new banner has none", async () => {
    const wrapper = await open("/content/banners/new", "/content/banners/new", "content-banner-new");
    await wrapper.get("[data-testid=title-input]").setValue("Baner");

    await click(wrapper, "save");

    expect(wrapper.get("[data-testid=image-error]").text()).toBe("Dodaj zdjęcie baneru.");
    expect(mocks.post).not.toHaveBeenCalled();
  });

  it("rejects a time that does not exist in Polish time at the field, without a request", async () => {
    const wrapper = await open();
    await wrapper.get("[data-testid=visible-from-input]").setValue("2027-03-28T02:30");

    await click(wrapper, "save");

    expect(wrapper.get("[data-testid=visible-from-error]").text()).toBe("Podaj poprawną datę i godzinę w czasie polskim.");
    expect(mocks.put).not.toHaveBeenCalled();
  });

  it("says so when the staff member has no access to the content", async () => {
    mocks.get.mockResolvedValue({ data: undefined, error: {}, response: { status: 403 } });
    const wrapper = await open();

    expect(wrapper.get("[data-testid=load-error]").text()).toContain("Nie masz dostępu do treści sklepu.");
    expect(wrapper.find("[data-testid=title-input]").exists()).toBe(false);
  });

  it("says that a banner that does not exist does not", async () => {
    serve(null);
    const wrapper = await open();

    expect(wrapper.get("[data-testid=load-error]").text()).toContain("Ten baner nie istnieje.");
  });
});
