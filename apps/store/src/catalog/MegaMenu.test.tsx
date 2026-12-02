// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { renderToStaticMarkup } from "react-dom/server";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

vi.mock("@/api/client", () => ({ loadMenu: vi.fn() }));

import { loadMenu } from "@/api/client";
import { TREE } from "./fixtures";
import { MegaMenu } from "./MegaMenu";
import { menuDepartments, menuTree } from "./menu";

const DEPARTMENTS = menuDepartments(TREE);

beforeEach(() => {
  vi.mocked(loadMenu).mockResolvedValue(menuTree(TREE));
});

afterEach(() => {
  cleanup();
  vi.mocked(loadMenu).mockReset();
});

/** A promise of `loadMenu` the test resolves itself, to see the menu while the read is in flight. */
function heldMenu() {
  let release: (tree: ReturnType<typeof menuTree> | null) => void = () => {};
  vi.mocked(loadMenu).mockImplementation(() => new Promise((resolve) => (release = resolve)));
  return (tree: ReturnType<typeof menuTree> | null) => act(async () => release(tree));
}

const department = (name: string) => screen.getByRole("button", { name });
const panelOf = (button: HTMLElement) => document.getElementById(button.getAttribute("aria-controls") ?? "")!;
const hrefs = (html: string) => [...html.matchAll(/href="([^"]*)"/g)].map((match) => match[1]);

/** The one live region of the menu: outside the panels, never hidden. */
function liveRegion(): HTMLElement {
  const regions = document.querySelectorAll<HTMLElement>("[aria-live]");
  expect(regions).toHaveLength(1);
  expect(regions[0].closest("[hidden]")).toBeNull();
  return regions[0];
}

describe("MegaMenu", () => {
  it("is a navigation named Działy with a button for each department, all closed at first", () => {
    render(<MegaMenu departments={DEPARTMENTS} />);
    expect(screen.getByRole("navigation", { name: "Działy" })).toBeTruthy();
    for (const name of ["Bieganie", "Rower"]) {
      expect(department(name).getAttribute("aria-expanded")).toBe("false");
      expect(panelOf(department(name)).hidden).toBe(true);
    }
  });

  it("has the links of the departments in the HTML while the menu is closed, and reads nothing before it opens", () => {
    const html = renderToStaticMarkup(<MegaMenu departments={DEPARTMENTS} />);
    expect(new Set(hrefs(html))).toEqual(new Set(["/c/bieganie", "/c/rower"]));
    render(<MegaMenu departments={DEPARTMENTS} />);
    expect(loadMenu).not.toHaveBeenCalled();
  });

  it("reads levels 2 and 3 when a panel opens first, shows that it is loading in a live region, then the links", async () => {
    const release = heldMenu();
    render(<MegaMenu departments={DEPARTMENTS} />);
    // The live region exists, outside the hidden panels, before the status text appears in it, so it is announced.
    const live = liveRegion();
    expect(live.textContent).toBe("");
    fireEvent.click(department("Bieganie"));
    const panel = panelOf(department("Bieganie"));
    expect(within(panel).getByText("Wczytywanie kategorii…")).toBeTruthy();
    expect(liveRegion()).toBe(live);
    expect(live.textContent).toBe("Wczytywanie kategorii…");
    expect(within(panel).getAllByRole("link").map((link) => link.textContent)).toEqual(["Wszystko z działu"]);
    await release(menuTree(TREE));
    expect(within(panel).queryByText("Wczytywanie kategorii…")).toBeNull();
    expect(within(panel).getByRole("link", { name: "Trailowe" }).getAttribute("href")).toBe("/c/bieganie/buty/trailowe");
  });

  it("reads the menu once: another department, the hover and the Menu list use the same answer", async () => {
    render(<MegaMenu departments={DEPARTMENTS} />);
    fireEvent.click(department("Bieganie"));
    await screen.findByRole("link", { name: "Trailowe" });
    fireEvent.pointerEnter(department("Rower"), { pointerType: "mouse" });
    fireEvent.click(screen.getByRole("button", { name: "Menu" }));
    expect(within(panelOf(department("Rower"))).getByText("Kaski").getAttribute("href")).toBe("/c/rower/kaski");
    expect(loadMenu).toHaveBeenCalledOnce();
  });

  it("starts the read on a hover too, and on the Menu button", async () => {
    render(<MegaMenu departments={DEPARTMENTS} />);
    fireEvent.pointerEnter(department("Bieganie"), { pointerType: "mouse" });
    expect(loadMenu).toHaveBeenCalledOnce();
    await screen.findAllByText("Kaski");
    cleanup();
    vi.mocked(loadMenu).mockClear();
    render(<MegaMenu departments={DEPARTMENTS} />);
    fireEvent.click(screen.getByRole("button", { name: "Menu" }));
    expect(loadMenu).toHaveBeenCalledOnce();
    await screen.findAllByRole("link", { name: "Kaski" });
  });

  it("shows an error with a retry when the read fails; the retry moves the focus to the first link of the panel and reads again", async () => {
    const release = heldMenu();
    render(<MegaMenu departments={DEPARTMENTS} />);
    fireEvent.click(department("Bieganie"));
    await release(null);
    const panel = panelOf(department("Bieganie"));
    expect(within(panel).getByText("Nie udało się wczytać kategorii.")).toBeTruthy();
    expect(liveRegion().textContent).toBe("Nie udało się wczytać kategorii.");
    // Closing and opening again does not read again by itself: only the retry does.
    fireEvent.click(department("Bieganie"));
    fireEvent.click(department("Bieganie"));
    expect(loadMenu).toHaveBeenCalledOnce();
    const releaseAgain = heldMenu();
    fireEvent.click(within(panel).getByRole("button", { name: "Spróbuj ponownie" }));
    expect(document.activeElement).toBe(within(panel).getByRole("link", { name: "Wszystko z działu" }));
    expect(within(panel).getByText("Wczytywanie kategorii…")).toBeTruthy();
    await releaseAgain(menuTree(TREE));
    expect(within(panel).getByRole("link", { name: "Buty" })).toBeTruthy();
    expect(loadMenu).toHaveBeenCalledTimes(2);
    expect(document.activeElement).toBe(within(panel).getByRole("link", { name: "Wszystko z działu" }));
  });

  it("shows a department the answer does not know (the tree changed since the page) with only its own link", async () => {
    vi.mocked(loadMenu).mockResolvedValue(menuTree([TREE[1]]));
    render(<MegaMenu departments={DEPARTMENTS} />);
    fireEvent.click(department("Bieganie"));
    const panel = panelOf(department("Bieganie"));
    await act(async () => {});
    expect(within(panel).getAllByRole("link").map((link) => link.textContent)).toEqual(["Wszystko z działu"]);
    expect(within(panel).queryByText(/Wczytywanie|Nie udało się/)).toBeNull();
  });

  it("uses real buttons, so Enter and Space (the keyboard click of a button) open a department", () => {
    render(<MegaMenu departments={DEPARTMENTS} />);
    expect(department("Bieganie").tagName).toBe("BUTTON");
    expect(department("Bieganie").getAttribute("type")).toBe("button");
  });

  it("opens the panel of a department with a click and closes it with the next click", async () => {
    render(<MegaMenu departments={DEPARTMENTS} />);
    fireEvent.click(department("Bieganie"));
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("true");
    const panel = panelOf(department("Bieganie"));
    expect(panel.hidden).toBe(false);
    await within(panel).findByRole("link", { name: "Buty" });
    const links = within(panel).getAllByRole("link");
    expect(links.map((link) => [link.textContent, link.getAttribute("href")])).toEqual([
      ["Wszystko z działu", "/c/bieganie"],
      ["Buty", "/c/bieganie/buty"],
      ["Trailowe", "/c/bieganie/buty/trailowe"],
      ["Odzież", "/c/bieganie/odziez"],
    ]);
    fireEvent.click(department("Bieganie"));
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("false");
    expect(panel.hidden).toBe(true);
  });

  it("opens a department on hover and moves to another one without keeping the first open", () => {
    render(<MegaMenu departments={DEPARTMENTS} />);
    fireEvent.pointerEnter(department("Bieganie"), { pointerType: "mouse" });
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("true");
    fireEvent.pointerEnter(department("Rower"), { pointerType: "mouse" });
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("false");
    expect(department("Rower").getAttribute("aria-expanded")).toBe("true");
    expect(panelOf(department("Bieganie")).hidden).toBe(true);
    expect(panelOf(department("Rower")).hidden).toBe(false);
  });

  it("keeps a department opened by hover open for the click that follows, and closes it with the next click", () => {
    render(<MegaMenu departments={DEPARTMENTS} />);
    fireEvent.pointerEnter(department("Bieganie"), { pointerType: "mouse" });
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("true");
    fireEvent.click(department("Bieganie"));
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("true");
    fireEvent.click(department("Bieganie"));
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("false");
  });

  it("does not open on a touch or pen pointer entering, so the tap opens it once", () => {
    render(<MegaMenu departments={DEPARTMENTS} />);
    fireEvent.pointerEnter(department("Bieganie"), { pointerType: "touch" });
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("false");
    fireEvent.click(department("Bieganie"));
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("true");
  });

  it("switches to another department with a click on it", () => {
    render(<MegaMenu departments={DEPARTMENTS} />);
    fireEvent.click(department("Bieganie"));
    fireEvent.click(department("Rower"));
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("false");
    expect(department("Rower").getAttribute("aria-expanded")).toBe("true");
  });

  it("closes with Escape and returns the focus to the button of the department", async () => {
    render(<MegaMenu departments={DEPARTMENTS} />);
    fireEvent.click(department("Bieganie"));
    const link = await within(panelOf(department("Bieganie"))).findByRole("link", { name: "Buty" });
    act(() => link.focus());
    fireEvent.keyDown(link, { key: "Escape" });
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("false");
    expect(document.activeElement).toBe(department("Bieganie"));
  });

  it("closes with Escape pressed outside the menu (a panel opened by hover, the focus on the body)", () => {
    render(<MegaMenu departments={DEPARTMENTS} />);
    fireEvent.pointerEnter(department("Bieganie"), { pointerType: "mouse" });
    expect(document.activeElement).toBe(document.body);
    fireEvent.keyDown(document.body, { key: "Escape" });
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("false");
    expect(panelOf(department("Bieganie")).hidden).toBe(true);
    expect(document.activeElement).toBe(department("Bieganie"));
  });

  it("closes with Escape but leaves the focus in a field outside the menu", () => {
    render(
      <>
        <MegaMenu departments={DEPARTMENTS} />
        <input aria-label="Pole poza menu" />
      </>,
    );
    fireEvent.pointerEnter(department("Bieganie"), { pointerType: "mouse" });
    const field = screen.getByLabelText("Pole poza menu");
    act(() => field.focus());
    fireEvent.keyDown(field, { key: "Escape" });
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("false");
    expect(document.activeElement).toBe(field);
  });

  it("leaves the menu open when something else already handled Escape", () => {
    render(
      <>
        <MegaMenu departments={DEPARTMENTS} />
        <input aria-label="Pole poza menu" onKeyDown={(event) => event.preventDefault()} />
      </>,
    );
    fireEvent.pointerEnter(department("Bieganie"), { pointerType: "mouse" });
    const field = screen.getByLabelText("Pole poza menu");
    act(() => field.focus());
    fireEvent.keyDown(field, { key: "Escape" });
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("true");
    expect(document.activeElement).toBe(field);
  });

  it("ignores Escape while nothing is open and does not take the focus", () => {
    render(<MegaMenu departments={DEPARTMENTS} />);
    fireEvent.keyDown(document.body, { key: "Escape" });
    expect(document.activeElement).toBe(document.body);
  });

  it("ignores other keys", () => {
    render(<MegaMenu departments={DEPARTMENTS} />);
    fireEvent.click(department("Bieganie"));
    fireEvent.keyDown(department("Bieganie"), { key: "ArrowDown" });
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("true");
  });

  it("closes with a click outside and stays open for a click inside", () => {
    render(
      <>
        <button type="button">Poza menu</button>
        <MegaMenu departments={DEPARTMENTS} />
      </>,
    );
    fireEvent.click(department("Bieganie"));
    fireEvent.mouseDown(panelOf(department("Bieganie")));
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("true");
    fireEvent.mouseDown(screen.getByRole("button", { name: "Poza menu" }));
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("false");
  });

  it("closes when the focus leaves the menu, but not when it moves inside", async () => {
    render(
      <>
        <button type="button">Poza menu</button>
        <MegaMenu departments={DEPARTMENTS} />
      </>,
    );
    fireEvent.click(department("Bieganie"));
    const link = await within(panelOf(department("Bieganie"))).findByRole("link", { name: "Buty" });
    fireEvent.blur(department("Bieganie"), { relatedTarget: link });
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("true");
    fireEvent.blur(link, { relatedTarget: screen.getByRole("button", { name: "Poza menu" }) });
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("false");
  });

  it("closes after a click on a link of the panel (the menu stays mounted across navigation)", () => {
    render(<MegaMenu departments={DEPARTMENTS} />);
    fireEvent.click(department("Bieganie"));
    fireEvent.click(within(panelOf(department("Bieganie"))).getByRole("link", { name: "Wszystko z działu" }));
    expect(department("Bieganie").getAttribute("aria-expanded")).toBe("false");
  });

  describe("narrow screen", () => {
    const menuButton = () => screen.getByRole("button", { name: "Menu" });
    const list = () => document.getElementById(menuButton().getAttribute("aria-controls") ?? "")!;

    it("has a Menu button that shows the list of the departments and, once read, their levels 2 and 3", async () => {
      const release = heldMenu();
      render(<MegaMenu departments={DEPARTMENTS} />);
      expect(menuButton().getAttribute("aria-expanded")).toBe("false");
      expect(list().hidden).toBe(true);
      fireEvent.click(menuButton());
      expect(menuButton().getAttribute("aria-expanded")).toBe("true");
      expect(list().hidden).toBe(false);
      expect(within(list()).getAllByRole("link").map((link) => link.getAttribute("href"))).toEqual(["/c/bieganie", "/c/rower"]);
      // The status comes before the list, so a long list does not push it out of the scrolled box.
      const status = within(list()).getByText("Wczytywanie kategorii…");
      expect(status.compareDocumentPosition(within(list()).getAllByRole("link")[0]) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
      await release(menuTree(TREE));
      expect(within(list()).getAllByRole("link").map((link) => link.getAttribute("href"))).toEqual([
        "/c/bieganie",
        "/c/bieganie/buty",
        "/c/bieganie/buty/trailowe",
        "/c/bieganie/odziez",
        "/c/rower",
        "/c/rower/kaski",
      ]);
    });

    it("closes with Escape and returns the focus to the Menu button", async () => {
      render(<MegaMenu departments={DEPARTMENTS} />);
      fireEvent.click(menuButton());
      const link = await within(list()).findByRole("link", { name: "Kaski" });
      act(() => link.focus());
      fireEvent.keyDown(link, { key: "Escape" });
      expect(menuButton().getAttribute("aria-expanded")).toBe("false");
      expect(document.activeElement).toBe(menuButton());
    });

    it("shows the error with a retry under the departments when the read fails; the retry focuses the first department", async () => {
      const release = heldMenu();
      render(<MegaMenu departments={DEPARTMENTS} />);
      fireEvent.click(menuButton());
      await release(null);
      expect(within(list()).getByText("Nie udało się wczytać kategorii.")).toBeTruthy();
      fireEvent.click(within(list()).getByRole("button", { name: "Spróbuj ponownie" }));
      expect(document.activeElement).toBe(within(list()).getByRole("link", { name: "Bieganie" }));
      expect(loadMenu).toHaveBeenCalledTimes(2);
    });

    it("closes with Escape pressed outside the menu (the button without the focus, as after a click in Safari)", () => {
      render(<MegaMenu departments={DEPARTMENTS} />);
      fireEvent.click(menuButton());
      expect(document.activeElement).toBe(document.body);
      fireEvent.keyDown(document.body, { key: "Escape" });
      expect(menuButton().getAttribute("aria-expanded")).toBe("false");
      expect(document.activeElement).toBe(menuButton());
    });

    it("closes after a click on a link", async () => {
      render(<MegaMenu departments={DEPARTMENTS} />);
      fireEvent.click(menuButton());
      fireEvent.click(await within(list()).findByRole("link", { name: "Kaski" }));
      expect(menuButton().getAttribute("aria-expanded")).toBe("false");
    });
  });
});
