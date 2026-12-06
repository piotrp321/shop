import { expect, type Page } from "@playwright/test";

const BOM = "﻿";

/**
 * Clicks „Eksportuj CSV” of the list on the page and gives the name and the lines of the file the browser saved (read
 * from the download's stream: the e2e project has no Node APIs, and the response body of the browser's network log loses
 * the byte order mark). The file starts with the BOM and its lines end with CRLF (docs/features/product-csv/spec.md).
 */
export async function downloadCsv(page: Page): Promise<{ name: string; lines: string[] }> {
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
