import { flushPromises, mount, type VueWrapper } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import CsvExportButton from "@/components/list/CsvExportButton.vue";
import { OVERLOAD_MESSAGE } from "@/composables/listOverload";
import { type CsvExportResult, requestCsv } from "@/csv/csvExport";

const mocks = vi.hoisted(() => ({ saveFile: vi.fn() }));

vi.mock("@/csv/csvExport", async (original) => ({ ...(await original<typeof import("@/csv/csvExport")>()), saveFile: mocks.saveFile }));

let wrapper: VueWrapper | undefined;

afterEach(() => {
  wrapper?.unmount();
  wrapper = undefined;
  document.body.innerHTML = "";
});

beforeEach(() => mocks.saveFile.mockReset());

function mountButton(download: () => Promise<CsvExportResult>, total: { value: number; capped: boolean } | null = { value: 120, capped: false }) {
  wrapper = mount(CsvExportButton, { props: { download, fileName: "produkty.csv", total }, attachTo: document.body });
  return wrapper;
}

const button = () => wrapper!.get("[data-testid=csv-export]");
const status = () => wrapper!.get("[data-testid=csv-export-status]");
const dialog = () => document.body.querySelector<HTMLElement>("[role=alertdialog]");
/** The text with the no-break spaces of the grouped numbers as plain spaces. */
const plain = (text: string | null | undefined) => (text ?? "").replaceAll("\u00a0", " ").trim();

function dialogButton(name: string): HTMLButtonElement {
  const found = [...(dialog()?.querySelectorAll("button") ?? [])].find((candidate) => plain(candidate.textContent) === name);
  if (!found) {
    throw new Error(`No button „${name}”`);
  }
  return found;
}

describe("CsvExportButton", () => {
  it("downloads the file and saves it under its name, saying the progress in a status region", async () => {
    const file = new Blob(["id;nazwa\r\n"], { type: "text/csv" });
    let finish: (result: CsvExportResult) => void = () => {};
    const download = vi.fn(() => new Promise<CsvExportResult>((resolve) => (finish = resolve)));
    mountButton(download);
    expect(status().attributes("role")).toBe("status");

    await button().trigger("click");
    expect(status().text()).toBe("Przygotowuję plik CSV…");
    expect(button().attributes("aria-disabled")).toBe("true");
    await button().trigger("click");
    expect(download).toHaveBeenCalledTimes(1);

    finish({ file });
    await flushPromises();

    expect(mocks.saveFile).toHaveBeenCalledWith(file, "produkty.csv");
    expect(status().text()).toBe("Plik CSV jest gotowy.");
    expect(button().attributes("aria-disabled")).toBeUndefined();
  });

  it("says why the file was not given and saves nothing", async () => {
    mountButton(async () => ({ error: OVERLOAD_MESSAGE }));

    await button().trigger("click");
    await flushPromises();

    expect(mocks.saveFile).not.toHaveBeenCalled();
    expect(status().text()).toBe(OVERLOAD_MESSAGE);
  });

  it("asks before the download when the counter of the list says „ponad 10 000”, and downloads only on the confirmation", async () => {
    const download = vi.fn(async (): Promise<CsvExportResult> => ({ file: new Blob([]) }));
    mountButton(download, { value: 10_000, capped: true });

    await button().trigger("click");
    await flushPromises();
    expect(plain(dialog()?.textContent)).toContain("Eksportować pierwsze 10 000 produktów?");
    expect(plain(dialog()?.textContent)).toContain("Lista ma ponad 10 000 produktów");
    dialogButton("Wróć").click();
    await flushPromises();
    expect(download).not.toHaveBeenCalled();

    await button().trigger("click");
    await flushPromises();
    dialogButton("Eksportuj 10 000").click();
    await flushPromises();

    expect(download).toHaveBeenCalledTimes(1);
    expect(mocks.saveFile).toHaveBeenCalledTimes(1);
  });

  it("downloads without asking when the counter is exact or not known", async () => {
    const download = vi.fn(async (): Promise<CsvExportResult> => ({ file: new Blob([]) }));
    mountButton(download, null);

    await button().trigger("click");
    await flushPromises();

    expect(dialog()).toBeNull();
    expect(download).toHaveBeenCalledTimes(1);
  });
});

describe("requestCsv", () => {
  const answer = (status: number) => async () => ({ data: undefined, response: new Response(null, { status }) });

  it("gives the file of the API", async () => {
    const file = new Blob(["x"]);
    expect(await requestCsv(async () => ({ data: file, response: new Response(null, { status: 200 }) }))).toEqual({ file });
  });

  it.each([
    [403, "Nie masz dostępu do eksportu tej listy."],
    [404, "Wybrana kategoria już nie istnieje. Wybierz inną."],
    [400, "Nieprawidłowe parametry wyszukiwania (HTTP 400)."],
    [503, OVERLOAD_MESSAGE],
    [500, "Nie udało się pobrać pliku CSV (HTTP 500)."],
  ])("says in Polish what HTTP %i means", async (status, message) => {
    expect(await requestCsv(answer(status))).toEqual({ error: message });
  });

  it("says that the API could not be reached when the request fails", async () => {
    expect(await requestCsv(() => Promise.reject(new TypeError("Failed to fetch")))).toEqual({ error: "Nie udało się pobrać pliku CSV. Sprawdź połączenie z API." });
  });
});
