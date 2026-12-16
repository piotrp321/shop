import { expect, type Locator, type Page } from "@playwright/test";

/** The window sizes of the panel tests: the widest layout, the tablet and the phone, and the reflow width of WCAG 1.4.10. */
export const viewports = {
  desktop: { width: 1280, height: 720 },
  tablet: { width: 768, height: 1024 },
  phone: { width: 375, height: 812 },
  reflow: { width: 320, height: 640 },
} as const;

/** The rule set used for the panel (WCAG 2.2 AA) minus `PANEL_DISABLED_RULES`. */
export const WCAG_TAGS = ["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"];

/** Axe rules disabled for the panel: it does not have to meet WCAG contrast (docs/adr/ui-reference-templates.md). */
export const PANEL_DISABLED_RULES = ["color-contrast"];

/** Waits until the fonts are loaded and the animations of dialogs, drawers and menus are over, so a measurement sees the final state. */
export async function settle(page: Page): Promise<void> {
  await page.evaluate(async () => {
    await document.fonts.ready;
    await Promise.all(document.getAnimations().map((animation) => animation.finished.catch(() => undefined)));
  });
}

/** Does the document scroll sideways? Both numbers are given, so a failure shows by how much. */
export const documentWidths = (page: Page): Promise<{ scrollWidth: number; clientWidth: number }> =>
  page.evaluate(() => ({ scrollWidth: document.documentElement.scrollWidth, clientWidth: document.documentElement.clientWidth }));

/** The box of an element in the window; the sides are compared with the width of the window by the caller. */
export async function boxOf(locator: Locator): Promise<{ x: number; width: number; right: number }> {
  const box = await locator.boundingBox();
  expect(box, "the element has a box").not.toBeNull();
  return { x: box!.x, width: box!.width, right: box!.x + box!.width };
}

/** The element lies in the window from side to side. */
export async function expectWithinWidth(locator: Locator, windowWidth: number, what: string): Promise<void> {
  const { x, right } = await boxOf(locator);
  expect(x, `${what}: the left edge is in the window`).toBeGreaterThanOrEqual(0);
  expect(right, `${what}: the right edge is in the window (${windowWidth} px)`).toBeLessThanOrEqual(windowWidth + 0.5);
}

const FOCUSABLE = 'a[href], button, input:not([type="hidden"]), select, textarea, summary, [tabindex]';

/**
 * WCAG 1.4.10 for the part of the screen under `root` (the whole page when it is null, otherwise a window): every
 * control (links, buttons, fields, scrolling regions) is reached by the Tab key and is wholly in the window once it is
 * scrolled into view (`scrollIntoView`, which also scrolls the region of a table), and not hidden under another element
 * (the sticky bar of the form, the top bar). Returns the number of controls.
 */
export async function expectControlsReachable(page: Page, root: Locator | null): Promise<number> {
  const container = root ?? page.locator("body");
  const total = await container.evaluate((element, selector) => {
    let n = 0;
    for (const item of element.querySelectorAll<HTMLElement>(selector)) {
      delete item.dataset.reflowN;
      // The container of a tree is a stop of the roving tabindex that passes the focus to its node at once: its nodes are the controls.
      if (item.getAttribute("role") === "tree") continue;
      if (item.tabIndex >= 0 && !(item as HTMLButtonElement).disabled && item.checkVisibility({ checkVisibilityCSS: true })) item.dataset.reflowN = String(n++);
    }
    return n;
  }, FOCUSABLE);
  expect(total, "the screen has controls").toBeGreaterThan(0);

  if (root === null) {
    await page.evaluate(() => {
      (document.activeElement as HTMLElement | null)?.blur();
      window.scrollTo(0, 0);
    });
  } else {
    // A window moves the focus inside itself when it opens; the walk starts there.
    await expect.poll(() => root.evaluate((element) => element.contains(document.activeElement))).toBe(true);
  }

  // A date and time field is a control of several stops of the Tab key (its parts and the button of the calendar: 7 in Chromium).
  const dateFields = await container.evaluate((element) => element.querySelectorAll('input[type^="date"], input[type="time"]').length);
  const visited = new Set<number>();
  const problems: string[] = [];
  for (let step = 0; step < total + 12 + 6 * dateFields && visited.size < total; step++) {
    await page.keyboard.press("Tab");
    const state = await page.evaluate(() => {
      const item = document.activeElement as HTMLElement | null;
      // A group of radio buttons hands the focus to the item it contains (its roving focus: the group is a stop of the Tab
      // key, the browser lands on its current item, which was not a stop before): it is reached with that item.
      const owner = (item?.parentElement?.closest("[role=radiogroup][data-reflow-n]") as HTMLElement | null)?.dataset.reflowN;
      if (item === null || (item.dataset.reflowN === undefined && owner === undefined)) return null;
      item.scrollIntoView({ block: "center", inline: "center" });
      const rect = item.getBoundingClientRect();
      const hit = document.elementFromPoint(rect.left + rect.width / 2, rect.top + rect.height / 2);
      // The tooltip of the focused button is placed before the scroll moved the button (it follows a frame later) and goes
      // away with the focus (WCAG 1.4.13), so it is not another element that covers the control.
      const tooltip = hit?.closest("[data-reka-popper-content-wrapper]")?.querySelector("[role=tooltip]") != null;
      const label = `${item.tagName.toLowerCase()}:${(item.getAttribute("aria-label") || item.innerText || item.getAttribute("name") || "").trim().replace(/\s+/g, " ").slice(0, 40)}`;
      return {
        n: Number(item.dataset.reflowN ?? owner),
        ownerN: owner === undefined ? null : Number(owner),
        label,
        // A scrolling region (a table in its card) is taller than the window by design: it is checked from side to side only.
        inWindow: rect.left >= -0.5 && rect.right <= innerWidth + 0.5 && (rect.height > innerHeight || (rect.top >= -0.5 && rect.bottom <= innerHeight + 0.5)),
        rect: `${Math.round(rect.left)}..${Math.round(rect.right)} x ${Math.round(rect.top)}..${Math.round(rect.bottom)}`,
        covered: rect.height > innerHeight || tooltip ? false : hit === null || !(item.contains(hit) || hit.contains(item)),
      };
    });
    if (state === null) continue;
    // The tooltip of the focused control (it names the control by its `aria-describedby` once it is open and placed) wraps and fits
    // the window by itself (#576); a tooltip cut off at the edge hides the name that the button shows only there.
    const tooltip = await page.evaluate(async () => {
      // The tooltip opens a moment after the focus, so the wait comes before the control is asked for it.
      await new Promise((resolve) => setTimeout(resolve, 120));
      const id = document.activeElement?.getAttribute("aria-describedby");
      if (!id) return null;
      const box = document.getElementById(id)?.closest("[data-reka-popper-content-wrapper]")?.getBoundingClientRect();
      return box && box.width > 0 && (box.left < -0.5 || box.right > innerWidth + 0.5) ? `${Math.round(box.left)}..${Math.round(box.right)}` : null;
    });
    if (tooltip !== null) problems.push(`${state.label}: its tooltip is not wholly in the window (${tooltip})`);
    if (visited.has(state.n)) continue;
    visited.add(state.n);
    if (state.ownerN !== null) visited.add(state.ownerN);
    if (!state.inWindow) problems.push(`${state.label} is not wholly in the window (${state.rect})`);
    if (state.covered) problems.push(`${state.label} is covered by another element`);
  }
  const missed = await container.evaluate((element, [selector, seen]) => {
    const seenSet = new Set(seen as number[]);
    return [...element.querySelectorAll<HTMLElement>(selector as string)]
      .filter((item) => item.dataset.reflowN !== undefined && !seenSet.has(Number(item.dataset.reflowN)))
      .map((item) => `${item.tagName.toLowerCase()}:${(item.getAttribute("aria-label") || item.innerText || "").trim().replace(/\s+/g, " ").slice(0, 40)}`);
  }, [FOCUSABLE, [...visited]] as const);
  expect(missed, "every control is reached by the Tab key").toEqual([]);
  expect(problems, "every control is wholly visible after scrolling to it").toEqual([]);
  return total;
}

