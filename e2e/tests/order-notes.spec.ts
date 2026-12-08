import { expect, test } from "@playwright/test";
import { staff } from "../support/accounts";
import { exportCsv } from "../support/csv";
import { ensurePaidOrder, openPanelAs } from "../support/panel-orders";
import { urls } from "../support/urls";

// The internal notes of an order and the CSV export of the list of orders (docs/features/admin-tools/spec.md, N7;
// docs/features/csv-transfer/spec.md, P1).
// The order is a paid one the stack has (a stack without one gets it from Jan); the test only adds a note to it.

test("support adds an internal note to an order, sees it on the timeline after a reload, and exports the order found by its number", async ({ browser }) => {
  // A stack without a paid order gets one from Jan (the shard of this file may have none).
  test.setTimeout(120_000);
  const panel = await openPanelAs(browser, staff.support);
  try {
    const { page } = panel;
    await ensurePaidOrder(browser, page);
    await page.goto(`${urls.admin}/orders?status=paid`);
    const number = (await page.getByTestId("order-row").first().getByTestId("number").textContent())?.trim() ?? "";
    expect(number).not.toBe("");

    await page.getByTestId("order-row").first().getByTestId("number").click();
    await expect(page.getByRole("heading", { level: 1, name: `Zamówienie ${number}` })).toBeVisible();
    const text = `E2E ${Date.now()}: klient dzwonił.\nProsi o dostawę po 16.`;
    await page.getByLabel("Nowa notatka").fill(text);
    await page.getByRole("button", { name: "Dodaj notatkę" }).click();

    await expect(page.getByTestId("order-note-status")).toHaveText("Notatka dodana.");
    await expect(page.getByLabel("Nowa notatka")).toHaveValue("");
    const note = page.getByTestId("timeline-note").filter({ hasText: text.split("\n")[0]! });
    await expect(note.getByTestId("history-actor")).toHaveText(staff.support.username);
    await expect(note.getByTestId("timeline-note-text"), "the lines of the note are kept").toHaveJSProperty("textContent", text);

    await page.reload();
    await expect(page.getByTestId("timeline-note").filter({ hasText: text.split("\n")[0]! })).toHaveCount(1);

    await page.goto(`${urls.admin}/orders?q=${encodeURIComponent(number)}`);
    await expect(page.getByTestId("order-row")).toHaveCount(1);
    const { name, lines } = await exportCsv(page);
    expect(name).toMatch(/^zamowienia-\d{4}-\d{2}-\d{2}-\d{4}\.csv$/);
    expect(lines[0]).toBe("numer;zlozone;status;email;klient;wartosc_brutto;waluta;sztuk;zwrot_kwota;zwrot_termin;zwrot_wykonany;id_zamowienia");
    expect(lines).toHaveLength(2);
    expect(lines[1]).toMatch(new RegExp(`^${number};"?\\d{4}-\\d{2}-\\d{2} \\d{2}:\\d{2}:\\d{2}"?;Opłacone;`));
    expect(lines.join("\n"), "the notes are not in the export").not.toContain("klient dzwonił");
  } finally {
    await panel.close();
  }
});
