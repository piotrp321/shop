import { OVERLOAD_MESSAGE } from "@/composables/listOverload";

/** The file of an export, or what the panel says when the API did not give it. */
export type CsvExportResult = { file: Blob } | { error: string };

/** The answer of the generated client to a request with `parseAs: "blob"`. */
interface BlobAnswer {
  data?: Blob;
  response: Response;
}

function failureMessage(status: number): string {
  switch (status) {
    case 403:
      return "Nie masz dostępu do eksportu tej listy.";
    case 404:
      return "Wybrana kategoria już nie istnieje. Wybierz inną.";
    case 400:
      return `Nieprawidłowe parametry wyszukiwania (HTTP ${status}).`;
    case 503:
      return OVERLOAD_MESSAGE;
    default:
      return `Nie udało się pobrać pliku CSV (HTTP ${status}).`;
  }
}

/**
 * Reads the CSV export of a list (docs/features/product-csv/spec.md, „Eksport”): the request of the generated client
 * with the filters and the order of the list, `parseAs: "blob"`. The API streams the file and decides what is in it;
 * the panel only saves it.
 */
export async function requestCsv(request: () => Promise<BlobAnswer>): Promise<CsvExportResult> {
  try {
    const answer = await request();
    if (answer.data) {
      return { file: answer.data };
    }
    return { error: failureMessage(answer.response.status) };
  } catch {
    return { error: "Nie udało się pobrać pliku CSV. Sprawdź połączenie z API." };
  }
}

/** Hands a file to the browser to save under the given name. */
export function saveFile(file: Blob, fileName: string): void {
  const url = URL.createObjectURL(file);
  const link = document.createElement("a");
  link.href = url;
  link.download = fileName;
  link.hidden = true;
  document.body.append(link);
  link.click();
  link.remove();
  // The browser reads the address when the download starts, after this task: it is released a moment later.
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}
