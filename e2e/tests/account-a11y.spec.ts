import AxeBuilder from "@axe-core/playwright";
import { expect, test, type Page } from "@playwright/test";
import { registerCustomer } from "../support/customer-account";
import { placeAndPayOrder } from "../support/orders";
import { shipAndDeliver } from "../support/panel-orders";
import { WEBHOOK_TIMEOUT_MS } from "../support/payment";

// The pages of the customer account and the status of an order: no serious or critical axe violation on a desktop and
// on a phone (WCAG 2.2 AA holds for the whole store; the public pages and the checkout have their scans in
// visual-screens.spec.ts). One new account with one paid order that the panel ships (the invoice is issued) and delivers
// (the return form opens), so the pages show data and not the empty states only.

// Demo data (apps/api/fixtures/catalog.yaml).
const PRODUCT = "Buty trailowe Norvane Hala 500";

const VIEWPORTS = [
  { width: 1440, height: 900 },
  { width: 375, height: 812 },
];

const invoices = (page: Page) => page.getByRole("list", { name: "Dokumenty zamówienia" });

async function expectNoSeriousViolation(page: Page, where: string): Promise<void> {
  // A window that is still fading in (or a hover that is still easing) has the colours of the middle of the animation.
  await page.evaluate(() => Promise.all([document.fonts.ready, ...document.getAnimations().map((animation) => animation.finished.catch(() => undefined))]));
  const results = await new AxeBuilder({ page }).exclude("nextjs-portal").analyze();
  const serious = results.violations.filter((violation) => violation.impact === "serious" || violation.impact === "critical");
  expect(serious.map((violation) => `${where} ${violation.id}: ${violation.nodes.map((node) => node.target.join(" ")).join(", ")}`)).toEqual([]);
}

test("the pages of the account and the status of an order have no serious or critical axe violation", async ({ page, browser }) => {
  // The payment webhook, two panel logins (with the wait for the next TOTP window) and the rest of the steps.
  test.setTimeout(WEBHOOK_TIMEOUT_MS + 2 * 15_000 + 30_000 + 180_000);
  await registerCustomer(page, "a11y-konto");
  const { number } = await placeAndPayOrder(page, PRODUCT, "Karta płatnicza (demo)");
  // The page the customer lands on after paying is the status of the order.
  const statusUrl = page.url();
  await shipAndDeliver(browser, number);

  await page.goto("/konto/zamowienia");
  await page.getByRole("link", { name: number, exact: true }).click();
  await expect(page.getByTestId("order-status")).toHaveText("Dostarczone");
  const detailUrl = page.url();
  // The invoice is issued with the shipment; the list of the documents loads with the page, so a reload may be needed.
  await expect(async () => {
    await page.reload();
    await expect(invoices(page).getByRole("listitem")).toHaveCount(1, { timeout: 5_000 });
  }).toPass({ timeout: 60_000 });

  const pages: [name: string, url: string, ready: (page: Page) => Promise<void>][] = [
    ["the status of the order", statusUrl, (p) => expect(p.getByTestId("order-number")).toBeVisible()],
    ["the history of the orders", "/konto/zamowienia", (p) => expect(p.getByRole("link", { name: number, exact: true })).toBeVisible()],
    ["an order of the account with its invoice", detailUrl, (p) => expect(invoices(p).getByRole("listitem")).toHaveCount(1)],
    [
      "the form of a return",
      detailUrl,
      async (p) => {
        await p.getByRole("region", { name: "Zwroty i reklamacje" }).getByRole("button", { name: "Zgłoś zwrot lub reklamację" }).click();
        await expect(p.getByRole("dialog", { name: "Zgłoś zwrot lub reklamację" })).toBeVisible();
      },
    ],
    ["the addresses", "/konto/adresy", (p) => expect(p.getByText(/^Zapisane adresy podpowiadamy/)).toBeVisible()],
    ["the billing details", "/konto/dane-do-faktury", (p) => expect(p.getByRole("button", { name: "Zapisz" })).toBeVisible()],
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
