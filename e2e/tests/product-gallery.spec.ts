import AxeBuilder from "@axe-core/playwright";
import { expect, test, type Locator, type Page } from "@playwright/test";
import { expectTabOrderIsVisualOrder, focusablesInDomOrder } from "../support/focus-order";
import { mainPrice, productPath } from "../support/product-path";
import { urls } from "../support/urls";


// The gallery and the enlargement of the product page (VISUAL-DESIGN-8). Demo data (apps/api/fixtures): the skis have
// three photos (VISUAL-DESIGN-11), the shoes one and the bottle none.
const SKIS = { name: "Narty skiturowe Stavro Grań 95" };

const PHONE = { width: 375, height: 812 };
const DESKTOP = { width: 1440, height: 900 };

const strip = (page: Page) => page.getByRole("group", { name: "Zdjęcia produktu" });
const dialog = (page: Page) => page.getByRole("dialog", { name: SKIS.name });
const scrollWidth = (page: Page): Promise<number> => page.evaluate(() => document.documentElement.scrollWidth);

/** Opens the product page of the skis (its address has the public id the database gave the product, read from the API). */
async function openProduct(page: Page): Promise<void> {
  await page.goto(await productPath(page.context().request, SKIS.name));
  await expect(page.getByRole("heading", { level: 1 })).toBeVisible();
}

// The current thumbnail is marked only after hydration (the arrows are not shown on a touch screen).
async function waitForHydration(page: Page): Promise<void> {
  await expect(page.getByRole("list", { name: "Miniatury zdjęć" }).first().locator('[aria-current="true"]')).toHaveCount(1);
}


/**
 * A swipe of a finger over the element: real touch events (CDP `Input.dispatchTouchEvent`), so the browser scrolls the
 * strip by itself, as it does for a finger. `Input.synthesizeScrollGesture` with `gestureSourceType: "touch"` moves nothing
 * in the headless Chromium of this stack (and with `default` it sends mouse wheel events, not touch), so it cannot be used.
 *
 * The gesture does not depend on the speed of the machine: the finger moves three quarters of the photo and rests before
 * it lifts, and every event carries its own time. The strip then snaps to the neighbour by its position alone, with no
 * fling. A shorter swipe that lifted while moving left the outcome to the speed the browser computed from the arrival of
 * the events: under CPU load the strip stopped short of the middle and snapped back.
 */
async function swipe(page: Page, target: Locator, direction: "next" | "previous"): Promise<void> {
  const box = (await target.boundingBox())!;
  const y = Math.round(box.y + box.height / 2);
  // Starts away from the arrow buttons (they are not inside the strip, so a finger on them does not scroll it).
  const from = Math.round(box.x + box.width * (direction === "next" ? 0.9 : 0.1));
  const step = Math.round((box.width * 0.75) / 10) * (direction === "next" ? -1 : 1);
  // Registered before the gesture: `scrollend` fires once the scroll, snap animation included, has finished.
  const scrolled = target.evaluate((el) => new Promise<void>((resolve) => el.addEventListener("scrollend", () => resolve(), { once: true })));
  const cdp = await page.context().newCDPSession(page);
  // Seconds since the epoch, as `Input.dispatchTouchEvent` takes them: a move every 16 ms, then 300 ms at rest.
  const start = Date.now() / 1000;
  await cdp.send("Input.dispatchTouchEvent", { type: "touchStart", touchPoints: [{ x: from, y }], timestamp: start });
  for (let move = 1; move <= 10; move++) {
    await cdp.send("Input.dispatchTouchEvent", { type: "touchMove", touchPoints: [{ x: from + move * step, y }], timestamp: start + move * 0.016 });
    await page.waitForTimeout(16);
  }
  await page.waitForTimeout(300);
  await cdp.send("Input.dispatchTouchEvent", { type: "touchEnd", touchPoints: [], timestamp: start + 10 * 0.016 + 0.3 });
  await cdp.detach();
  await scrolled;
}
/** The gallery: the grandparent of the strip (the strip is in the stage, the stage is next to the thumbnails). */
const gallery = (page: Page): Locator => strip(page).locator("xpath=../..");

test.describe("the order of the gallery is the same in the document and on the screen", () => {
  for (const [name, viewport, thumbnailsFirst] of [["desktop", DESKTOP, true], ["phone", PHONE, false]] as const) {
    test(`at ${viewport.width} px the ${thumbnailsFirst ? "thumbnails come before the strip" : "strip comes before the thumbnails"} in the document and on the screen, and Tab follows`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await openProduct(page);
      await waitForHydration(page);
      const labels = await expectTabOrderIsVisualOrder(page, gallery(page));
      const thumbs = labels.filter((label) => label.startsWith("a:Pokaż zdjęcie"));
      expect(thumbs, `${name}: only the visible list of the thumbnails is focusable`).toHaveLength(3);
      const firstThumb = labels.findIndex((label) => label.startsWith("a:Pokaż zdjęcie"));
      const firstPhoto = labels.findIndex((label) => label.startsWith("button:Powiększ"));
      expect(firstThumb < firstPhoto).toBe(thumbnailsFirst);

      // Where they are: the thumbnails left of the strip from `lg`, under it below `lg`.
      const thumbBox = (await page.getByRole("list", { name: "Miniatury zdjęć" }).boundingBox())!;
      const stripBox = (await strip(page).boundingBox())!;
      if (thumbnailsFirst) expect(thumbBox.x + thumbBox.width).toBeLessThanOrEqual(stripBox.x + 1);
      else expect(thumbBox.y).toBeGreaterThanOrEqual(stripBox.y + stripBox.height - 1);
      expect(await focusablesInDomOrder(gallery(page))).toHaveLength(labels.length);
    });

  }
});

test.describe("on a desktop", () => {
  test.use({ viewport: DESKTOP });

  test("the position of the name and of „Do koszyka” is the same without JavaScript and after hydration, and hydration reports no error", async ({ page, browser }) => {
    const errors: string[] = [];
    page.on("console", (message) => {
      if (message.type() === "error" || message.type() === "warning") errors.push(message.text());
    });
    page.on("pageerror", (error) => errors.push(error.message));

    const plain = await browser.newContext({ viewport: DESKTOP, javaScriptEnabled: false, locale: "pl-PL" });
    const plainPage = await plain.newPage();
    await plainPage.goto(`${urls.store}${await productPath(plain.request, SKIS.name)}`);
    const boxes = async (target: Page) => ({
      heading: await target.getByRole("heading", { level: 1 }).boundingBox(),
      buy: await target.getByRole("button", { name: "Do koszyka" }).boundingBox(),
      price: await mainPrice(target).boundingBox(),
    });
    const before = await boxes(plainPage);
    await plain.close();

    await openProduct(page);
    await waitForHydration(page);
    const after = await boxes(page);
    expect(before.heading).not.toBeNull();
    for (const key of ["heading", "buy", "price"] as const) {
      expect(Math.abs(after[key]!.x - before[key]!.x), `${key} x`).toBeLessThan(1);
      expect(Math.abs(after[key]!.y - before[key]!.y), `${key} y`).toBeLessThan(1);
      expect(Math.abs(after[key]!.height - before[key]!.height), `${key} height`).toBeLessThan(1);
    }
    expect(errors.filter((text) => /hydrat/i.test(text))).toEqual([]);
  });

  test("axe finds no serious or critical violation on the product page, also with the enlargement open", async ({ page }) => {
    await openProduct(page);
    await waitForHydration(page);
    const audit = async () => {
      const results = await new AxeBuilder({ page }).withTags(["wcag2a", "wcag2aa", "wcag21a", "wcag21aa", "wcag22aa"]).analyze();
      return results.violations.filter((violation) => violation.impact === "serious" || violation.impact === "critical").map((violation) => `${violation.id}: ${violation.nodes.map((node) => node.target.join(" ")).join(" | ")}`);
    };
    expect(await audit()).toEqual([]);
    await page.getByRole("button", { name: /^Powiększ zdjęcie 1 z 3/ }).click();
    await expect(dialog(page)).toBeVisible();
    await dialog(page).locator("img").first().evaluate((img: HTMLImageElement) => img.decode());
    expect(await audit()).toEqual([]);
  });
});

test.describe("on a phone", () => {
  // A touch device at 375 px with the densest screen (DPR 3): the largest file the page may ask for is the widest it needs.
  test.use({ viewport: PHONE, hasTouch: true, isMobile: true, deviceScaleFactor: 3 });

  test("a swipe in the strip changes the photo; no arrows over it; no horizontal scroll; the target of every control is at least 44 px", async ({ page }) => {
    await openProduct(page);
    await waitForHydration(page);
    const counter = page.getByText(/^\d \/ 3$/).first();
    await expect(counter).toHaveText("1 / 3");

    await swipe(page, strip(page), "next");
    await expect(counter).toHaveText("2 / 3");
    await expect(page.getByRole("list", { name: "Miniatury zdjęć" }).getByRole("link").nth(1)).toHaveAttribute("aria-current", "true");
    await swipe(page, strip(page), "previous");
    await expect(counter).toHaveText("1 / 3");

    expect(await scrollWidth(page)).toBeLessThanOrEqual(PHONE.width);
    // The arrows would take the swipe of the finger that starts on them (#372): a touch screen changes the photo by a swipe or a thumbnail.
    await expect(page.getByRole("button", { name: "Następne zdjęcie" })).toHaveCount(0);
    const targets = [
      ...(await page.getByRole("list", { name: "Miniatury zdjęć" }).getByRole("link").all()),
      page.getByRole("button", { name: /^Powiększ zdjęcie 1 z 3/ }),
      page.getByRole("button", { name: "Do koszyka" }),
    ];
    for (const target of targets) {
      const box = (await target.boundingBox())!;
      expect(box.width).toBeGreaterThanOrEqual(44);
      expect(box.height).toBeGreaterThanOrEqual(44);
    }
  });

  // #1415: the sr-only live region of a tile in the „Podobne produkty” rail widened the page, so the shelf must be on it.
  for (const width of [320, 375]) {
    test(`the page with the similar products shelf does not scroll sideways at ${width} px`, async ({ page }) => {
      await page.setViewportSize({ width, height: PHONE.height });
      await openProduct(page);
      const shelf = page.getByTestId("similar-products");
      await expect(shelf.getByRole("listitem").first()).toBeAttached();
      await shelf.scrollIntoViewIfNeeded();
      expect(await scrollWidth(page)).toBeLessThanOrEqual(width);
    });
  }

  test("the enlargement: a swipe changes the photo, it never downloads the 2560 px file, and it fits the screen", async ({ page }) => {
    const requested: string[] = [];
    page.on("request", (request) => requested.push(request.url()));
    await openProduct(page);
    await waitForHydration(page);
    await page.getByRole("button", { name: /^Powiększ zdjęcie 1 z 3/ }).tap();
    await expect(dialog(page)).toBeVisible();
    const counter = dialog(page).getByText(/^\d \/ 3$/);
    await expect(counter).toHaveText("1 / 3");

    const zoomStrip = dialog(page).getByRole("group", { name: "Powiększone zdjęcia" });
    await swipe(page, zoomStrip, "next");
    await expect(counter).toHaveText("2 / 3");
    await swipe(page, zoomStrip, "next");
    await expect(counter).toHaveText("3 / 3");
    await dialog(page).locator("img").nth(2).evaluate((img: HTMLImageElement) => img.decode());

    expect(await scrollWidth(page)).toBeLessThanOrEqual(PHONE.width);
    const zoomed = requested.filter((url) => /rs:fit:\d+:0/.test(url));
    expect(zoomed.length).toBeGreaterThan(0);
    expect(zoomed.filter((url) => url.includes("rs:fit:2560:0") || url.includes("rs:fit:1920:0"))).toEqual([]);
    // The photo on the screen (the third one) fits the window whole.
    const box = (await dialog(page).locator("img").nth(2).boundingBox())!;
    expect(box.x).toBeGreaterThanOrEqual(0);
    expect(box.x + box.width).toBeLessThanOrEqual(PHONE.width);
    expect(box.y + box.height).toBeLessThanOrEqual(PHONE.height);

    await dialog(page).getByRole("button", { name: "Zamknij" }).tap();
    await expect(dialog(page)).toBeHidden();
  });
});
