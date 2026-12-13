import { expect, test, type Page } from "@playwright/test";
import { staff } from "../support/accounts";
import { chooseWarehouse, stockRowOf } from "../support/catalog-admin";
import { openMenuItem } from "../support/panel-menu";
import { productPath } from "../support/product-path";
import { loginStaff } from "../support/staff-login";

// A change of the availability level purges the product in Varnish (no waiting for a cache
// time): the product page must show the new level within this time.
const STORE_AVAILABILITY_WAIT_MS = 20_000;
// The demo product with nothing on the shelf in any variant (apps/api/fixtures/stock.yaml); it is in the category
// "Sporty wodne" > "Kajaki".
const PRODUCT_NAME = "Kajak turystyczny Vilmar Rzeka 2";
// The variant of the product to receive into: the panel lists a row per variant, the stock is kept per variant.
const VARIANT_LABEL = "zielony";
// Warehouses cannot be deleted, so every run adds its own one with a unique code (A–Z, 0–9 and "-", at most 20 chars).
const WAREHOUSE_CODE = `E2E-${Date.now().toString(36).toUpperCase()}`;
const WAREHOUSE_NAME = "Magazyn testu E2E";
const WAREHOUSE_LABEL = `${WAREHOUSE_CODE} — ${WAREHOUSE_NAME}`;
// More than the low stock threshold, so the level after the receipt is "Dostępny" and not "Ostatnie sztuki".
const RECEIVED_QUANTITY = 10;

/**
 * Opens the product page until it shows the level of the product (before a variant is chosen); the level event of the
 * last change has to be handled first.
 */
async function expectProductPageAvailability(page: Page, label: string): Promise<void> {
  const path = await productPath(page.context().request, PRODUCT_NAME);
  await expect
    .poll(
      async () => {
        await page.goto(path);
        return (await page.getByRole("main").getByTestId("availability").first().innerText()).trim();
      },
      { message: `the product page did not show "${label}" for "${PRODUCT_NAME}" within 20 s`, timeout: STORE_AVAILABILITY_WAIT_MS, intervals: [1_000] },
    )
    .toBe(label);
}

test("a warehouse added in the panel takes a stock receipt that makes the product available on its page", async ({ page }) => {
  test.setTimeout(2 * STORE_AVAILABILITY_WAIT_MS + 120_000);

  // The product starts out of stock in every variant. Right after a previous run the event of its final correction
  // may still be on its way; waiting for "Niedostępny" makes the "Dostępny" after the receipt a consequence of it.
  await expectProductPageAvailability(page, "Niedostępny");

  await loginStaff(page, staff.warehouse);

  // The warehouse worker adds a warehouse on the „Magazyny” screen.
  await openMenuItem(page, "Magazyny", "Magazyn");
  await page.getByTestId("add-warehouse").click();
  const warehouseDialog = page.getByTestId("warehouse-dialog");
  await warehouseDialog.getByLabel("Kod", { exact: true }).fill(WAREHOUSE_CODE);
  await warehouseDialog.getByLabel("Nazwa").fill(WAREHOUSE_NAME);
  await warehouseDialog.getByLabel("Priorytet").fill("500");
  await warehouseDialog.getByTestId("save-warehouse").click();
  await expect(warehouseDialog, "adding the warehouse was rejected (validation, permission or API error)").toBeHidden();
  await expect(page.getByTestId("warehouse-row").filter({ hasText: WAREHOUSE_CODE })).toHaveCount(1);

  await openMenuItem(page, "Stany magazynowe", "Magazyn");
  await page.getByRole("searchbox", { name: "Szukaj po nazwie produktu" }).fill(PRODUCT_NAME);
  // The unfiltered first page has many products: the product name as the only one (a name is shown in the row of each
  // product, the rows of its variants follow) means the (debounced) search has been applied. Changing the stock earlier
  // would let a late search answer overwrite the row with the old stock.
  await expect(page.getByTestId("product-row").getByTestId("name"), "the search narrows the list to the product").toHaveText([PRODUCT_NAME]);
  // The rows under the row of the product are its variants (pomarańczowy, zielony); the one to receive into is found by its label.
  const row = stockRowOf(page, PRODUCT_NAME, VARIANT_LABEL);
  await expect(row).toHaveCount(1);
  await expect(
    row.getByTestId("physical"),
    "the demo product has to start with no stock (run `make seed` if an earlier run was interrupted)",
  ).toHaveText("0");

  let received = false;
  try {
    await row.getByTestId("receive-stock").click();
    const receiveDialog = page.getByTestId("receive-dialog");
    await chooseWarehouse(receiveDialog, WAREHOUSE_LABEL);
    await receiveDialog.getByLabel("Przyjęta ilość (szt.)").fill(String(RECEIVED_QUANTITY));
    await receiveDialog.getByTestId("receive-submit").click();
    await expect(receiveDialog, "the receipt was rejected (validation, permission or API error)").toBeHidden();
    received = true;

    await expect(row.getByTestId("physical")).toHaveText(String(RECEIVED_QUANTITY));
    await expect(row.getByTestId("available")).toHaveText(String(RECEIVED_QUANTITY));
    await expect(row.getByTestId("level")).toHaveText("Dostępny");

    // A second tab keeps the panel page, with its row and session, for the cleanup below.
    const store = await page.context().newPage();
    try {
      await expectProductPageAvailability(store, "Dostępny");
    } finally {
      await store.close();
    }
  } finally {
    // The test changes shared demo data: put the stock of its warehouse back to 0 with a correction so the next
    // `make e2e` can run without `make seed`.
    if (received) {
      await row.getByTestId("correct-stock").click();
      const correctDialog = page.getByTestId("correct-dialog");
      await chooseWarehouse(correctDialog, WAREHOUSE_LABEL);
      await expect(correctDialog.getByTestId("correct-warehouse-stock")).toHaveText(`Stan w magazynie ${WAREHOUSE_CODE}: ${RECEIVED_QUANTITY} szt.`);
      await correctDialog.getByLabel("Stan policzony (szt.)").fill("0");
      await correctDialog.getByTestId("correct-submit").click();
      await expect(correctDialog, "restoring the stock to 0 failed").toBeHidden();
      await expect(row.getByTestId("physical")).toHaveText("0");
    }
  }
});
