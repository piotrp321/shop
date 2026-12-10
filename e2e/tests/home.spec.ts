import AxeBuilder from "@axe-core/playwright";
import { expect, test, type Page } from "@playwright/test";

// The entrance of the blocks is tied to the scroll (`anim-fade-up`): a block below the view is transparent until it
// comes in, so axe would measure the contrast of a frame of the motion. These checks look at the page at rest.
test.use({ contextOptions: { reducedMotion: "reduce" } });

// The home page of the template (docs/features/store-design/spec.md): the board with the hero, the departments in circles
// and in cards, then the listing.

const DEPARTMENTS = ["Bieganie", "Fitness", "Rower", "Sporty drużynowe", "Sporty wodne", "Sporty zimowe", "Turystyka"];
const PHONE = { width: 375, height: 812 };
const DESKTOP = { width: 1440, height: 900 };
const HERO_TITLE = "Sprzęt na każdy szlak";

const scrollWidth = (page: Page): Promise<number> => page.evaluate(() => document.documentElement.scrollWidth);
const tiles = (page: Page) => page.getByRole("region", { name: "Działy", exact: true });

test.describe("the default state of /", () => {
  for (const path of ["/", "/?utm_source=x", "/1", "/?sort=nazwa"]) {
    test(`${path} has the hero with one h1 and a card of every department, the listing under them`, async ({ page }) => {
      await page.goto(path);
      await expect(page.getByRole("heading", { level: 1 })).toHaveText("Sprzęt na każdy szlak");
      await expect(page.getByRole("heading", { level: 1 })).toHaveCount(1);
      await expect(page.getByRole("link", { name: "Zobacz Turystykę" })).toHaveAttribute("href", "/turystyka");
      await expect(tiles(page).getByRole("heading", { level: 3 })).toHaveText(DEPARTMENTS);
      await expect(tiles(page).getByRole("heading", { name: "Rower" }).getByRole("link")).toHaveAttribute("href", "/rower");
      await expect(page.getByRole("heading", { level: 2, name: "Wszystkie produkty", exact: true })).toBeVisible();
      await expect(page.getByTestId("product-grid").getByRole("heading", { level: 3 }).first()).toBeVisible();
      await expect(page.getByRole("navigation", { name: "Działy w skrócie" }).getByRole("link")).toHaveCount(DEPARTMENTS.length);
      await expect(page.getByTestId("product-grid").getByRole("heading", { level: 2 })).toHaveCount(0);
    });
  }

  for (const path of ["/2", "/?sort=cena-rosnaco", "/?sort=nazwa&dostepne=1"]) {
    test(`${path} is only the listing: h1 „Wszystkie produkty”, no hero, no tiles`, async ({ page }) => {
      await page.goto(path);
      await expect(page.getByRole("heading", { level: 1 })).toHaveText("Wszystkie produkty");
      await expect(page.getByRole("heading", { level: 1 })).toHaveCount(1);
      await expect(tiles(page)).toHaveCount(0);
      await expect(page.getByRole("link", { name: "Zobacz Turystykę" })).toHaveCount(0);
      await expect(page.getByTestId("product-grid").getByRole("heading", { level: 2 }).first()).toBeVisible();
    });
  }

  test("a department card leads to its category page", async ({ page }) => {
    await page.goto("/");
    await tiles(page).getByRole("heading", { name: "Fitness" }).getByRole("link").click();
    await expect(page).toHaveURL(/\/fitness$/);
    await expect(page.getByRole("heading", { level: 1 })).toHaveText("Fitness");
  });

  for (const viewport of [DESKTOP, { width: 1024, height: 768 }, { width: 768, height: 1024 }, PHONE, { width: 320, height: 640 }]) {
    test(`axe finds no serious or critical violation at ${viewport.width} px and the page does not scroll sideways`, async ({ page }) => {
      await page.setViewportSize(viewport);
      await page.goto("/");
      await expect(page.getByRole("heading", { level: 1 })).toBeVisible();
      await expect(page.getByTestId("product-grid")).toBeVisible();
      await page.evaluate(() => document.fonts.ready);
      const results = await new AxeBuilder({ page }).exclude("nextjs-portal").analyze();
      const serious = results.violations.filter((violation) => violation.impact === "serious" || violation.impact === "critical");
      expect(serious.map((violation) => `${violation.id}: ${violation.nodes.map((node) => node.target.join(" ")).join(", ")}`)).toEqual([]);
      expect(await scrollWidth(page)).toBeLessThanOrEqual(viewport.width);
      // The hero clips what does not fit: its links stay whole inside it.
      const hero = (await page.getByRole("region", { name: HERO_TITLE }).boundingBox())!;
      for (const name of ["Zobacz Turystykę", "Wszystkie produkty"]) {
        const link = (await page.getByRole("region", { name: HERO_TITLE }).getByRole("link", { name }).boundingBox())!;
        expect(link.x >= hero.x && link.x + link.width <= hero.x + hero.width && link.y + link.height <= hero.y + hero.height, name).toBe(true);
      }
    });
  }
});
