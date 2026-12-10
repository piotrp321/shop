import AxeBuilder from "@axe-core/playwright";
import { expect, test, type Locator, type Page } from "@playwright/test";
import { gridTiles } from "../support/listing";

// The entrance of the blocks is tied to the scroll (`anim-fade-up`): a block below the view is transparent until it
// comes in, so axe would measure the contrast of a frame of the motion. These checks look at the page at rest.
test.use({ contextOptions: { reducedMotion: "reduce" } });

// The variant choice on the tile and the listing pages in the direction „Granit” (VISUAL-DESIGN-7).

// Demo data (apps/api/fixtures/catalog.yaml): Kajaki have one axis (Kolor); the road shoes Tarvik Asfalt 200 have two
// (Kolor × Rozmiar: 2 colours × 7 sizes = 14 variants).
const KAYAKS_PATH = "/sporty-wodne/kajaki";

const PHONE = { width: 375, height: 812 };
const DESKTOP = { width: 1440, height: 900 };

const scrollWidth = (page: Page): Promise<number> => page.evaluate(() => document.documentElement.scrollWidth);

/**
 * The first tile of the grid that offers a choice (it has „Wybierz wariant”), or the one of the product `name`. The tile is
 * found once and then by its name, because after the click it no longer has that button.
 */
async function choiceTile(page: Page, name?: string): Promise<Locator> {
  const tiles = name === undefined ? gridTiles(page) : gridTiles(page).filter({ has: page.getByRole("heading", { name, exact: true }) });
  const first = tiles.filter({ has: page.getByRole("button", { name: "Wybierz wariant" }) }).first();
  const productName = (await first.getByRole("heading").innerText()).trim();
  return gridTiles(page).filter({ has: page.getByRole("heading", { name: productName, exact: true }) });
}

test.describe("listing pages", () => {
  for (const [name, path] of [
    ["a category page", KAYAKS_PATH],
    ["the search", "/szukaj/kajak"],
  ] as const) {
    for (const viewport of [DESKTOP, PHONE]) {
      test(`axe finds no serious or critical violation on ${name} at ${viewport.width} px, also with a tile expanded, and the page does not scroll sideways`, async ({ page }) => {
        await page.setViewportSize(viewport);
        await page.goto(path);
        await expect(page.getByRole("heading", { level: 1 })).toBeVisible();
        await expect(page.getByTestId("product-grid")).toBeVisible();
        await page.evaluate(() => document.fonts.ready);
        const serious = async () =>
          (await new AxeBuilder({ page }).exclude("nextjs-portal").analyze()).violations
            .filter((violation) => violation.impact === "serious" || violation.impact === "critical")
            .map((violation) => `${violation.id}: ${violation.nodes.map((node) => node.target.join(" ")).join(", ")}`);
        expect(await serious()).toEqual([]);
        expect(await scrollWidth(page)).toBeLessThanOrEqual(viewport.width);

        const tile = await choiceTile(page);
        await tile.getByRole("button", { name: "Wybierz wariant" }).click();
        await tile.locator("input[type=radio]:not([disabled])").first().check();
        expect(await serious()).toEqual([]);
        expect(await scrollWidth(page)).toBeLessThanOrEqual(viewport.width);
      });
    }
  }
});
