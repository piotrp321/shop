import { expect, test, type Locator, type Page } from "@playwright/test";

const WIDTH = 375;

test.use({ viewport: { width: WIDTH, height: 812 } });

async function expectInsideScreen(locator: Locator): Promise<void> {
  await expect(locator).toBeVisible();
  const box = await locator.boundingBox();
  expect(box).not.toBeNull();
  expect(box!.x).toBeGreaterThanOrEqual(0);
  expect(box!.x + box!.width).toBeLessThanOrEqual(WIDTH);
}

async function expectHeaderFits(page: Page): Promise<void> {
  const header = page.getByRole("banner");
  await expectInsideScreen(header.getByRole("link", { name: "Worf" }));
  await expectInsideScreen(header.getByRole("link", { name: /Koszyk/ }));
  await expectInsideScreen(header.getByRole("button", { name: "Menu" }));
  // The search is a round button of the row that opens the form under it, as in the template.
  const toggle = header.getByRole("button", { name: "Wyszukiwarka" });
  await expectInsideScreen(toggle);
  await toggle.click();
  await expectInsideScreen(header.getByRole("searchbox", { name: "Szukaj produktów" }));
  await expectInsideScreen(header.getByRole("button", { name: "Szukaj", exact: true }));
  // The page does not scroll sideways.
  expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(WIDTH);
}

test("the header fits a 375 px screen: brand, search, cart and menu, no horizontal scroll", async ({ page }) => {
  await page.goto("/");
  await expectHeaderFits(page);
});

test("the header fits a 375 px screen on the search page", async ({ page }) => {
  await page.goto("/szukaj/asfalt");
  await expectHeaderFits(page);
});

test("the menu panel has the departments with their categories, the account and the information pages", async ({ page }) => {
  await page.goto("/");
  const trigger = page.getByRole("banner").getByRole("button", { name: "Menu" });
  await trigger.click();
  await expect(trigger).toHaveAttribute("aria-expanded", "true");
  const drawer = page.locator(`[id="${await trigger.getAttribute("aria-controls")}"]`);
  await expect(drawer.getByRole("link", { name: "Zaloguj się" })).toBeVisible();
  await expect(drawer.getByRole("navigation", { name: "Informacje" }).getByRole("link", { name: "Kontakt" })).toBeVisible();
  await expectInsideScreen(drawer);
  await drawer.getByRole("button", { name: "Kategorie: Bieganie" }).click();
  await expect(drawer.getByRole("link", { name: "Buty biegowe", exact: true })).toBeVisible();
  await page.keyboard.press("Escape");
  await expect(drawer).toBeHidden();
  await expect(trigger).toBeFocused();
});
