import { getApiClient, putSignedPart } from "@/api/client";
import { problemDetail, violationsOf } from "@/api/problem";
import type { components } from "@/api/schema";
import { canImportPrices, canImportProducts, canImportStock } from "@/auth/permissions";
import { OVERLOAD_MESSAGE } from "@/composables/listOverload";
import type { StaffMe } from "@/stores/auth";
import type { TransferBadgeVariant } from "./csvExport";

export type ImportJob = components["schemas"]["ImportResponse"];

/** The data a CSV file changes (docs/features/csv-transfer/spec.md, I1). */
export type ImportType = "products" | "prices" | "stock";

const TYPES: Record<ImportType, { label: string; allowed: (staff: StaffMe | null) => boolean }> = {
  products: { label: "Produkty", allowed: canImportProducts },
  prices: { label: "Ceny", allowed: canImportPrices },
  stock: { label: "Stany magazynowe", allowed: canImportStock },
};

/** The Polish name of the data an import changes; a type the panel does not know is shown as the API sent it. */
export function importTypeLabel(type: string): string {
  return type in TYPES ? TYPES[type as ImportType].label : type;
}

/** The types the staff member may import (U2), in the order of the form; only hides choices, the API checks it. */
export function importTypesFor(staff: StaffMe | null): { value: ImportType; label: string }[] {
  return (Object.keys(TYPES) as ImportType[]).filter((type) => TYPES[type].allowed(staff)).map((type) => ({ value: type, label: TYPES[type].label }));
}

/** Whether the value is a type the panel knows: the address of the list of the imports is closed to these. */
export const isImportType = (value: string): value is ImportType => Object.hasOwn(TYPES, value);

/** The statuses of an import job with their Polish names and the colour of their badge: the list and its filter use these. */
export const IMPORT_STATUSES: Record<ImportJob["status"], { label: string; variant: TransferBadgeVariant }> = {
  pending: { label: "Oczekuje na plik", variant: "neutral" },
  validating: { label: "Walidacja", variant: "info" },
  awaiting_approval: { label: "Do zatwierdzenia", variant: "warning" },
  running: { label: "W toku", variant: "info" },
  completed: { label: "Zakończony", variant: "success" },
  completed_with_errors: { label: "Zakończony z błędami", variant: "warning" },
  failed: { label: "Nieudany", variant: "danger" },
  cancelled: { label: "Anulowany", variant: "neutral" },
};

/** Whether the staff member may import anything: the menu item, the route „Importy” and „Nowy import”. */
export function canImportAny(staff: StaffMe | null): boolean {
  return importTypesFor(staff).length > 0;
}

/** The parts sent at the same time: with parts of 16 MiB the panel holds at most three of them in memory. */
export const PART_CONCURRENCY = 3;
/** The tries of one part, each with a new address: a failed or expired PUT is tried again (I1). */
export const PART_ATTEMPTS = 3;

/** SHA-256 of a part in base64, the form the API signs and the storage checks (S6). */
export async function sha256Base64(data: ArrayBuffer): Promise<string> {
  const digest = new Uint8Array(await crypto.subtle.digest("SHA-256", data));
  return btoa(String.fromCharCode(...digest));
}

/** How the sending of a file ended: the job (its validation started), or what the panel says and where. */
export type ImportUploadResult = { job: ImportJob } | { error: string; field: "type" | "file" | null };

const OFFLINE = "Nie udało się wysłać pliku. Sprawdź połączenie i spróbuj ponownie.";
const PART_FAILED = "Nie udało się wysłać części pliku. Sprawdź połączenie i spróbuj ponownie.";

function createFailure(status: number, body: unknown): ImportUploadResult {
  if (status === 422) {
    const violation = violationsOf(body)[0];
    return { error: violation?.title ?? problemDetail(body) ?? "Nie można zaimportować tego pliku.", field: violation?.propertyPath === "type" ? "type" : "file" };
  }
  switch (status) {
    case 403:
      return { error: "Nie masz uprawnień do tego importu.", field: null };
    case 429:
      return { error: problemDetail(body) ?? "Masz już 2 importy w toku. Poczekaj na ich zakończenie.", field: null };
    case 503:
      return { error: OVERLOAD_MESSAGE, field: null };
    default:
      return { error: `Nie udało się rozpocząć importu (HTTP ${status}).`, field: null };
  }
}

/** Thrown inside the sending to end it with a message: the job is cancelled, so its upload is aborted. */
class UploadStopped extends Error {}

/**
 * Sends a CSV file for an import (docs/features/csv-transfer/spec.md, I1): the job, then the parts straight to the storage,
 * `PART_CONCURRENCY` at a time, each with a fresh signed address and its SHA-256, tried `PART_ATTEMPTS` times, then the
 * completion, which checks the header. A refused header is a message at the file. When the sending stops midway (a part
 * that does not go, the signal) or the completion says a part did not arrive (422), the job is cancelled, so nothing is
 * left waiting for the file; a completion without an answer or with a 5xx may have started the job, so it stays.
 */
export async function uploadImport(type: ImportType, file: File, onProgress: (sent: number) => void, signal?: AbortSignal): Promise<ImportUploadResult> {
  const client = getApiClient();
  let created;
  try {
    created = await client.POST("/api/v1/admin/imports", { body: { type, fileName: file.name, size: file.size }, signal });
  } catch {
    return { error: OFFLINE, field: null };
  }
  if (!created.data) {
    return createFailure(created.response.status, created.error);
  }
  const { import: job, partSize, partCount } = created.data;
  const path = { params: { path: { id: job.id } } };

  const etags = new Map<number, string>();
  let sent = 0;
  let next = 1;
  // One part that does not go stops the others too.
  const stop = new AbortController();
  signal?.addEventListener("abort", () => stop.abort(), { once: true });

  async function sendPart(number: number): Promise<void> {
    const content = await file.slice((number - 1) * partSize, number * partSize).arrayBuffer();
    const sha256 = await sha256Base64(content);
    for (let attempt = 1; attempt <= PART_ATTEMPTS; attempt++) {
      stop.signal.throwIfAborted();
      try {
        const urls = await client.POST("/api/v1/admin/imports/{id}/parts", { ...path, body: { parts: [{ number, sha256 }] }, signal: stop.signal });
        const url = urls.data?.parts[0]?.url;
        if (url === undefined) {
          throw new UploadStopped(urls.response.status === 409 || urls.response.status === 404 ? "Ten import nie czeka już na plik." : PART_FAILED);
        }
        const answer = await putSignedPart(url, content, sha256, stop.signal);
        if (answer.status >= 200 && answer.status < 300 && answer.etag !== null) {
          etags.set(number, answer.etag);
          sent += content.byteLength;
          onProgress(sent);
          return;
        }
      } catch (error) {
        stop.signal.throwIfAborted();
        if (error instanceof UploadStopped || attempt === PART_ATTEMPTS) {
          throw error;
        }
      }
    }
    throw new UploadStopped(PART_FAILED);
  }

  async function worker(): Promise<void> {
    while (next <= partCount) {
      const number = next++;
      await sendPart(number);
    }
  }

  try {
    await Promise.all(Array.from({ length: Math.min(PART_CONCURRENCY, partCount) }, worker));
  } catch (error) {
    stop.abort();
    void client.POST("/api/v1/admin/imports/{id}/cancel", path).catch(() => undefined);
    return { error: error instanceof UploadStopped ? error.message : signal?.aborted ? "Wysyłanie pliku zostało przerwane." : PART_FAILED, field: null };
  }

  const parts = [...etags.entries()].sort(([a], [b]) => a - b).map(([number, etag]) => ({ number, etag }));
  try {
    const completed = await client.POST("/api/v1/admin/imports/{id}/complete", { ...path, body: { parts }, signal });
    if (completed.data) {
      return { job: completed.data };
    }
    if (completed.response.status === 422) {
      // A refused file has already failed the job; a part that did not arrive leaves it waiting for the file.
      void client.POST("/api/v1/admin/imports/{id}/cancel", path).catch(() => undefined);
      const violation = violationsOf(completed.error)[0];
      return { error: violation?.title ?? problemDetail(completed.error) ?? "Plik nie dotarł w całości. Wyślij go jeszcze raz.", field: "file" };
    }
    return createFailure(completed.response.status, completed.error);
  } catch {
    return { error: OFFLINE, field: null };
  }
}

/** The file name of an attachment from its Content-Disposition (`filename=` as Symfony's HeaderUtils writes it). */
function attachmentName(headers: Headers | undefined): string | null {
  const match = /filename="?([^";]+)"?/.exec(headers?.get("Content-Disposition") ?? "");
  return match?.[1] ?? null;
}

/** The template of a type with its header and an example row, saved by the browser as a file. */
export async function downloadTemplate(type: ImportType): Promise<string | null> {
  try {
    const result = await getApiClient().GET("/api/v1/admin/imports/templates/{type}", { params: { path: { type } }, parseAs: "blob" });
    if (!result.data) {
      return result.response.status === 403 ? "Nie masz uprawnień do tego importu." : `Nie udało się pobrać szablonu (HTTP ${result.response.status}).`;
    }
    const url = URL.createObjectURL(result.data);
    const link = document.createElement("a");
    link.href = url;
    link.download = attachmentName(result.response.headers) ?? `szablon-${type}.csv`;
    link.hidden = true;
    document.body.append(link);
    link.click();
    link.remove();
    URL.revokeObjectURL(url);
    return null;
  } catch {
    return "Nie udało się pobrać szablonu. Sprawdź połączenie z API.";
  }
}
