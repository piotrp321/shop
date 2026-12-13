import { flushPromises, type VueWrapper } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { toast } from "vue-sonner";
import type { MoveCommand } from "@/categories/tree";
import CategoryTree from "@/categories/CategoryTree.vue";
import { click, conflict, demoTree, dialog, mountView, names, rowOf, saved } from "./categoriesSupport";

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn(), del: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post, PUT: mocks.put, DELETE: mocks.del }) }));

const MOVE = "/api/v1/admin/categories/{id}/move";

let wrapper: VueWrapper | undefined;

beforeEach(() => {
  for (const mock of Object.values(mocks)) mock.mockReset();
  mocks.get.mockImplementation(async () => ({ data: demoTree(), response: { status: 200 } }));
  vi.spyOn(toast, "success").mockImplementation(() => 1);
});

afterEach(() => {
  wrapper?.unmount();
  wrapper = undefined;
  document.body.innerHTML = "";
  vi.restoreAllMocks();
});

/**
 * A drop as the tree emits it. Pragmatic drag and drop needs the drag events and the layout of a browser, which jsdom has
 * not: the instruction of a drop is tested in `categoryTree.test.ts` and the drag itself in the E2E test of the screen.
 */
async function drop(command: MoveCommand) {
  wrapper!.findComponent(CategoryTree).vm.$emit("move", command);
  await flushPromises();
}

describe("CategoriesView: a drop", () => {
  it("saves another place among the same siblings at once and keeps the focus on the row", async () => {
    wrapper = await mountView();
    mocks.post.mockResolvedValue(saved("p", "Plecaki", "turystyka/plecaki", "t"));

    await drop({ id: "p", parentId: "t", position: 0 });

    expect(mocks.post).toHaveBeenCalledWith(MOVE, { params: { path: { id: "p" } }, body: { parentId: "t", position: 0, version: 1 } });
    expect(dialog("reparent-dialog")).toBeNull();
    expect(document.activeElement).toBe(rowOf(wrapper, "Plecaki").element);
  });

  it("asks before another parent, naming the new place and what changes, and saves on confirmation", async () => {
    wrapper = await mountView();
    mocks.post.mockResolvedValue(saved("p", "Plecaki", "sport/plecaki", "sp"));

    await drop({ id: "p", parentId: "sp", position: 0 });

    expect(mocks.post).not.toHaveBeenCalled();
    const confirm = document.body.querySelector<HTMLElement>("[role=alertdialog]")!;
    expect(confirm.textContent).toContain("Przenieść kategorię Plecaki?");
    expect(confirm.textContent).toContain("kategorii Sport");
    expect(confirm.textContent).toContain("przeindeksowane");
    await click([...confirm.querySelectorAll("button")].find((button) => button.textContent?.trim() === "Przenieś"));

    expect(mocks.post).toHaveBeenCalledWith(MOVE, { params: { path: { id: "p" } }, body: { parentId: "sp", position: 0, version: 1 } });
    expect(document.body.querySelector("[role=alertdialog]")).toBeNull();
  });

  it("closes the confirmation after a change made meanwhile, reloads the tree and says so above it", async () => {
    wrapper = await mountView();
    mocks.post.mockResolvedValue(conflict("category-modified"));

    await drop({ id: "p", parentId: "sp", position: 0 });
    const confirm = document.body.querySelector<HTMLElement>("[role=alertdialog]")!;
    await click([...confirm.querySelectorAll("button")].find((button) => button.textContent?.trim() === "Przenieś"));

    expect(document.body.querySelector("[role=alertdialog]")).toBeNull();
    expect(wrapper.get("[data-testid=change-error]").text()).toContain("Kategoria została w międzyczasie zmieniona. Drzewo jest odświeżone");
    expect(mocks.get).toHaveBeenCalledTimes(2);
  });

  it("sends nothing when the move is called off", async () => {
    wrapper = await mountView();

    await drop({ id: "p", parentId: null, position: 0 });
    const confirm = document.body.querySelector<HTMLElement>("[role=alertdialog]")!;
    expect(confirm.textContent).toContain("kategorii głównych");
    await click([...confirm.querySelectorAll("button")].find((button) => button.textContent?.trim() === "Wróć"));

    expect(mocks.post).not.toHaveBeenCalled();
  });

  it("says a refusal of a reorder in the alert above the tree", async () => {
    wrapper = await mountView();
    mocks.post.mockResolvedValue(conflict("category-slug-taken", "Slug jest już zajęty."));

    await drop({ id: "o", parentId: null, position: 0 });

    expect(wrapper.get("[data-testid=change-error]").text()).toContain("Slug jest już zajęty.");
  });

  it("reloads the tree and says so after a change made meanwhile by someone else", async () => {
    wrapper = await mountView();
    mocks.post.mockResolvedValue(conflict("category-modified"));
    mocks.get.mockClear();

    await drop({ id: "o", parentId: null, position: 0 });

    expect(mocks.get).toHaveBeenCalled();
    expect(wrapper.get("[data-testid=change-error]").text()).toContain("Drzewo jest odświeżone");
  });

  it("turns dragging off while a search narrows the tree", async () => {
    wrapper = await mountView();
    expect(wrapper.findAll("[data-testid=drag-handle]").length).toBeGreaterThan(0);

    await wrapper.get("[data-testid=search]").setValue("plec");
    await flushPromises();

    expect(wrapper.findAll("[data-testid=drag-handle]")).toHaveLength(0);
    expect(names(wrapper)).toEqual(["Turystyka", "Plecaki"]);
  });
});

describe("CategoryTree: the keyboard", () => {
  const key = async (target: Element, name: string) => {
    target.dispatchEvent(new KeyboardEvent("keydown", { key: name, bubbles: true, cancelable: true }));
    await flushPromises();
  };

  it("opens and closes a node with the arrows", async () => {
    wrapper = await mountView();
    const turystyka = rowOf(wrapper, "Turystyka").element as HTMLElement;
    expect(turystyka.getAttribute("aria-expanded")).toBe("true");
    turystyka.focus();

    await key(turystyka, "ArrowLeft");
    expect(turystyka.getAttribute("aria-expanded")).toBe("false");
    expect(names(wrapper)).toEqual(["Turystyka", "Sport", "Outlet"]);

    await key(turystyka, "ArrowRight");
    expect(turystyka.getAttribute("aria-expanded")).toBe("true");
    expect(names(wrapper)).toContain("Biwak");
  });

  it("keeps the node a leaf has without aria-expanded", async () => {
    wrapper = await mountView();

    expect(rowOf(wrapper, "Outlet").attributes("aria-expanded")).toBeUndefined();
  });

  it("names a treeitem by its content (the category, its slug, its count and its buttons) and has no label of its own that would hide a part of it", async () => {
    wrapper = await mountView();
    await click(wrapper.get("[data-testid=expand-all]").element);

    const item = rowOf(wrapper, "Śpiwory");
    expect(item.attributes("aria-label")).toBeUndefined();
    expect(item.attributes("aria-labelledby")).toBeUndefined();
    expect(item.text()).toContain("Śpiwory");
    expect(item.text()).toContain("spiwory");
    expect(item.text()).toContain("2");
    expect(item.get("[data-testid=category-count]").attributes("aria-label")).toBe("Produkty w kategorii Śpiwory: 2");
  });
});
