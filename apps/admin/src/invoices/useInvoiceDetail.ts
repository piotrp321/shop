import { type MaybeRefOrGetter, onMounted, onUnmounted, ref, toValue, watch } from "vue";
import { getApiClient } from "@/api/client";
import { fieldMessages, problemDetail, splitViolations } from "@/api/problem";
import type { components } from "@/api/schema";
import { settleWrite } from "@/composables/formRequests";

export type Invoice = components["schemas"]["BackofficeInvoice"];
export type CorrectBuyerBody = Omit<components["schemas"]["CorrectBuyerRequest"], "version">;
export type BuyerField = keyof CorrectBuyerBody;
export type InvoiceFile = "pdf" | "xml" | "upo";

export const NOT_FOUND_MESSAGE = "Nie znaleźliśmy dokumentu.";
export const FORBIDDEN_MESSAGE = "Nie masz dostępu do faktur.";
const ACTION_FORBIDDEN_MESSAGE = "Nie masz uprawnień do tej akcji.";
const BUSY_MESSAGE = "Poprzednia akcja jeszcze trwa.";

export const RESEND_UNKNOWN_MESSAGE = "Nie wiemy, czy e-mail został wysłany. Sprawdź skrzynkę klienta przed ponownym wysłaniem.";
export const RETRY_UNKNOWN_MESSAGE = "Nie wiemy, czy dokument wrócił do kolejki KSeF. Odśwież kartę, żeby sprawdzić jego stan.";
export const CORRECTION_UNKNOWN_MESSAGE = "Nie wiemy, czy korekta została wystawiona. Odśwież kartę i sprawdź dokumenty powiązane przed ponowieniem.";
export const CORRECTION_CONFLICT_MESSAGE = "Dokument zmienił się w międzyczasie albo nie jest już bieżącą fakturą zamówienia. Karta pokazuje jego aktualny stan.";

const BUYER_FIELDS: readonly BuyerField[] = ["type", "name", "nip", "street", "postalCode", "city"];

/** How an action of the card ended: `done` with what the API said, a refusal or an answer that proves nothing. */
export type ActionResult = { status: "done"; message?: string } | { status: "failed"; message: string } | { status: "unknown"; message: string } | { status: "ignored" };

/** How the correction of the buyer ended; `invalid` carries the messages at the fields. */
export type CorrectionResult =
  | { status: "saved" }
  | { status: "invalid"; fields: Partial<Record<BuyerField, string>>; message: string | null }
  | { status: "conflict"; message: string }
  | { status: "failed"; message: string }
  | { status: "unknown"; message: string }
  | { status: "ignored" };

/** The file of a document, or what the panel says when the API did not give it. */
export type FileResult = { file: Blob; fileName: string } | { error: string };

function loadFailureMessage(status: number): string {
  return status === 403 ? FORBIDDEN_MESSAGE : `Nie udało się pobrać dokumentu (HTTP ${status}).`;
}

/** The name the API gives the file (`FV-1-12-2026.pdf`, `UPO-FV-1-12-2026.xml`). */
export function fileNameOf(number: string, file: InvoiceFile): string {
  const base = number.replaceAll("/", "-");
  return file === "upo" ? `UPO-${base}.xml` : `${base}.${file}`;
}

/** A refusal of an action said by the API's `detail`, else by its status. */
function refusal(status: number, body: unknown, what: string): string {
  if (status === 403) {
    return ACTION_FORBIDDEN_MESSAGE;
  }
  if (status === 404) {
    return NOT_FOUND_MESSAGE;
  }
  return problemDetail(body) ?? `Nie udało się ${what} (HTTP ${status}).`;
}

/** Reads a file of a document (PDF, XML, UPO) as a blob, or says why the API did not give it; shared by the card and the list. */
export async function readInvoiceFile(invoiceId: string, number: string, kind: InvoiceFile): Promise<FileResult> {
  const path = { invoiceId };
  try {
    const client = getApiClient();
    const answer =
      kind === "pdf"
        ? await client.GET("/api/v1/admin/invoices/{invoiceId}/pdf", { params: { path }, parseAs: "blob" })
        : kind === "xml"
          ? await client.GET("/api/v1/admin/invoices/{invoiceId}/xml", { params: { path }, parseAs: "blob" })
          : await client.GET("/api/v1/admin/invoices/{invoiceId}/upo", { params: { path }, parseAs: "blob" });
    if (answer.data) {
      return { file: answer.data, fileName: fileNameOf(number, kind) };
    }
    const status = answer.response.status;
    return { error: status === 409 ? "UPO jest tylko dla dokumentu przyjętego w KSeF. Odśwież kartę." : refusal(status, undefined, "pobrać pliku") };
  } catch {
    return { error: "Nie udało się pobrać pliku. Sprawdź połączenie z API." };
  }
}

/**
 * The card of a document of the panel (docs/features/invoicing/spec.md, F15): the document as the API sent it, its files
 * and its actions. Which actions there are is `actions` of the API; the panel computes nothing. The actions share one
 * lock (`busy`), so an answer of one never replaces the newer card of another; an action whose answer comes after the
 * view moved to another document is ignored. Only the newest read may change the card.
 */
export function useInvoiceDetail(invoiceId: MaybeRefOrGetter<string>) {
  const invoice = ref<Invoice | null>(null);
  const loading = ref(false);
  const error = ref<string | null>(null);
  const forbidden = ref(false);
  const notFound = ref(false);
  const busy = ref(false);

  let latest = 0;

  async function load(): Promise<void> {
    const request = ++latest;
    loading.value = true;
    try {
      const result = await getApiClient().GET("/api/v1/admin/invoices/{invoiceId}", { params: { path: { invoiceId: toValue(invoiceId) } } });
      if (request !== latest) {
        return;
      }
      if (result.data) {
        invoice.value = result.data;
        error.value = null;
        forbidden.value = false;
        notFound.value = false;
      } else if (result.response.status === 404) {
        invoice.value = null;
        error.value = null;
        forbidden.value = false;
        notFound.value = true;
      } else {
        error.value = loadFailureMessage(result.response.status);
        forbidden.value = result.response.status === 403;
        notFound.value = false;
      }
    } catch {
      if (request === latest) {
        error.value = "Nie udało się pobrać dokumentu. Sprawdź połączenie z API.";
        forbidden.value = false;
        notFound.value = false;
      }
    } finally {
      if (request === latest) {
        loading.value = false;
      }
    }
  }

  /** Shows the card of an answer of an action: it is newer than any read in flight, which is dropped. */
  function adopt(card: Invoice): void {
    latest++;
    loading.value = false;
    invoice.value = card;
    error.value = null;
  }

  /** Runs an action under the lock of the card; null when another one runs or the view moved meanwhile. */
  async function exclusive<T>(action: (current: Invoice) => Promise<T>): Promise<T | "busy" | "ignored"> {
    const current = invoice.value;
    if (current === null || busy.value) {
      return "busy";
    }
    busy.value = true;
    const sentFor = toValue(invoiceId);
    try {
      const result = await action(current);
      return toValue(invoiceId) === sentFor ? result : "ignored";
    } finally {
      busy.value = false;
    }
  }

  /** Reads a file of the document (PDF, XML, UPO); it changes nothing, so it does not take the lock. */
  async function file(kind: InvoiceFile): Promise<FileResult> {
    const current = invoice.value;
    return current === null ? { error: NOT_FOUND_MESSAGE } : readInvoiceFile(current.invoiceId, current.number, kind);
  }

  /** Sends the email with the PDF again to the address of the document. */
  async function resendEmail(): Promise<ActionResult> {
    const result = await exclusive(async (current): Promise<ActionResult> => {
      const verdict = await settleWrite(getApiClient().POST("/api/v1/admin/invoices/{invoiceId}/email", { params: { path: { invoiceId: current.invoiceId } } }));
      if (verdict.kind === "success") {
        return { status: "done", message: `Wysłaliśmy dokument na adres ${verdict.data.email}.` };
      }
      if (verdict.kind === "unknown") {
        return { status: "unknown", message: RESEND_UNKNOWN_MESSAGE };
      }
      return { status: "failed", message: refusal(verdict.status, verdict.body, "wysłać e-maila") };
    });
    return result === "busy" ? { status: "failed", message: BUSY_MESSAGE } : result === "ignored" ? { status: "ignored" } : result;
  }

  /** Queues a document rejected in KSeF again; the card of the answer replaces the one shown. */
  async function retryKsef(): Promise<ActionResult> {
    const result = await exclusive(async (current): Promise<ActionResult> => {
      const verdict = await settleWrite(getApiClient().POST("/api/v1/admin/invoices/{invoiceId}/ksef-retry", { params: { path: { invoiceId: current.invoiceId } } }));
      if (verdict.kind === "success") {
        return { status: "done", message: "Dokument wrócił do kolejki KSeF." };
      }
      if (verdict.kind === "unknown") {
        return { status: "unknown", message: RETRY_UNKNOWN_MESSAGE };
      }
      return { status: "failed", message: refusal(verdict.status, verdict.body, "ponowić wysyłki do KSeF") };
    });
    if (result === "busy") {
      return { status: "failed", message: BUSY_MESSAGE };
    }
    if (result === "ignored") {
      return { status: "ignored" };
    }
    // A done retry or a 409 (the state changed): the card is read again either way, so it shows the state now.
    if (result.status !== "unknown") {
      await load();
    }
    return result;
  }

  /** Corrects the buyer of the invoice at the version shown; the card of the answer, with the new documents, replaces it. */
  async function correctBuyer(body: CorrectBuyerBody): Promise<CorrectionResult> {
    // The card of the answer is adopted only after `exclusive` checked that the view still shows this document.
    let answered: Invoice | null = null;
    const result = await exclusive(async (current): Promise<CorrectionResult> => {
      const verdict = await settleWrite(
        getApiClient().POST("/api/v1/admin/invoices/{invoiceId}/buyer-correction", { params: { path: { invoiceId: current.invoiceId } }, body: { version: current.version, ...body } }),
      );
      if (verdict.kind === "success") {
        answered = verdict.data;
        return { status: "saved" };
      }
      if (verdict.kind === "unknown") {
        return { status: "unknown", message: CORRECTION_UNKNOWN_MESSAGE };
      }
      switch (verdict.status) {
        case 422: {
          const { fields, message } = splitViolations(verdict.body, (path) => (BUYER_FIELDS as readonly string[]).includes(path), "API odrzuciło dane nabywcy (HTTP 422).");
          return { status: "invalid", fields: fieldMessages(fields) as Partial<Record<BuyerField, string>>, message };
        }
        case 409:
          return { status: "conflict", message: problemDetail(verdict.body) ?? CORRECTION_CONFLICT_MESSAGE };
        default:
          return { status: "failed", message: refusal(verdict.status, verdict.body, "wystawić korekty") };
      }
    });
    if (result === "busy") {
      return { status: "failed", message: BUSY_MESSAGE };
    }
    if (result === "ignored") {
      return { status: "ignored" };
    }
    if (answered !== null) {
      adopt(answered);
    }
    if (result.status === "conflict") {
      await load();
    }
    return result;
  }

  watch(
    () => toValue(invoiceId),
    () => {
      invoice.value = null;
      error.value = null;
      notFound.value = false;
      void load();
    },
  );

  onMounted(() => {
    void load();
  });

  onUnmounted(() => {
    latest++;
  });

  return { invoice, loading, error, forbidden, notFound, busy, retry: load, file, resendEmail, retryKsef, correctBuyer };
}
