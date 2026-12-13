// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

const nav = vi.hoisted(() => ({ push: vi.fn() }));
vi.mock("next/navigation", () => ({ usePathname: () => "/", useRouter: () => ({ push: nav.push }) }));

const api = vi.hoisted(() => ({ load: vi.fn() }));
vi.mock("@/api/client", () => ({ loadSearchSuggestions: api.load }));

import { SearchBox } from "./SearchBox";
import { SUGGESTIONS_DELAY_MS } from "./SearchSuggestions";

const ANSWER = {
  categories: [{ id: "c1", name: "Buty", slug: "buty", path: "bieganie/buty" }],
  products: [
    { id: "p1", publicId: 7, name: "Buty trailowe", slug: "buty-trailowe", brand: "Puls", image: null },
    { id: "p2", publicId: 8, name: "Buty szosowe", slug: "buty-szosowe", brand: null, image: null },
  ],
};

beforeEach(() => {
  vi.useFakeTimers();
  nav.push.mockReset();
  api.load.mockReset().mockResolvedValue(ANSWER);
});
afterEach(() => {
  cleanup();
  vi.useRealTimers();
  document.body.innerHTML = "";
});

const field = () => screen.getByRole("combobox", { name: "Szukaj produktów" }) as HTMLInputElement;
const type = (value: string) => fireEvent.input(field(), { target: { value } });
const settle = async (ms = SUGGESTIONS_DELAY_MS) => {
  await act(async () => {
    await vi.advanceTimersByTimeAsync(ms);
  });
};
const press = (key: string) => fireEvent.keyDown(field(), { key });
const live = () => screen.getByRole("status").textContent;

describe("search suggestions", () => {
  it("asks once, after the pause in typing, with the normalized phrase", async () => {
    render(<SearchBox />);
    type("bu");
    await settle(SUGGESTIONS_DELAY_MS - 1);
    type("  buty  ");
    await settle(SUGGESTIONS_DELAY_MS - 1);
    expect(api.load).not.toHaveBeenCalled();
    await settle(1);
    expect(api.load).toHaveBeenCalledExactlyOnceWith("buty", expect.any(AbortSignal));
  });

  it("asks for nothing below 2 characters and closes the list that is open", async () => {
    render(<SearchBox />);
    type("b");
    await settle(1000);
    expect(api.load).not.toHaveBeenCalled();
    type("buty");
    await settle();
    expect(screen.getByRole("listbox", { name: "Podpowiedzi" })).toBeTruthy();
    type("b");
    expect(screen.queryByRole("option")).toBeNull();
    expect(field().getAttribute("aria-expanded")).toBe("false");
  });

  it("cancels the request of the phrase that was replaced", async () => {
    render(<SearchBox />);
    type("buty");
    await settle();
    const first = api.load.mock.calls[0][1] as AbortSignal;
    type("kurtki");
    await settle();
    expect(first.aborted).toBe(true);
    expect(api.load).toHaveBeenCalledTimes(2);
  });

  it("shows the categories and then the products as options with their addresses, and announces their number", async () => {
    render(<SearchBox />);
    type("buty");
    await settle();
    const options = screen.getAllByRole("option");
    expect(options.map((option) => option.textContent)).toEqual(["Buty", expect.stringContaining("Buty trailowe"), expect.stringContaining("Buty szosowe")]);
    expect(options[1].textContent).toContain("Puls");
    expect(options.map((option) => option.querySelector("a")?.getAttribute("href"))).toEqual(["/bieganie/buty", "/p7-buty-trailowe", "/p8-buty-szosowe"]);
    expect(screen.getByRole("group", { name: "Kategorie" })).toBeTruthy();
    expect(screen.getByRole("group", { name: "Produkty" })).toBeTruthy();
    expect(field().getAttribute("aria-expanded")).toBe("true");
    expect(live()).toContain("Liczba podpowiedzi: 3");
  });

  it("moves the active row with the arrows (around the ends) and names it in aria-activedescendant, the focus staying in the field", async () => {
    render(<SearchBox />);
    type("buty");
    await settle();
    const ids = screen.getAllByRole("option").map((option) => option.id);
    expect(field().getAttribute("aria-activedescendant")).toBeNull();
    press("ArrowDown");
    expect(field().getAttribute("aria-activedescendant")).toBe(ids[0]);
    press("ArrowDown");
    press("ArrowDown");
    expect(field().getAttribute("aria-activedescendant")).toBe(ids[2]);
    press("ArrowDown");
    expect(field().getAttribute("aria-activedescendant")).toBe(ids[0]);
    press("ArrowUp");
    expect(field().getAttribute("aria-activedescendant")).toBe(ids[2]);
    expect(screen.getAllByRole("option").map((option) => option.getAttribute("aria-selected"))).toEqual(["false", "false", "true"]);
  });

  it("opens the active row with Enter, without sending the phrase; Enter without an active row sends the phrase", async () => {
    render(<SearchBox />);
    type("buty");
    await settle();
    press("ArrowDown");
    press("ArrowDown");
    expect(fireEvent.keyDown(field(), { key: "Enter" })).toBe(false);
    expect(nav.push).toHaveBeenCalledExactlyOnceWith("/p7-buty-trailowe");
    expect(screen.queryByRole("option")).toBeNull();

    nav.push.mockReset();
    type("kurtki");
    await settle();
    expect(fireEvent.keyDown(field(), { key: "Enter" })).toBe(true); // left to the submit of the form
    fireEvent.submit(screen.getByRole("search"));
    expect(nav.push).toHaveBeenCalledExactlyOnceWith("/szukaj/kurtki");
  });

  it("closes the list with Escape and does not let the Escape go on to the panel; the arrows open it again", async () => {
    render(<SearchBox />);
    type("buty");
    await settle();
    const outer = vi.fn();
    document.addEventListener("keydown", outer);
    press("Escape");
    document.removeEventListener("keydown", outer);
    expect(outer).not.toHaveBeenCalled();
    expect(screen.queryByRole("option")).toBeNull();
    expect(field().getAttribute("aria-expanded")).toBe("false");
    expect(field().value).toBe("buty");
    press("ArrowDown");
    expect(screen.getAllByRole("option")).toHaveLength(3);
  });

  it("closes the list on a press outside the form", async () => {
    render(<SearchBox />);
    type("buty");
    await settle();
    fireEvent.mouseDown(document.body);
    expect(screen.queryByRole("option")).toBeNull();
  });

  it("says that there is nothing for the phrase, in the list and in the live region", async () => {
    api.load.mockResolvedValue({ categories: [], products: [] });
    render(<SearchBox />);
    type("zzzz");
    await settle();
    expect(screen.queryByRole("option")).toBeNull();
    expect(screen.getByText("Brak podpowiedzi dla „zzzz”.", { selector: "p:not([role])" })).toBeTruthy();
    expect(live()).toBe("Brak podpowiedzi dla „zzzz”.");
    expect(field().getAttribute("aria-expanded")).toBe("false");
  });

  it("shows „Szukam…” while the request is open", async () => {
    api.load.mockReturnValue(new Promise(() => {}));
    render(<SearchBox />);
    type("buty");
    await settle();
    expect(screen.getByText("Szukam…")).toBeTruthy();
    expect(live()).toBe("Szukam podpowiedzi.");
  });

  it("shows an error with a retry row, announces it, and asks again on the retry (click or Enter)", async () => {
    api.load.mockResolvedValueOnce(null);
    render(<SearchBox />);
    type("buty");
    await settle();
    expect(screen.getByText("Nie udało się wczytać podpowiedzi.", { selector: "p:not([role])" })).toBeTruthy();
    expect(live()).toBe("Nie udało się wczytać podpowiedzi.");
    const retry = screen.getByRole("option", { name: "Spróbuj ponownie" });
    api.load.mockResolvedValueOnce(null);
    await act(async () => fireEvent.click(retry));
    expect(api.load).toHaveBeenCalledTimes(2);
    expect(screen.getByRole("option", { name: "Spróbuj ponownie" })).toBeTruthy();
    press("ArrowDown");
    await act(async () => {
      fireEvent.keyDown(field(), { key: "Enter" });
    });
    expect(api.load).toHaveBeenCalledTimes(3);
    expect(screen.getAllByRole("option")).toHaveLength(3);
    expect(nav.push).not.toHaveBeenCalled();
  });

  it("ignores the answer of a request that was cancelled", async () => {
    let resolveFirst: (value: unknown) => void = () => {};
    api.load.mockImplementationOnce(() => new Promise((resolve) => (resolveFirst = resolve)));
    render(<SearchBox />);
    type("buty");
    await settle();
    type("kurtki");
    await settle();
    await act(async () => resolveFirst({ categories: [], products: [{ ...ANSWER.products[0], name: "Stara" }] }));
    expect(screen.queryByText("Stara")).toBeNull();
    expect(screen.getAllByRole("option")).toHaveLength(3);
  });

  it("drops the answer of the phrase that changed before the pause of the new one ends", async () => {
    let resolveFirst: (value: unknown) => void = () => {};
    api.load.mockImplementationOnce(() => new Promise((resolve) => (resolveFirst = resolve)));
    render(<SearchBox />);
    type("buty");
    await settle();
    type("kurtki");
    expect((api.load.mock.calls[0][1] as AbortSignal).aborted).toBe(true);
    await act(async () => resolveFirst({ categories: [], products: [{ ...ANSWER.products[0], name: "Stara" }] }));
    expect(screen.queryByText("Stara")).toBeNull();
  });

  it("drops the rows of the previous phrase as soon as it changes, so none of them can be chosen during the pause or the request", async () => {
    let resolveSecond: (value: unknown) => void = () => {};
    render(<SearchBox />);
    type("buty");
    await settle();
    expect(screen.getAllByRole("option")).toHaveLength(3);
    api.load.mockImplementationOnce(() => new Promise((resolve) => (resolveSecond = resolve)));
    type("kurtki");
    expect(screen.queryAllByRole("option")).toHaveLength(0);
    expect(screen.getByText("Szukam…")).toBeTruthy();
    press("ArrowDown");
    press("Enter");
    expect(nav.push).not.toHaveBeenCalled();
    await settle();
    expect(screen.queryAllByRole("option")).toHaveLength(0);
    press("ArrowDown");
    press("Enter");
    expect(nav.push).not.toHaveBeenCalled();
    await act(async () => resolveSecond({ categories: [], products: [{ ...ANSWER.products[0], name: "Kurtka" }] }));
    expect(screen.getByRole("option", { name: /Kurtka/ })).toBeTruthy();
  });

  it("does not open the list again after Escape or a press outside, from the pause or from the open request", async () => {
    render(<SearchBox />);
    type("buty");
    press("Escape");
    await settle(1000);
    expect(api.load).not.toHaveBeenCalled();

    let resolve: (value: unknown) => void = () => {};
    api.load.mockImplementationOnce(() => new Promise((done) => (resolve = done)));
    type("kurtki");
    await settle();
    fireEvent.mouseDown(document.body);
    expect((api.load.mock.calls[0][1] as AbortSignal).aborted).toBe(true);
    await act(async () => resolve(ANSWER));
    expect(screen.queryByRole("option")).toBeNull();
    expect(live()).toBe("");
    // The arrows have nothing to open: the cancelled request left no rows.
    press("ArrowDown");
    expect(screen.queryByRole("option")).toBeNull();
  });

  it("asks for nothing once the panel of a phone is closed with its cross during the pause", async () => {
    render(<SearchBox />);
    fireEvent.click(screen.getByRole("button", { name: "Wyszukiwarka" }));
    type("buty");
    fireEvent.click(screen.getByRole("button", { name: "Zamknij wyszukiwarkę" }));
    await settle(1000);
    expect(api.load).not.toHaveBeenCalled();
  });

  it("closes and forgets the list when the form is sent", async () => {
    render(<SearchBox />);
    type("buty");
    await settle();
    fireEvent.submit(screen.getByRole("search"));
    expect(screen.queryByRole("option")).toBeNull();
    await settle(1000);
    expect(api.load).toHaveBeenCalledOnce();
  });
});
