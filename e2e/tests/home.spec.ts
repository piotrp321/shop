import AxeBuilder from "@axe-core/playwright";
import { expect, test, type Page } from "@playwright/test";


// The home page of the template (docs/features/store-design/spec.md): the board with the hero, the departments in circles
// and in cards, then the listing.

// The featured categories of the demo content (apps/api/fixtures/content.yaml), in their order.
const DEPARTMENTS = ["Bieganie", "Fitness", "Rower", "Sporty drużynowe", "Sporty wodne", "Sporty zimowe", "Turystyka"];
const PHONE = { width: 375, height: 812 };
const DESKTOP = { width: 1440, height: 900 };
const HERO_TITLE = "Ruszaj w góry z lekkim plecakiem";
const HERO_LINK = "Zobacz ofertę";
// The h1 is the name of the store, out of sight; the titles of the slides of the hero carousel are h2.
const h1 = (page: Page) => page.getByRole("heading", { level: 1, includeHidden: true });
const hero = (page: Page) => page.getByRole("region", { name: "Oferty sklepu" });

const scrollWidth = (page: Page): Promise<number> => page.evaluate(() => document.documentElement.scrollWidth);
const tiles = (page: Page) => page.getByRole("region", { name: "Działy", exact: true });

test.describe("the default state of /", () => {
  for (const path of ["/", "/?utm_source=x", "/1", "/?sort=nazwa"]) {
    test(`${path} has the hero with one h1 and a card of every department, the listing under them`, async ({ page }) => {
      await page.goto(path);
      await expect(h1(page)).toHaveText("Worf");
      await expect(h1(page)).toHaveCount(1);
      await expect(hero(page).getByRole("heading", { level: 2, name: HERO_TITLE, includeHidden: true })).toHaveCount(1);
      await expect(hero(page).getByRole("link", { name: HERO_LINK, includeHidden: true }).first()).toHaveAttribute("href", "/turystyka");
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
      await expect(page.getByRole("link", { name: HERO_LINK })).toHaveCount(0);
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
      // The carousel turns every 6.5 s and only the first slide has HERO_LINK; with reduced motion it stays on the first
      // slide, so the link checked below is the one shown, however long axe takes (#1573).
      await page.emulateMedia({ reducedMotion: "reduce" });
      await page.goto("/");
      await expect(page.getByRole("heading", { level: 1 })).toBeVisible();
      await expect(page.getByTestId("product-grid")).toBeVisible();
      await page.evaluate(() => document.fonts.ready);
      const results = await new AxeBuilder({ page }).exclude("nextjs-portal").analyze();
      const serious = results.violations.filter((violation) => violation.impact === "serious" || violation.impact === "critical");
      expect(serious.map((violation) => `${violation.id}: ${violation.nodes.map((node) => node.target.join(" ")).join(", ")}`)).toEqual([]);
      expect(await scrollWidth(page)).toBeLessThanOrEqual(viewport.width);
      // The hero clips what does not fit: its links stay whole inside it.
      const box = (await hero(page).boundingBox())!;
      for (const name of [HERO_LINK, "Wszystkie produkty"]) {
        const link = (await hero(page).getByRole("link", { name }).first().boundingBox())!;
        expect(link.x >= box.x && link.x + link.width <= box.x + box.width && link.y + link.height <= box.y + box.height, name).toBe(true);
      }
    });
  }
});
