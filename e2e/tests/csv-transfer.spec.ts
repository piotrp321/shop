import { expect, test, type Page } from "@playwright/test";
import { staff } from "../support/accounts";
import { type CsvFile, exportCsv, readCsv } from "../support/csv";
import { loginStaff } from "../support/staff-login";
import { urls } from "../support/urls";

// The asynchronous CSV export of the lists of the panel (docs/features/csv-transfer/spec.md, P1, P2, S2): the button
// queues a job with the search of the list, the worker `worker-jobs` writes the file to Garage, and „Eksporty” downloads
// it through a signed address. The product is a demo product without axes (apps/api/fixtures/catalog.yaml), so the
// list has its one row and nothing else.
const PRODUCT = "Hantle regulowane Lumora Para 10";
const FILE_NAME = (name: string) => new RegExp(`^${name}-\\d{4}-\\d{2}-\\d{2}-\\d{4}\\.csv$`);

/** Opens a list of the panel searched by the name of the product and exports it. */
async function exportList(page: Page, path: string): Promise<CsvFile> {
  await page.goto(`${urls.admin}${path}?q=${encodeURIComponent(PRODUCT)}`);
  await expect(page.getByRole("main").getByText(PRODUCT).first()).toBeVisible();
  return exportCsv(page);
}

test("„Eksportuj CSV” of the price list exports the prices of the products the list found", async ({ page }) => {
  test.setTimeout(120_000);
  await loginStaff(page, staff.admin);

  const { name, lines } = await exportList(page, "/prices");

  expect(name).toMatch(FILE_NAME("ceny"));
  expect(lines[0]).toBe("sku;produkt;wariant;cena_brutto;id_wariantu");
  expect(lines).toHaveLength(2);
  expect(lines[1]).toMatch(new RegExp(`^[^;]+;"?${PRODUCT}"?;;\\d+,\\d{2};[0-9a-f-]{36}$`));
});

test("„Eksportuj CSV” of the stock list exports the stock of the products the list found", async ({ page }) => {
  test.setTimeout(120_000);
  await loginStaff(page, staff.warehouse);

  const { name, lines } = await exportList(page, "/inventory");

  expect(name).toMatch(FILE_NAME("stany"));
  expect(lines[0]).toBe("sku;produkt;wariant;magazyn;stan_fizyczny;id_wariantu");
  // A row per warehouse, in the format of the import of stock.
  expect(lines.length).toBeGreaterThanOrEqual(2);
  for (const line of lines.slice(1)) {
    expect(line).toMatch(new RegExp(`^[^;]+;"?${PRODUCT}"?;;[^;]+;\\d+;[0-9a-f-]{36}$`));
  }
});

test("„Eksportuj CSV” of the product list exports the products in the import format for a role without changes to products", async ({ page }) => {
  test.setTimeout(120_000);
  await loginStaff(page, staff.support);

  const { name, lines } = await exportList(page, "/products");

  expect(name).toMatch(FILE_NAME("produkty"));
  expect(lines[0]).toMatch(/^kod_produktu;slug;nazwa;marka;.*;sku;ean;id_produktu;id_wariantu$/);
  expect(lines.slice(1).filter((line) => line.includes(PRODUCT))).not.toHaveLength(0);
});

test("a finished export is deleted from „Eksporty” after the confirmation", async ({ page }) => {
  test.setTimeout(120_000);
  await loginStaff(page, staff.marketing);
  await exportList(page, "/prices");
  const rows = await page.getByTestId("export-row").count();

  await page.getByTestId("export-row").first().getByTestId("export-delete").click();
  await page.getByRole("alertdialog").getByRole("button", { name: "Usuń eksport" }).click();

  await expect(page.getByTestId("export-row")).toHaveCount(rows - 1);
});

test("a price file goes from the browser to Garage, is validated, approved and reports its invalid row", async ({ page }) => {
  // The import of prices (docs/features/csv-transfer/spec.md, I1–I4, I7, I13, P3, S3, S6): the exported price of the
  // product comes back unchanged, so the import changes no data; the unknown SKU is the one invalid row.
  test.setTimeout(180_000);
  await loginStaff(page, staff.admin);
  const exported = await exportList(page, "/prices");
  const [sku, , , price] = exported.lines[1]!.split(";");
  const file = `sku;cena_brutto\r\n${sku};${price}\r\nE2E-NIEZNANY-SKU;10,00\r\n`;

  await page.goto(`${urls.admin}/imports`);
  await page.getByTestId("import-new").click();
  await page.getByTestId("import-file").setInputFiles({ name: "ceny-e2e.csv", mimeType: "text/csv", buffer: Buffer.from(new TextEncoder().encode(file)) });
  await page.getByTestId("import-start").click();
  await expect(page.getByTestId("import-dialog")).toBeHidden({ timeout: 30_000 });

  const row = page.getByTestId("import-row").first();
  await expect(row.getByTestId("import-status")).toHaveText("Do zatwierdzenia", { timeout: 60_000 });
  await expect(row).toContainText("ceny-e2e.csv");
  await row.getByTestId("import-approve").click();
  const dialog = page.getByRole("alertdialog");
  await expect(dialog).toContainText("Wiersze: 2, poprawne: 1, błędne: 1.");
  await expect(dialog).toContainText("Zmienione: 0, bez zmian: 1.");
  await dialog.getByRole("button", { name: "Zatwierdź import" }).click();
  await expect(row.getByTestId("import-status")).toHaveText("Zakończony z błędami", { timeout: 60_000 });

  const download = page.waitForEvent("download");
  await row.getByTestId("import-report").click();
  const report = await readCsv(await download);
  expect(report.name).toBe("ceny-bledy.csv");
  expect(report.lines[0]).toBe("wiersz;kolumna;przyczyna");
  expect(report.lines.slice(1)).toEqual([expect.stringMatching(/^3;sku;.+/)]);
});
