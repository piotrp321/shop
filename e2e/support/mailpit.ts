import { urls } from "./urls";

const TIMEOUT_MS = 30_000;
const POLL_INTERVAL_MS = 500;

async function getJson<T>(path: string): Promise<T> {
  const response = await fetch(`${urls.mailpit}${path}`);
  if (!response.ok) {
    throw new Error(`Mailpit ${path} answered ${response.status}`);
  }
  return (await response.json()) as T;
}

/** The ID of the newest message addressed to `to`, or null when there is none (Mailpit lists the newest first). */
export async function latestEmailId(to: string): Promise<string | null> {
  const found = await getJson<{ messages: { ID: string }[] }>(`/api/v1/search?query=${encodeURIComponent(`to:${to}`)}`);
  return found.messages[0]?.ID ?? null;
}

/** Waits (up to 30 s) for a message addressed to `to` and returns its HTML body. */
export async function waitForEmail(to: string): Promise<{ html: string }> {
  const email = await newEmail(to, undefined, TIMEOUT_MS);
  if (email === null) {
    throw new Error(`No e-mail to ${to} arrived in Mailpit within ${TIMEOUT_MS / 1000} s`);
  }
  return email;
}

/**
 * Waits (up to `timeoutMs`) for a message addressed to `to` that is newer than the message `after` (an ID from
 * `latestEmailId`, null when there was none; undefined: any message) and returns its HTML body, or null when none
 * arrived. For an address that gets a message more than once, where the newest one in Mailpit may be an earlier one.
 */
export async function newEmail(to: string, after: string | null | undefined, timeoutMs: number): Promise<{ html: string } | null> {
  const deadline = Date.now() + timeoutMs;
  while (Date.now() < deadline) {
    const id = await latestEmailId(to);
    if (id !== null && (after === undefined || id !== after)) {
      const message = await getJson<{ HTML: string }>(`/api/v1/message/${id}`);
      return { html: message.HTML };
    }
    await new Promise((resolve) => setTimeout(resolve, POLL_INTERVAL_MS));
  }
  return null;
}

/**
 * The e-mails of an order, told apart by their subjects: the confirmation of the placement, the payment received, the
 * shipment and the cancellation by the staff.
 */
const ORDER_EMAIL_SUBJECTS = {
  confirmation: (number: string) => `Potwierdzenie zamówienia ${number}`,
  payment: (number: string) => `Płatność przyjęta – zamówienie ${number}`,
  shipped: (number: string) => `Zamówienie ${number} wysłane`,
  cancelled: (number: string) => `Zamówienie ${number} anulowane`,
} as const;

/**
 * Waits (up to 30 s) for an e-mail of the order `number` to `to` and returns its subject and text: the confirmation of
 * the placement (default), the payment received, the shipment or the cancellation. Searching by address and subject
 * matters: the same address (a demo account) gets e-mails for every order of every run, and one order sends several
 * e-mails.
 */
export async function waitForOrderEmail(
  to: string,
  number: string,
  kind: keyof typeof ORDER_EMAIL_SUBJECTS = "confirmation",
): Promise<{ subject: string; text: string }> {
  const query = `to:"${to}" subject:"${ORDER_EMAIL_SUBJECTS[kind](number)}"`;
  const deadline = Date.now() + TIMEOUT_MS;
  while (Date.now() < deadline) {
    const found = await getJson<{ messages: { ID: string }[] }>(`/api/v1/search?query=${encodeURIComponent(query)}`);
    const first = found.messages[0];
    if (first) {
      const message = await getJson<{ Subject: string; Text: string }>(`/api/v1/message/${first.ID}`);
      return { subject: message.Subject, text: message.Text };
    }
    await new Promise((resolve) => setTimeout(resolve, POLL_INTERVAL_MS));
  }
  throw new Error(`No ${kind} e-mail to ${to} for ${number} arrived in Mailpit within ${TIMEOUT_MS / 1000} s`);
}

/** A PDF attachment of an e-mail: its file name, content type and the first bytes read as text. */
export interface PdfAttachment {
  fileName: string;
  contentType: string;
  /** The first five bytes of the file as text; a PDF starts with "%PDF-". */
  header: string;
}

/**
 * Waits (up to 30 s) for the e-mail with an invoice (`invoice`: "Faktura nr … do zamówienia …") or a correction
 * (`correction`: "Faktura korygująca nr … do zamówienia …") of the order `number` to `to`, and returns its subject, its
 * text and the attachment (docs/features/invoicing/spec.md, F11). The attachment is fetched from Mailpit, so its
 * content type and bytes are the ones the buyer gets.
 */
export async function waitForInvoiceEmail(
  to: string,
  number: string,
  kind: "invoice" | "correction",
): Promise<{ subject: string; text: string; attachments: PdfAttachment[] }> {
  const prefix = kind === "invoice" ? "Faktura nr" : "Faktura korygująca nr";
  const query = `to:"${to}" subject:"${prefix}" subject:"do zamówienia ${number}"`;
  const deadline = Date.now() + TIMEOUT_MS;
  while (Date.now() < deadline) {
    const found = await getJson<{ messages: { ID: string }[] }>(`/api/v1/search?query=${encodeURIComponent(query)}`);
    const first = found.messages[0];
    if (first) {
      const message = await getJson<{ Subject: string; Text: string; Attachments: { PartID: string; FileName: string; ContentType: string }[] }>(
        `/api/v1/message/${first.ID}`,
      );
      const attachments: PdfAttachment[] = [];
      for (const attachment of message.Attachments) {
        const response = await fetch(`${urls.mailpit}/api/v1/message/${first.ID}/part/${attachment.PartID}`);
        if (!response.ok) {
          throw new Error(`Mailpit attachment ${attachment.FileName} answered ${response.status}`);
        }
        const header = new TextDecoder().decode((await response.arrayBuffer()).slice(0, 5));
        attachments.push({ fileName: attachment.FileName, contentType: attachment.ContentType, header });
      }
      return { subject: message.Subject, text: message.Text, attachments };
    }
    await new Promise((resolve) => setTimeout(resolve, POLL_INTERVAL_MS));
  }
  throw new Error(`No ${kind} e-mail to ${to} for ${number} arrived in Mailpit within ${TIMEOUT_MS / 1000} s`);
}
