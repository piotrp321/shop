// @vitest-environment jsdom
import { act, cleanup, fireEvent, render, screen, within } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

vi.mock("@/api/client", () => ({ loadMenu: vi.fn() }));

import { loadMenu } from "@/api/client";
import { DepartmentsMenu } from "./DepartmentsMenu";
import { TREE } from "./fixtures";
import { announcePanel } from "./header-panels";
import { menuDepartments, menuTree } from "./menu";

const DEPARTMENTS = menuDepartments(TREE);

beforeEach(() => {
  vi.mocked(loadMenu).mockResolvedValue(menuTree(TREE));
});

afterEach(() => {
  cleanup();
  vi.mocked(loadMenu).mockReset();
});

const button = () => screen.getByRole("button", { name: "Wszystkie działy" });
const panel = () => document.getElementById(button().getAttribute("aria-controls") ?? "")!;
const live = () => document.querySelector<HTMLElement>("[aria-live]")!;

async function open() {
  render(
    <>
      <DepartmentsMenu departments={DEPARTMENTS} />
      <button type="button">Elsewhere</button>
    </>,
  );
  await act(async () => fireEvent.click(button()));
}

describe("DepartmentsMenu", () => {
  it("is a closed button with the departments in the HTML of its panel, and reads nothing before it opens", () => {
    render(<DepartmentsMenu departments={DEPARTMENTS} />);
    expect(button().getAttribute("aria-expanded")).toBe("false");
    expect(panel().hidden).toBe(true);
    expect([...panel().firstElementChild!.children].map((row) => row.querySelector("a")!.getAttribute("href"))).toEqual(["/bieganie", "/rower"]);
    expect(loadMenu).not.toHaveBeenCalled();
  });

  it("opens on a click, reads levels 2 and 3 once and shows those of the first department with „Wszystko z działu”", async () => {
    await open();
    expect(button().getAttribute("aria-expanded")).toBe("true");
    expect(panel().hidden).toBe(false);
    const links = within(panel())
      .getAllByRole("link")
      .map((link) => [link.textContent, link.getAttribute("href")]);
    expect(links).toEqual([
      ["Bieganie", "/bieganie"],
      ["Wszystko z działu", "/bieganie"],
      ["Buty", "/bieganie/buty"],
      ["Trailowe", "/bieganie/buty/trailowe"],
      ["Odzież", "/bieganie/odziez"],
      ["Rower", "/rower"],
    ]);
    fireEvent.click(button());
    await act(async () => fireEvent.click(button()));
    expect(loadMenu).toHaveBeenCalledTimes(1);
  });

  it("shows the levels of the department under the focus or the pointer, which follow its link in the tab order", async () => {
    await open();
    fireEvent.focus(within(panel()).getByRole("link", { name: "Rower" }));
    expect(within(panel()).queryByRole("link", { name: "Buty" })).toBeNull();
    const rower = within(panel()).getByRole("link", { name: "Rower" });
    expect(rower.compareDocumentPosition(within(panel()).getByRole("link", { name: "Kaski" })) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    fireEvent.pointerEnter(within(panel()).getByRole("link", { name: "Bieganie" }));
    expect(within(panel()).getByRole("link", { name: "Buty" })).toBeTruthy();
  });

  it("says in the live region that the levels are loading, then that they failed, with a retry that reads again", async () => {
    let release: (tree: ReturnType<typeof menuTree> | null) => void = () => {};
    vi.mocked(loadMenu).mockImplementation(() => new Promise((resolve) => (release = resolve)));
    await open();
    expect(live().textContent).not.toBe("");
    const loading = live().textContent;
    await act(async () => release(null));
    expect(live().textContent).not.toBe(loading);
    fireEvent.focus(within(panel()).getByRole("link", { name: "Rower" }));
    vi.mocked(loadMenu).mockResolvedValue(menuTree(TREE));
    await act(async () => fireEvent.click(within(panel()).getByRole("button", { name: "Spróbuj ponownie" })));
    expect(loadMenu).toHaveBeenCalledTimes(2);
    // The focus stays in the flyout of the same department, on its „Wszystko z działu”.
    expect(document.activeElement?.textContent).toBe("Wszystko z działu");
    expect(document.activeElement?.getAttribute("href")).toBe("/rower");
    expect(within(panel()).getByRole("link", { name: "Kaski" })).toBeTruthy();
  });

  it("closes on Escape and gives the focus back to the button", async () => {
    await open();
    within(panel()).getByRole("link", { name: "Rower" }).focus();
    fireEvent.keyDown(document, { key: "Escape" });
    expect(button().getAttribute("aria-expanded")).toBe("false");
    expect(document.activeElement).toBe(button());
  });

  it("closes when the focus leaves it (#202), on a click outside, on a link and when another panel of the header opens", async () => {
    await open();
    fireEvent.blur(button(), {
      relatedTarget: screen.getByRole("button", { name: "Elsewhere" }),
    });
    expect(button().getAttribute("aria-expanded")).toBe("false");

    fireEvent.click(button());
    fireEvent.mouseDown(document.body);
    expect(button().getAttribute("aria-expanded")).toBe("false");

    fireEvent.click(button());
    fireEvent.click(within(panel()).getByRole("link", { name: "Buty" }));
    expect(button().getAttribute("aria-expanded")).toBe("false");

    fireEvent.click(button());
    act(() => announcePanel("search"));
    expect(button().getAttribute("aria-expanded")).toBe("false");
  });
});
