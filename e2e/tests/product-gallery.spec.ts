import AxeBuilder from "@axe-core/playwright";
import { expect, test, type Locator, type Page } from "@playwright/test";
import { expectTabOrderIsVisualOrder, focusablesInDomOrder } from "../support/focus-order";
import { urls } from "../support/urls";

// The gallery and the enlargement of the product page (VISUAL-DESIGN-8). Demo data (apps/api/fixtures): the skis have
// three photos (VISUAL-DESIGN-11), the shoes one and the bottle none.
const SKIS = { name: "Narty skiturowe Stavro Grań 95", path: "/p/narty-skiturowe-stavro-gran-95" };

const PHONE = { width: 375, height: 812 };
const DESKTOP = { width: 1440, height: 900 };

const strip = (page: Page) => page.getByRole("group", { name: "Zdjęcia produktu" });
const dialog = (page: Page) => page.getByRole("dialog", { name: SKIS.name });

/** The page is hydrated when the buttons that only JavaScript adds are there. */
async function openProduct(page: Page, path = SKIS.path): Promise<void> {
  await page.goto(path);
  await expect(page.getByRole("heading", { level: 1 })).toBeVisible();
}

async function waitForHydration(page: Page): Promise<void> {
  await expect(page.getByRole("button", { name: "Następne zdjęcie" }).first()).toBeVisible();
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
    await plainPage.goto(`${urls.store}${SKIS.path}`);
    const boxes = async (target: Page) => ({
      heading: await target.getByRole("heading", { level: 1 }).boundingBox(),
      buy: await target.getByRole("button", { name: "Do koszyka" }).boundingBox(),
      price: await target.getByTestId("price").boundingBox(),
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

