import { expect, test } from "@playwright/test";
import { expectSimulatorPage, decideAtSimulator } from "../support/payment";
import { addVariantOf, chooseDelivery, chooseProvider, tileNamed } from "../support/shop";

// The method of delivery to a pickup point of the demo data (apps/api/fixtures/delivery-methods.yaml) and the points
// of its file: the order keeps a copy of the chosen point and needs the billing details instead of an address.
const PRODUCT = "Buty trailowe Norvane Hala 500";
const PICKUP_DELIVERY = "Odbiór w punkcie";

test("a guest orders to a pickup point found by the city, with the billing details instead of an address, and the status page shows the point", async ({
  page,
}) => {
  await page.goto("/");
  await addVariantOf(page, tileNamed(page, PRODUCT), 1);
  await page.goto("/checkout");
  await expect(page.getByRole("heading", { level: 1, name: "Kasa" })).toBeVisible();

  await page.getByLabel("E-mail").fill(`e2e-punkt+${Date.now()}@example.com`);
  await page.getByLabel("Imię i nazwisko").fill("Anna Testowa");
  await page.getByLabel("Telefon").fill("600 100 200");
  await chooseDelivery(page, PICKUP_DELIVERY);
  // The address of a courier is not asked for: the parcel goes to the point.
  await expect(page.locator("#checkout-street")).toHaveCount(0);

  await page.getByLabel("Punkt odbioru: kod pocztowy albo miejscowość").fill("Kraków");
  await page.getByRole("button", { name: "Szukaj punktów odbioru" }).click();
  const found = page.getByRole("list", { name: "Znalezione punkty odbioru" }).getByRole("button");
  await expect(found.first()).toBeVisible();
  await found.first().click();
  // The found points fold into the chosen one.
  await expect(page.getByTestId("checkout-pickup-chosen")).toContainText("Kraków");
  await expect(page.getByRole("list", { name: "Znalezione punkty odbioru" })).toHaveCount(0);

  // The billing details are required at a point: the name is already filled in from the contact.
  const billing = page.getByRole("group", { name: "Dane do faktury" });
  await expect(billing.getByRole("radio", { name: "Osoba prywatna" })).toBeChecked();
  await billing.getByLabel("Ulica i numer").fill("ul. Długa 5/3");
  await billing.getByLabel("Kod pocztowy").fill("00-950");
  await billing.getByLabel("Miejscowość").fill("Warszawa");

  await chooseProvider(page, "Szybki przelew (demo)");
  await page.getByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" }).click();
  await expectSimulatorPage(page, "demo-transfer");
  await decideAtSimulator(page, "Zapłać");
  await expect(page.getByRole("heading", { level: 1, name: "Dziękujemy za zamówienie" })).toBeVisible();

  await page.getByRole("link", { name: "Status zamówienia" }).click();
  await expect(page.getByRole("group", { name: "Punkt odbioru" })).toContainText("Kraków");
});
