import { expect, test, type Page } from "@playwright/test";
import { staff } from "../support/accounts";
import { loginStaff } from "../support/staff-login";
import { urls } from "../support/urls";

// The CSV export of the lists of the panel (docs/features/product-csv/spec.md, „Eksport”): the button downloads the file
// of the API with the search of the list through the panel's token, and the browser saves it under its name. The product
// is a demo product without axes (apps/api/fixtures/catalog.yaml), so the list has its one row and nothing else.
const PRODUCT = "Hantle regulowane Lumora Para 10";
const BOM = "﻿";

/**
 * Opens a list of the panel searched by the name of the product, exports it and gives the name and the lines of the file
 * the browser saved (read from the download's stream: the e2e project has no Node APIs, and the response body of the
 * browser's network log loses the byte order mark).
 */
async function exportList(page: Page, path: string): Promise<{ name: string; lines: string[] }> {
  await page.goto(`${urls.admin}${path}?q=${encodeURIComponent(PRODUCT)}`);
  await expect(page.getByRole("main").getByText(PRODUCT).first()).toBeVisible();
  const download = page.waitForEvent("download");
  await page.getByTestId("csv-export").click();
  const file = await download;
  await expect(page.getByTestId("csv-export-status")).toHaveText("Plik CSV jest gotowy.");
  const chunks: BlobPart[] = [];
  for await (const chunk of await file.createReadStream()) {
    chunks.push(chunk);
  }
  const text = new TextDecoder("utf-8", { ignoreBOM: true }).decode(await new Blob(chunks).arrayBuffer());
  expect(text.startsWith(BOM), "the file starts with the BOM").toBe(true);
  return { name: file.suggestedFilename(), lines: text.slice(BOM.length).split("\r\n").filter((line: string) => line !== "") };
}

test("„Eksportuj CSV” of the price list saves the prices of the products the list found", async ({ page }) => {
  await loginStaff(page, staff.admin);

  const { name, lines } = await exportList(page, "/prices");

  expect(name).toBe("ceny.csv");
  expect(lines[0]).toBe("sku;produkt;wariant;cena_brutto;id_wariantu");
  expect(lines).toHaveLength(2);
  expect(lines[1]).toMatch(new RegExp(`^[^;]+;"?${PRODUCT}"?;;\\d+,\\d{2};[0-9a-f-]{36}$`));
});

test("„Eksportuj CSV” of the stock list saves the stock of the products the list found", async ({ page }) => {
  await loginStaff(page, staff.warehouse);

  const { name, lines } = await exportList(page, "/inventory");

  expect(name).toBe("stany.csv");
  expect(lines[0]).toBe("sku;produkt;wariant;stan_fizyczny;zarezerwowane;dostepne;id_wariantu");
  expect(lines).toHaveLength(2);
  expect(lines[1]).toMatch(new RegExp(`^[^;]+;"?${PRODUCT}"?;;\\d*;\\d*;\\d*;[0-9a-f-]{36}$`));
});

test("„Eksportuj CSV” of the product list saves the products the list found for a role without changes to products", async ({ page }) => {
  await loginStaff(page, staff.support);

  const { name, lines } = await exportList(page, "/products");

  expect(name).toBe("produkty.csv");
  expect(lines[0]).toBe("id;nazwa;marka;krotki_opis;opis;status;kategoria_glowna;slug;warianty");
  expect(lines.slice(1).filter((line) => line.includes(PRODUCT))).not.toHaveLength(0);
});
