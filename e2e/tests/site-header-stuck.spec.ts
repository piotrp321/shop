import { expect, test, type Page } from "@playwright/test";
import { logInAsJan } from "../support/shop";

// The stuck header (#1397): the account and the cart take their own column of the row of the departments, so nothing of
// the row lies under them, and the header keeps its height.
const WIDTHS = [1024, 1280, 1440];

/** The controls of the header that are on screen but have another element at their centre or near an edge (covered). */
async function coveredControls(page: Page): Promise<string[]> {
  return page.evaluate(() => {
    const controls = [...document.querySelectorAll<HTMLElement>("header a, header button")].filter((element) => {
      const box = element.getBoundingClientRect();
      return box.width > 0 && box.bottom > 0 && box.top < window.innerHeight && getComputedStyle(element).visibility !== "hidden";
    });
    return controls
      .filter((element) => {
        const box = element.getBoundingClientRect();
        return [
          [0.5, 0.5],
          [0.1, 0.5],
          [0.9, 0.5],
          [0.5, 0.15],
          [0.5, 0.85],
        ].some(([x, y]) => {
          const hit = document.elementFromPoint(box.x + box.width * x!, box.y + box.height * y!);
          return hit === null || !(element.contains(hit) || hit.contains(element));
        });
      })
      .map((element) => element.textContent?.trim() || element.getAttribute("title") || element.getAttribute("href") || "?");
  });
}

async function expectStuckHeaderUsable(page: Page, width: number): Promise<void> {
  const header = page.locator("header");
  const heightBefore = (await header.boundingBox())!.height;
  expect(await coveredControls(page)).toEqual([]);

  await page.mouse.wheel(0, 800);
  await expect(header).toHaveAttribute("data-stuck", "");
  await expect(page.getByRole("banner").getByRole("link", { name: /^Koszyk/ })).toBeVisible();
  expect(await coveredControls(page)).toEqual([]);
  expect((await header.boundingBox())!.height).toBe(heightBefore);
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);

  await page.getByRole("banner").getByRole("link", { name: /^Koszyk/ }).click();
  await expect(page).toHaveURL(/\/cart$/);
}

for (const width of WIDTHS) {
  test.describe(`at ${width} px`, () => {
    test.use({ viewport: { width, height: 800 } });

    test("the stuck header of a guest has nothing under the account and the cart, and the cart opens", async ({ page }) => {
      await page.goto("/");
      await expect(page.getByRole("banner").getByRole("link", { name: "Zaloguj się" })).toBeVisible();
      await expectStuckHeaderUsable(page, width);
    });

    test("the stuck header of a signed-in customer has nothing under the account and the cart, and the cart opens", async ({ page }) => {
      await page.goto("/");
      await logInAsJan(page);
      await expect(page.getByRole("banner").getByRole("button", { name: "Wyloguj się" })).toBeVisible();
      await expectStuckHeaderUsable(page, width);
    });
  });
}
