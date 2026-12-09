import AxeBuilder from "@axe-core/playwright";
import { expect, test, type Page } from "@playwright/test";

// The home page of the visual direction (VISUAL-DESIGN-6): hero, department tiles and responsive marketing photos.

const DEPARTMENTS = ["Bieganie", "Fitness", "Rower", "Sporty drużynowe", "Sporty wodne", "Sporty zimowe", "Turystyka"];
const PHONE = { width: 375, height: 812 };
const DESKTOP = { width: 1440, height: 900 };

const scrollWidth = (page: Page): Promise<number> => page.evaluate(() => document.documentElement.scrollWidth);
const tiles = (page: Page) => page.getByRole("region", { name: "Działy sklepu" });

test.describe("the default state of /", () => {
  for (const path of ["/", "/?utm_source=x", "/?page=1", "/?sort=nazwa"]) {
    test(`${path} has the hero with one h1 and a tile of every department, the listing under them`, async ({ page }) => {
      await page.goto(path);
      await expect(page.getByRole("heading", { level: 1 })).toHaveText("Sprzęt na każdy szlak");
      await expect(page.getByRole("heading", { level: 1 })).toHaveCount(1);
      await expect(page.getByRole("link", { name: "Zobacz Turystykę" })).toHaveAttribute("href", "/c/turystyka");
      await expect(tiles(page).getByRole("heading", { level: 2 })).toHaveText(DEPARTMENTS);
      await expect(tiles(page).getByRole("link", { name: "Rower" })).toHaveAttribute("href", "/c/rower");
      await expect(page.getByRole("heading", { level: 2, name: "Wszystkie produkty", exact: true })).toBeVisible();
      await expect(page.getByTestId("product-grid").getByRole("heading", { level: 3 }).first()).toBeVisible();
      await expect(page.getByTestId("product-grid").getByRole("heading", { level: 2 })).toHaveCount(0);
    });
  }

  for (const path of ["/?page=2", "/?sort=cena-rosnaco", "/?sort=nazwa&dostepne=1"]) {
    test(`${path} is only the listing: h1 „Wszystkie produkty”, no hero, no tiles`, async ({ page }) => {
      await page.goto(path);
      await expect(page.getByRole("heading", { level: 1 })).toHaveText("Wszystkie produkty");
      await expect(page.getByRole("heading", { level: 1 })).toHaveCount(1);
      await expect(tiles(page)).toHaveCount(0);
      await expect(page.getByRole("link", { name: "Zobacz Turystykę" })).toHaveCount(0);
      await expect(page.getByTestId("product-grid").getByRole("heading", { level: 2 }).first()).toBeVisible();
    });
  }

  test("a department tile leads to its category page", async ({ page }) => {
    await page.goto("/");
    await tiles(page).getByRole("link", { name: "Fitness" }).click();
    await expect(page).toHaveURL(/\/c\/fitness$/);
    await expect(page.getByRole("heading", { level: 1 })).toHaveText("Fitness");
  });

  for (const viewport of [DESKTOP, PHONE]) {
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
    });
  }
});
