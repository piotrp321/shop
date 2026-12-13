import { expect, type Download, type Page } from "@playwright/test";

const BOM = "\u{FEFF}";

/** The name and the lines of a CSV file the browser saved. */
export interface CsvFile {
  name: string;
  lines: string[];
}

/**
 * Reads a file the browser saved from the download's stream (the e2e project has no Node APIs, and the response body of
 * the browser's network log loses the byte order mark). The file starts with the BOM and its lines end with CRLF
 * (docs/features/csv-transfer/spec.md, F1).
 */
export async function readCsv(file: Download): Promise<CsvFile> {
  const chunks: BlobPart[] = [];
  for await (const chunk of await file.createReadStream()) {
    chunks.push(chunk);
  }
  const text = new TextDecoder("utf-8", { ignoreBOM: true }).decode(await new Blob(chunks).arrayBuffer());
  expect(text.startsWith(BOM), "the file starts with the BOM").toBe(true);
  return { name: file.suggestedFilename(), lines: text.slice(BOM.length).split("\r\n").filter((line: string) => line !== "") };
}

/**
 * Clicks the export button of the file `type` on the page („Eksportuj CSV”, „Eksportuj ceny”), follows the link of the message to „Eksporty”, waits until the
 * worker writes the file (the newest job is the first row) and downloads it through the signed address of Garage
 * (docs/features/csv-transfer/spec.md, P1, P2, S2).
 */
export async function exportCsv(page: Page, type: string): Promise<CsvFile> {
  const button = page.locator(`[data-export="${type}"]`);
  await button.getByTestId("csv-export").click();
  await expect(button.getByTestId("csv-export-status")).toContainText("Eksport dodany do kolejki.");
  await button.getByTestId("csv-export-link").click();
  const row = page.getByTestId("export-row").first();
  await expect(row.getByTestId("export-status")).toHaveText("Gotowy", { timeout: 60_000 });
  const download = page.waitForEvent("download");
  await row.getByTestId("export-download").click();
  return readCsv(await download);
}
