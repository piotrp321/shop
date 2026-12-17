import AxeBuilder from "@axe-core/playwright";
import { expect, test, type Page } from "@playwright/test";
import { registerCustomer } from "../support/customer-account";
import { placeAndPayOrder } from "../support/orders";
import { WEBHOOK_TIMEOUT_MS } from "../support/payment";

// The pages of the customer account and the status of an order: no serious or critical axe violation on a desktop and
// on a phone (WCAG 2.2 AA holds for the whole store; the public pages and the checkout have their scans in
// visual-screens.spec.ts). One new account with one paid order, so the pages show data and not the empty states only.

// Demo data (apps/api/fixtures/catalog.yaml).
const PRODUCT = "Buty trailowe Norvane Hala 500";

const VIEWPORTS = [
  { width: 1440, height: 900 },
  { width: 375, height: 812 },
];

async function expectNoSeriousViolation(page: Page, where: string): Promise<void> {
  await page.evaluate(() => document.fonts.ready);
  const results = await new AxeBuilder({ page }).exclude("nextjs-portal").analyze();
  const serious = results.violations.filter((violation) => violation.impact === "serious" || violation.impact === "critical");
  expect(serious.map((violation) => `${where} ${violation.id}: ${violation.nodes.map((node) => node.target.join(" ")).join(", ")}`)).toEqual([]);
}

test("the pages of the account and the status of an order have no serious or critical axe violation", async ({ page }) => {
  test.setTimeout(WEBHOOK_TIMEOUT_MS + 180_000);
  await registerCustomer(page, "a11y-konto");
  const { number } = await placeAndPayOrder(page, PRODUCT, "Karta płatnicza (demo)");
  // The page the customer lands on after paying is the status of the order.
  const statusUrl = page.url();

  await page.goto("/konto/zamowienia");
  await page.getByRole("link", { name: number, exact: true }).click();
  await expect(page.getByTestId("order-status")).toBeVisible();
  const detailUrl = page.url();

  const pages: [name: string, url: string, ready: (page: Page) => Promise<void>][] = [
    ["the status of the order", statusUrl, (p) => expect(p.getByTestId("order-number")).toBeVisible()],
    ["the history of the orders", "/konto/zamowienia", (p) => expect(p.getByRole("link", { name: number, exact: true })).toBeVisible()],
    ["an order of the account", detailUrl, (p) => expect(p.getByTestId("order-status")).toBeVisible()],
    ["the addresses", "/konto/adresy", (p) => expect(p.getByRole("main").getByRole("heading").first()).toBeVisible()],
    ["the billing details", "/konto/dane-do-faktury", (p) => expect(p.getByRole("main").getByRole("heading").first()).toBeVisible()],
  ];

  for (const viewport of VIEWPORTS) {
    await page.setViewportSize(viewport);
    for (const [name, url, ready] of pages) {
      await page.goto(url);
      await ready(page);
      await expectNoSeriousViolation(page, `${name} at ${viewport.width} px:`);
    }
  }
});
