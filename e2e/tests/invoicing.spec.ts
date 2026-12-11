import { expect, test, type Page } from "@playwright/test";
import { customers, staff } from "../support/accounts";
import { waitForInvoiceEmail } from "../support/mailpit";
import { historyEntry, openOrderHistory, placeAndPayOrder } from "../support/orders";
import { openMenuItem } from "../support/panel-menu";
import { confirmWithNote, openOrderDetail, openOrderList, openPanelAs } from "../support/panel-orders";
import { WEBHOOK_TIMEOUT_MS } from "../support/payment";
import { logInAs } from "../support/shop";

// The flow of an invoice (docs/features/invoicing/spec.md, F3, F5, F9, F11, F13, F15, F18): Jan orders two units with
// other details for the invoice (a company), pays, the panel ships the order, the buyer gets the invoice by e-mail and
// downloads it in the account, a partial return gives the correction, and the mock KSeF accepts both documents. The test
// takes two units of Tempo 600 (45 units, fixtures/stock.yaml) for good, like order-management.spec.ts.
const PRODUCT = "Buty szosowe Norvane Tempo 600";
const BUYER = { name: "E2E Firma Testowa Sp. z o.o.", nip: "5260250274", street: "ul. Prosta 51", postalCode: "00-838", city: "Warszawa" };
const PDF_HEADER = "%PDF-";
// The limit of a test: the payment webhook, the panel login, the e-mails (30 s each), the mock KSeF (it takes the
// invoice, and only then the correction, through the workers) and 120 s for the rest of the steps.
const INVOICING_FLOW_TIMEOUT_MS = WEBHOOK_TIMEOUT_MS + 2 * 15_000 + 3 * 30_000 + 2 * WEBHOOK_TIMEOUT_MS + 120_000;

/** Fills „Inne dane do faktury” of the checkout with a company; the customer may have remembered details from an earlier run. */
async function fillBillingDetails(page: Page): Promise<void> {
  await page.getByLabel("Inne dane do faktury").setChecked(true);
  const billing = page.getByRole("group", { name: "Dane do faktury" });
  await billing.getByRole("radio", { name: "Firma" }).check();
  await billing.getByLabel("Nazwa firmy").fill(BUYER.name);
  await billing.getByLabel("NIP").fill(BUYER.nip);
  await billing.getByLabel("Ulica i numer").fill(BUYER.street);
  await billing.getByLabel("Kod pocztowy").fill(BUYER.postalCode);
  await billing.getByLabel("Miejscowość").fill(BUYER.city);
}

/**
 * Removes the details for the invoice the store remembers for the customer (F4): an order with them saves them, and the
 * checkout of every later test of the customer would then show the fields for the invoice, so the test leaves none.
 */
async function forgetBillingDetails(page: Page): Promise<void> {
  await page.goto("/konto/dane-do-faktury");
  await expect(page.getByRole("heading", { level: 2, name: "Dane do faktury" })).toBeVisible();
  const remove = page.getByRole("button", { name: "Usuń dane" });
  await expect(remove.or(page.getByText("Nie masz zapamiętanych danych do faktury."))).toBeVisible();
  if ((await remove.count()) > 0) {
    await remove.click();
    await expect(page.getByText("Usunęliśmy dane do faktury.")).toBeVisible();
  }
}

/** Opens „Faktury” of the panel from its menu and searches the documents of the order by its number. */
async function searchInvoices(admin: Page, orderNumber: string): Promise<void> {
  await openMenuItem(admin, "Faktury", "Zamówienia");
  await expect(admin.getByRole("heading", { level: 1, name: "Faktury" })).toBeVisible();
  const search = admin.getByRole("searchbox", { name: "Szukaj faktury po numerze dokumentu, numerze zamówienia lub NIP" });
  await search.fill(orderNumber);
  await search.press("Enter");
}

/** Reads the PDF the customer saves with „Pobierz PDF” (the e2e project has no Node APIs, so the stream is read in chunks). */
async function downloadedPdf(page: Page, documentNumber: string): Promise<{ name: string; header: string }> {
  const button = page.getByRole("listitem").filter({ hasText: documentNumber }).getByRole("button", { name: /^Pobierz PDF/ });
  await expect(button).toBeVisible();
  const [file] = await Promise.all([page.waitForEvent("download"), button.click()]);
  const chunks: BlobPart[] = [];
  for await (const chunk of await file.createReadStream()) {
    chunks.push(chunk);
  }
  const bytes = await new Blob(chunks).arrayBuffer();
  return { name: file.suggestedFilename(), header: new TextDecoder().decode(bytes.slice(0, PDF_HEADER.length)) };
}

test("a company invoice reaches the buyer by e-mail and in the account, a partial return gives the correction, and the mock KSeF accepts both", async ({
  page,
  browser,
}) => {
  test.setTimeout(INVOICING_FLOW_TIMEOUT_MS);
  let invoiceNumber = "";
  let correctionNumber = "";
  let refund = "";

  const { number } = await test.step("Jan orders two units with the details of a company for the invoice and pays", async () => {
    await page.goto("/");
    await logInAs(page, customers.jan);
    await forgetBillingDetails(page);
    const placed = await placeAndPayOrder(page, PRODUCT, "Karta płatnicza (demo)", { units: 2, beforePlacing: fillBillingDetails });
    // A paid, not shipped order has no document yet.
    await page.goto("/konto/dane-do-faktury");
    await expect(page.getByLabel("Nazwa firmy")).toHaveValue(BUYER.name);
    await expect(page.getByLabel("NIP")).toHaveValue(BUYER.nip);
    await openOrderHistory(page);
    await historyEntry(page, placed.number).getByRole("link", { name: placed.number, exact: true }).click();
    await expect(page.getByRole("heading", { level: 2, name: `Zamówienie ${placed.number}` })).toBeVisible();
    await expect(page.getByText("Faktura pojawi się po wysłaniu zamówienia.")).toBeVisible();
    return placed;
  });

  const panel = await openPanelAs(browser, staff.admin);
  const admin = panel.page;
  try {
    await test.step("the panel ships the order, which issues the invoice", async () => {
      await openOrderList(admin);
      await openOrderDetail(admin, number);
      await expect(admin.getByTestId("status")).toHaveText("Opłacone");
      await admin.getByTestId("action-ship").click();
      await confirmWithNote(admin, "E2E: wysyłka z fakturą");
      await expect(admin.getByTestId("status")).toHaveText("Wysłane");
    });

    await test.step("the buyer gets the e-mail with the invoice as a PDF", async () => {
      const email = await waitForInvoiceEmail(customers.jan.email, number, "invoice");
      const match = /^Faktura nr (FV\/\d+\/\d{2}\/\d{4}) do zamówienia (R-\d+)$/.exec(email.subject);
      expect(match?.[2], `the subject "${email.subject}" names the order`).toBe(number);
      invoiceNumber = match?.[1] ?? "";
      expect(invoiceNumber).not.toBe("");
      expect(email.attachments).toHaveLength(1);
      expect(email.attachments[0]?.contentType).toBe("application/pdf");
      expect(email.attachments[0]?.header, "the attachment is a PDF").toBe(PDF_HEADER);
    });

    await test.step("Jan downloads the invoice in his account", async () => {
      await openOrderHistory(page);
      await historyEntry(page, number).getByRole("link", { name: number, exact: true }).click();
      await expect(page.getByTestId("order-status")).toHaveText("Wysłane");
      const documents = page.getByRole("list", { name: "Dokumenty zamówienia" });
      await expect(documents.getByRole("listitem")).toHaveCount(1);
      await expect(documents).toContainText(`Faktura ${invoiceNumber}`);
      const file = await downloadedPdf(page, invoiceNumber);
      expect(file.header, "the downloaded file is a PDF").toBe(PDF_HEADER);
      expect(file.name).toContain(invoiceNumber.replaceAll("/", "-"));
    });

    await test.step("the invoice in the panel has the buyer of the checkout", async () => {
      await searchInvoices(admin, number);
      const rows = admin.getByTestId("invoice-row");
      await expect(rows).toHaveCount(1);
      await expect(rows.first().getByTestId("invoice-number")).toHaveText(invoiceNumber);
      await expect(rows.first().getByTestId("invoice-kind")).toHaveText("Faktura VAT");
      await expect(rows.first().getByTestId("buyer-name")).toHaveText(BUYER.name);
      await expect(rows.first().getByTestId("buyer-nip")).toContainText(BUYER.nip);
      await rows.first().getByTestId("invoice-number").click();
      await expect(admin.getByRole("heading", { level: 1 })).toContainText(invoiceNumber);
      await expect(admin.getByTestId("order-link")).toHaveText(number);
      await expect(admin.getByTestId("buyer")).toContainText(BUYER.name);
      await expect(admin.getByTestId("buyer")).toContainText(BUYER.nip);
      await expect(admin.getByTestId("buyer")).toContainText(`${BUYER.postalCode} ${BUYER.city}`);
      await expect(admin.getByTestId("line-row")).toHaveCount(1);
    });

    await test.step("the panel takes back one of the two units, which gives the correction", async () => {
      await openOrderList(admin);
      await openOrderDetail(admin, number);
      // A parcel that was not delivered comes back whole; a part of the order comes back after the delivery.
      await admin.getByTestId("action-deliver").click();
      await confirmWithNote(admin, "E2E: paczka doręczona");
      await expect(admin.getByTestId("status")).toHaveText("Dostarczone");
      await admin.getByTestId("action-return").click();
      const dialog = admin.getByTestId("change-dialog");
      const quantity = dialog.getByTestId("return-quantity");
      await expect(quantity).toHaveValue("2");
      await quantity.fill("1");
      const quote = dialog.getByTestId("return-quote");
      await expect(quote).toContainText("Kwota zwrotu:");
      refund = ((await quote.innerText()).match(/(\d[\d\s ]*,\d{2})/)?.[1] ?? "").trim();
      expect(refund, "the quote of the return has an amount").not.toBe("");
      await confirmWithNote(admin, "E2E: zwrot jednej sztuki");
      // One of two units came back: the order stays delivered.
      await expect(admin.getByTestId("status")).toHaveText("Dostarczone");
    });

    await test.step("the buyer gets the correction by e-mail and in the account", async () => {
      const email = await waitForInvoiceEmail(customers.jan.email, number, "correction");
      const match = /^Faktura korygująca nr (KOR\/\d+\/\d{2}\/\d{4}) do zamówienia (R-\d+)$/.exec(email.subject);
      expect(match?.[2], `the subject "${email.subject}" names the order`).toBe(number);
      correctionNumber = match?.[1] ?? "";
      expect(correctionNumber).not.toBe("");
      expect(email.attachments[0]?.contentType).toBe("application/pdf");
      expect(email.attachments[0]?.header, "the attachment is a PDF").toBe(PDF_HEADER);

      await page.reload();
      const documents = page.getByRole("list", { name: "Dokumenty zamówienia" });
      await expect(documents.getByRole("listitem")).toHaveCount(2);
      await expect(documents.getByRole("listitem").nth(0)).toContainText(`Faktura ${invoiceNumber}`);
      await expect(documents.getByRole("listitem").nth(1)).toContainText(`Faktura korygująca ${correctionNumber}`);
      const file = await downloadedPdf(page, correctionNumber);
      expect(file.header, "the downloaded correction is a PDF").toBe(PDF_HEADER);
    });

    await test.step("the panel lists both documents and the mock KSeF accepts them, the correction after the invoice", async () => {
      await searchInvoices(admin, number);
      const rows = admin.getByTestId("invoice-row");
      await expect(rows).toHaveCount(2);
      const correction = rows.filter({ has: admin.getByTestId("invoice-number").filter({ hasText: correctionNumber }) });
      await expect(correction.getByTestId("invoice-kind")).toHaveText("Korekta – zwrot");
      await expect(correction.getByTestId("total-gross")).toContainText(refund);
      await expect(correction.getByTestId("total-gross"), "a correction takes the money back").toContainText(/^[-−–]/);

      // The workers take the documents to the mock KSeF one after another: the card shows the accepted status with
      // the number of KSeF. The card is read again until then.
      for (const [documentNumber, kind] of [[invoiceNumber, "Faktura VAT"], [correctionNumber, "Korekta – zwrot"]] as const) {
        await admin.getByTestId("invoice-number").filter({ hasText: documentNumber }).click();
        await expect(admin.getByRole("heading", { level: 1 })).toContainText(documentNumber);
        await expect(async () => {
          await admin.reload();
          await expect(admin.getByTestId("ksef-status")).toHaveText("KSeF: Przyjęty", { timeout: 3_000 });
        }, `the mock KSeF accepts ${documentNumber}`).toPass({ timeout: WEBHOOK_TIMEOUT_MS });
        await expect(admin.getByTestId("ksef-number")).not.toBeEmpty();
        await expect(admin.getByTestId("order-link")).toHaveText(number);
        if (kind === "Korekta – zwrot") {
          await expect(admin.getByTestId("corrected-link")).toContainText(invoiceNumber);
          await expect(admin.getByTestId("correction-reason")).toContainText("Zwrot towaru");
        }
        await searchInvoices(admin, number);
        await expect(admin.getByTestId("invoice-row")).toHaveCount(2);
      }
    });
  } finally {
    await panel.close();
    await forgetBillingDetails(page);
  }
});
