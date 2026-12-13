import { mount } from "@vue/test-utils";
import { describe, expect, it } from "vitest";
import ProductGallery, { type GalleryImage } from "@/components/ProductGallery.vue";

const view = (url: string) => ({ alt: "", size: "product", aspectRatio: "1:1", variants: { webp: [{ width: 400, url }] } });
const image = (name: string): GalleryImage => ({ alt: `Zdjęcie ${name}`, preview: view(`https://img.test/${name}-small.webp`), large: view(`https://img.test/${name}-large.webp`) });

const mountGallery = (names: string[]) => mount(ProductGallery, { props: { images: names.map(image), name: "Buty" } });
const shown = (wrapper: ReturnType<typeof mountGallery>) => wrapper.get("[data-testid=gallery-main]").attributes("src");

describe("ProductGallery", () => {
  it("shows the large size as the main picture and the preview size in the strip", () => {
    const wrapper = mountGallery(["a", "b"]);

    expect(shown(wrapper)).toBe("https://img.test/a-large.webp");
    expect(wrapper.findAll("[data-testid=gallery-thumb] img").map((thumb) => thumb.attributes("src"))).toEqual(["https://img.test/a-small.webp", "https://img.test/b-small.webp"]);
  });

  it("changes the picture with the arrow keys, Home and End, wrapping around, and says which one is shown", async () => {
    const wrapper = mountGallery(["a", "b", "c"]);
    const group = wrapper.get("[data-testid=gallery]");

    await group.trigger("keydown", { key: "ArrowRight" });
    expect(shown(wrapper)).toBe("https://img.test/b-large.webp");
    expect(wrapper.get("[data-testid=gallery-status]").text()).toBe("Zdjęcie 2 z 3");
    await group.trigger("keydown", { key: "End" });
    expect(shown(wrapper)).toBe("https://img.test/c-large.webp");
    await group.trigger("keydown", { key: "ArrowRight" });
    expect(shown(wrapper)).toBe("https://img.test/a-large.webp");
    await group.trigger("keydown", { key: "ArrowLeft" });
    expect(shown(wrapper)).toBe("https://img.test/c-large.webp");
    await group.trigger("keydown", { key: "Home" });
    expect(shown(wrapper)).toBe("https://img.test/a-large.webp");
  });

  it("changes the picture with the arrows and the thumbnails, which are buttons marked as current", async () => {
    const wrapper = mountGallery(["a", "b"]);

    await wrapper.get("[data-testid=gallery-next]").trigger("click");
    expect(shown(wrapper)).toBe("https://img.test/b-large.webp");
    const thumbs = wrapper.findAll("[data-testid=gallery-thumb]");
    expect(thumbs[1]!.attributes("aria-current")).toBe("true");
    await thumbs[0]!.trigger("click");
    expect(shown(wrapper)).toBe("https://img.test/a-large.webp");
  });

  it("has no arrows or strip for one picture and a placeholder for none", () => {
    const one = mountGallery(["a"]);
    expect(one.find("[data-testid=gallery-next]").exists()).toBe(false);
    expect(one.find("[data-testid=gallery-thumb]").exists()).toBe(false);

    const none = mountGallery([]);
    expect(none.find("[data-testid=gallery-placeholder]").exists()).toBe(true);
  });
});
