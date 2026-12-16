import { expect, type Browser, type Page, test } from "@playwright/test";
import { customers, staff } from "../support/accounts";
import { registerCustomer } from "../support/customer-account";
import { placeAndPayOrder } from "../support/orders";
import { confirmWithNote, openOrderDetail, openOrderList, openPanelAs } from "../support/panel-orders";
import { decideAtSimulator, expectSimulatorPage, WEBHOOK_TIMEOUT_MS } from "../support/payment";
import { addVariantOf, chooseDelivery, chooseProvider, fillAddress, logInAs, tileNamed } from "../support/shop";

// fixtures/stock.yaml: the customer orders 2 units of it and the guest 1; both are shipped, so the units are gone for good.
const PRODUCT = "Buty szosowe Norvane Tempo 600";
// The payment webhook, two panel logins (with the wait for the next TOTP window), the e-mail of a registration and 120 s
// for the rest of the steps.
const FLOW_TIMEOUT_MS = WEBHOOK_TIMEOUT_MS + 4 * 15_000 + 30_000 + 120_000;

/** warehouse ships the order and marks it delivered, so its requests may be submitted (the window of the API opens). */
async function shipAndDeliver(browser: Browser, number: string): Promise<void> {
  const panel = await openPanelAs(browser, staff.warehouse);
  try {
    await openOrderList(panel.page);
    await openOrderDetail(panel.page, number);
    await panel.page.getByTestId("action-ship").click();
    await confirmWithNote(panel.page, "E2E: paczka u kuriera");
    await panel.page.getByTestId("action-deliver").click();
    await confirmWithNote(panel.page, "E2E: paczka doręczona");
    await expect(panel.page.getByTestId("status")).toHaveText("Dostarczone");
  } finally {
    await panel.close();
  }
}

/** support opens the request of the order from its detail in the panel and accepts or rejects it with a text. */
async function decideInPanel(browser: Browser, number: string, decision: "accept" | "reject", text: string): Promise<void> {
  const panel = await openPanelAs(browser, staff.support);
  try {
    await openOrderList(panel.page);
    await openOrderDetail(panel.page, number);
    await panel.page.getByTestId("order-return-request-link").first().click();
    await panel.page.getByTestId(`${decision}-request`).click();
    await panel.page.getByTestId("decision-text").fill(text);
    await panel.page.getByTestId("decision-submit").click();
    await expect(panel.page.getByTestId("request-decision")).toBeVisible();
  } finally {
    await panel.close();
  }
}

const section = (page: Page) => page.getByRole("region", { name: "Zwroty i reklamacje" });
const form = (page: Page) => page.getByRole("dialog", { name: "Zgłoś zwrot lub reklamację" });

test("a customer returns one of two delivered units from the account, another customer cannot, support rejects it and the customer sees the reason", async ({
  page,
  browser,
}) => {
  test.setTimeout(FLOW_TIMEOUT_MS);
  await registerCustomer(page, "zwrot");
  const { number } = await placeAndPayOrder(page, PRODUCT, "Karta płatnicza (demo)", { units: 2 });
  await shipAndDeliver(browser, number);

  await page.goto("/konto/zamowienia");
  await page.getByRole("link", { name: number, exact: true }).click();
  await expect(page.getByTestId("order-status")).toHaveText("Dostarczone");
  const orderUrl = page.url();
  await expect(section(page).getByText("To zamówienie nie ma zgłoszeń.")).toBeVisible();
  await expect(section(page).getByTestId("return-request-window")).toContainText("Zwrot do");

  await section(page).getByRole("button", { name: "Zgłoś zwrot lub reklamację" }).click();
  await expect(form(page)).toBeVisible();
  await form(page).getByRole("radio", { name: /^Zwrot/ }).check();
  await form(page).getByLabel(/^Powód/).selectOption({ label: "Nie pasuje rozmiar" });
  await form(page).getByRole("button", { name: /^Zwiększ ilość: Buty szosowe Norvane Tempo 600/ }).click();
  await form(page).getByRole("button", { name: "Wyślij zgłoszenie" }).click();

  await expect(form(page)).toBeHidden();
  const notice = section(page).getByRole("status");
  await expect(notice).toHaveText(new RegExp(`^Przyjęliśmy zgłoszenie ${number}/1\\.`));
  await expect(notice).toBeFocused();
  const row = section(page).getByTestId("return-request");
  await expect(row).toHaveCount(1);
  await expect(row).toContainText("Nie pasuje rozmiar");
  await expect(row).toContainText("× 1");
  await expect(row.getByTestId("return-request-status")).toHaveText("Zgłoszone");

  // Anna (a demo account, which this test only reads) is signed in elsewhere: the BFF of her account knows no such order.
  const orderId = orderUrl.split("/").pop()!;
  const anna = await browser.newContext({ locale: "pl-PL" });
  try {
    const annaPage = await anna.newPage();
    await annaPage.goto("/");
    await logInAs(annaPage, customers.anna);
    const response = await annaPage.request.post(`/api/account/orders/${orderId}/return-requests`, {
      headers: { "Idempotency-Key": crypto.randomUUID(), Origin: new URL(orderUrl).origin },
      data: { kind: "withdrawal", reason: null, description: null, lines: [] },
    });
    expect(response.status()).toBe(404);
  } finally {
    await anna.close();
  }

  await decideInPanel(browser, number, "reject", "E2E: produkt nosi ślady użytkowania");
  await page.reload();
  await expect(row.getByTestId("return-request-status")).toHaveText("Odrzucone");
  await expect(row.getByTestId("return-request-rejection")).toHaveText("Powód: E2E: produkt nosi ślady użytkowania");
});

test("a guest files a complaint from the link of the order, a wrong token cannot, support accepts it and the guest sees it accepted", async ({
  page,
  browser,
}) => {
  test.setTimeout(FLOW_TIMEOUT_MS);
  await page.goto("/");
  const tile = tileNamed(page, PRODUCT);
  await expect(tile).toBeVisible();
  await addVariantOf(page, tile, 1);
  await page.goto("/checkout");
  await page.getByLabel("E-mail").fill(`e2e-reklamacja+${Date.now()}@example.com`);
  await page.getByLabel("Imię i nazwisko").fill("Anna Testowa");
  await fillAddress(page);
  await chooseDelivery(page);
  await chooseProvider(page, "Szybki przelew (demo)");
  await page.getByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" }).click();
  await expectSimulatorPage(page, "demo-transfer");
  await decideAtSimulator(page, "Zapłać");
  const number = (await page.getByTestId("order-number").innerText()).trim();
  await expect(page.getByText(/^Płatność przyjęta\./)).toBeVisible({ timeout: WEBHOOK_TIMEOUT_MS });
  const statusLink = (await page.getByRole("link", { name: "Status zamówienia" }).getAttribute("href"))!;
  await shipAndDeliver(browser, number);

  // Without the cookies of the checkout: the link alone is the key.
  const guest = await browser.newContext({ locale: "pl-PL" });
  try {
    const status = await guest.newPage();
    await status.goto(statusLink);
    await expect(status.getByTestId("order-status")).toHaveText("Dostarczone");
    await section(status).getByRole("button", { name: "Zgłoś zwrot lub reklamację" }).click();
    await form(status).getByRole("radio", { name: /^Reklamacja/ }).check();
    await form(status).getByLabel(/^Powód/).selectOption({ label: "Produkt uszkodzony" });
    await form(status).getByRole("button", { name: /^Zwiększ ilość: Buty szosowe Norvane Tempo 600/ }).click();
    await form(status).getByLabel(/^Opis/).fill("Pęknięta podeszwa po pierwszym treningu.");
    await form(status).getByRole("button", { name: "Wyślij zgłoszenie" }).click();
    await expect(form(status)).toBeHidden();
    const row = section(status).getByTestId("return-request");
    await expect(row.getByTestId("return-request-status")).toHaveText("Zgłoszone");
    await expect(row).toContainText("Reklamacja");

    // Another token of the same order submits nothing.
    const orderId = /\/zamowienie\/([0-9a-f-]{36})#/.exec(statusLink)![1];
    const response = await status.request.post(`/api/orders/${orderId}/return-requests`, {
      headers: { "Idempotency-Key": crypto.randomUUID(), "Order-Access-Token": "A".repeat(43), Origin: new URL(status.url()).origin },
      data: { kind: "complaint", reason: "damaged", description: "Pęknięta podeszwa.", lines: [] },
    });
    expect(response.status()).toBe(404);

    await decideInPanel(browser, number, "accept", "E2E: reklamacja uznana");
    await status.reload();
    await expect(row.getByTestId("return-request-status")).toHaveText("Przyjęte");
  } finally {
    await guest.close();
  }
});
