import { expect, test, type Page } from "@playwright/test";
import { expectTabOrderIsVisualOrder } from "../support/focus-order";
import { productPath } from "../support/product-path";
import { logInAsJan } from "../support/shop";

// The pages of the store load nothing from outside the stack, and the order of the header is its order on the screen
// (VISUAL-DESIGN-5).

// Demo data (apps/api/fixtures/catalog.yaml).
const LISTING_PATH = "/bieganie/buty/szosowe";
// The address of a product has the public id the database gave it, so the page is named here and its address read from the API.
const PRODUCT_NAME = "Buty szosowe Tarvik Asfalt 200";
const PRODUCT_PAGE = "a product page";

/** Lets the header settle: the cart count and the account link are loaded in the browser. */
async function waitForHeader(page: Page): Promise<void> {
  await expect(page.getByRole("banner").getByRole("link", { name: "Zaloguj się" })).toBeVisible();
  await expect(page.getByTestId("cart-count")).toBeVisible();
}

test.describe("no request leaves the stack", () => {
  for (const path of ["/", LISTING_PATH, PRODUCT_PAGE]) {
    test(`${path}: every request of the browser goes to a stack host`, async ({ page, request }) => {
      const hosts = new Set<string>();
      page.on("request", (request) => {
        if (request.url().startsWith("data:") || request.url().startsWith("blob:")) return;
        hosts.add(new URL(request.url()).hostname);
      });
      await page.goto(path === PRODUCT_PAGE ? await productPath(request, PRODUCT_NAME) : path);
      await page.evaluate(() => document.fonts.ready);
      await page.waitForLoadState("networkidle");
      // The stack publishes every service (store, imgproxy, ...) on localhost; a font host or a CDN would be another name.
      expect([...hosts]).toEqual(["localhost"]);
    });
  }
});

// The order of the document is the order on the screen at every width (WCAG 2.4.3), without a CSS feature that reorders
// the focus: Chromium has such a feature, so the Tab key alone would not tell, the document order against the position does.
const ORDER_WIDTHS = [375, 1024, 1440];

async function settleHeader(page: Page, who: "guest" | "jan"): Promise<void> {
  await page.goto("/");
  if (who === "jan") {
    await logInAsJan(page);
    await expect(page.getByRole("banner").getByRole("button", { name: "Wyloguj się" })).toBeVisible();
  } else {
    await waitForHeader(page);
  }
  await page.evaluate(() => document.fonts.ready);
}

for (const who of ["guest", "jan"] as const) {
  test.describe(`the header as ${who}`, () => {
    test(`the document order and the Tab key follow the visual order at ${ORDER_WIDTHS.join(", ")} px`, async ({ page }) => {
      await settleHeader(page, who);
      for (const width of ORDER_WIDTHS) {
        await page.setViewportSize({ width, height: width === 375 ? 812 : 900 });
        const labels = await expectTabOrderIsVisualOrder(page, page.getByRole("banner"));
        // A wide screen ends with the navigation row (its last link „O demo”), a phone with the menu button of the main row.
        expect(labels.at(-1) ?? "", `${width} px`).toBe(width < 1024 ? "button:Menu" : "a:O demo");
      }
    });
  });
}

