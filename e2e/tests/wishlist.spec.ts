import { expect, type Page, test } from "@playwright/test";
import { logInAsJan } from "../support/shop";

const hearts = (page: Page) => page.getByRole("main").getByRole("button", { name: /^Ulubione: / });
const wishlistLink = (page: Page) => page.getByRole("link", { name: /^Ulubione/ }).first();

/** Removes every favourite of whoever is signed in (or the guest): what earlier runs left. */
async function clearFavourites(page: Page): Promise<void> {
  await page.goto("/ulubione");
  const empty = page.getByTestId("wishlist-empty");
  await expect(empty.or(hearts(page).first())).toBeVisible();
  for (let count = await hearts(page).count(); count > 0; count--) {
    await hearts(page).first().click();
    await expect(hearts(page)).toHaveCount(count - 1);
  }
  await expect(empty).toBeVisible();
}

test("a guest keeps favourites in the browser, sees them on the page and removes them", async ({ page }) => {
  await page.goto("/");
  const first = hearts(page).first();
  await expect(first).toHaveAttribute("aria-pressed", "false");
  const name = ((await first.getAttribute("aria-label")) ?? "").replace("Ulubione: ", "");
  await first.click();
  await expect(first).toHaveAttribute("aria-pressed", "true");
  await expect(page.getByRole("status").filter({ hasText: `Dodano do ulubionych: ${name}` })).toBeAttached();
  await expect(page.getByTestId("wishlist-count")).toHaveText("1");

  // The heart is in the page of another visit: the state is the browser's.
  await page.reload();
  await expect(hearts(page).first()).toHaveAttribute("aria-pressed", "true");

  await wishlistLink(page).click();
  await expect(page.getByRole("heading", { name: "Ulubione", level: 1 })).toBeVisible();
  const tile = page.getByTestId("wishlist-grid").getByRole("listitem");
  await expect(tile).toHaveCount(1);
  await expect(tile.getByRole("heading", { name })).toBeVisible();
  // Adding to the cart is on the tile and leaves the favourite where it is.
  await expect(tile.getByRole("button", { name: /^(Do koszyka|Wybierz wariant)$/ })).toBeVisible();

  await hearts(page).first().click();
  await expect(page.getByTestId("wishlist-empty")).toBeVisible();
  await expect(page.getByTestId("wishlist-count")).toHaveCount(0);
});

test("the favourites of a guest are joined to the account at the login", async ({ page }) => {
  await page.goto("/");
  await logInAsJan(page);
  await clearFavourites(page);
  await page.getByRole("button", { name: "Wyloguj się" }).click();
  await expect(page.getByRole("link", { name: "Zaloguj się" })).toBeVisible();

  await page.goto("/");
  const first = hearts(page).first();
  const label = (await first.getAttribute("aria-label")) ?? "";
  await first.click();
  await expect(page.getByTestId("wishlist-count")).toHaveText("1");

  await logInAsJan(page);
  await expect(page.getByTestId("wishlist-count")).toHaveText("1");
  expect(await page.evaluate(() => window.localStorage.getItem("shop.wishlist"))).toBeNull();
  await page.goto("/ulubione");
  await expect(page.getByRole("button", { name: label })).toHaveAttribute("aria-pressed", "true");

  await clearFavourites(page);
});
