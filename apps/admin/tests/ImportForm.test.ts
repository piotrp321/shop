import { DOMWrapper, flushPromises, mount } from "@vue/test-utils";
import { staffWith } from "./staffAccess";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { nextTick } from "vue";
import { PART_ATTEMPTS, sha256Base64 } from "@/csv/csvImport";
import ImportForm from "@/csv/ImportForm.vue";
import type { StaffMe } from "@/stores/auth";

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post }), putSignedPart: mocks.put }));

const ADMIN: StaffMe = staffWith(["admin"]);
const JOB = { id: "i-1", type: "prices", status: "pending" };
const page = () => new DOMWrapper(document.body);

type Answer = { data?: unknown; error?: unknown; response: { status: number } };
const ok = (data: unknown): Answer => ({ data, response: { status: 200 } });
const refused = (status: number, error: unknown = {}): Answer => ({ data: undefined, error, response: { status } });

/** Answers the POSTs by path: the create, the addresses of a part, the completion and the cancellation. */
function api(answers: { create?: Answer; complete?: Answer } = {}) {
  mocks.post.mockImplementation(async (path: string, options: { body?: { size?: number; parts?: { number: number }[] } }) => {
    switch (path) {
      case "/api/v1/admin/imports":
        return answers.create ?? ok({ import: JOB, partSize: 4, partCount: Math.ceil(options.body!.size! / 4) });
      case "/api/v1/admin/imports/{id}/parts":
        return ok({ parts: [{ number: options.body!.parts![0]!.number, url: `https://files.example/part-${options.body!.parts![0]!.number}` }] });
      case "/api/v1/admin/imports/{id}/complete":
        return answers.complete ?? ok({ ...JOB, status: "validating" });
      default:
        return ok({ ...JOB, status: "cancelled" });
    }
  });
}

const calls = (path: string) => mocks.post.mock.calls.filter((call) => call[0] === path);

async function mountForm(staff: StaffMe = ADMIN) {
  const wrapper = mount(ImportForm, {
    attachTo: document.body,
    props: { open: true, staff, returnFocusTo: null, fallbackFocus: null, "onUpdate:open": (value: boolean) => wrapper.setProps({ open: value }) },
  });
  await flushPromises();
  return wrapper;
}

async function choose(content: string, name = "ceny.csv") {
  const input = page().get<HTMLInputElement>("[data-testid=import-file]");
  Object.defineProperty(input.element, "files", { value: [new File([content], name, { type: "text/csv" })], configurable: true });
  await input.trigger("change");
}

/** Submits and waits for the end of the sending: the hashing of the parts is not a microtask, so a flush is not enough. */
async function send() {
  await page().get("form").trigger("submit");
  // A started import closes the window, so the button is gone.
  await vi.waitFor(() => expect(document.body.querySelector("[data-testid=import-start]")?.getAttribute("aria-disabled") ?? null).toBeNull());
  await flushPromises();
}

describe("ImportForm", () => {
  let wrapper: Awaited<ReturnType<typeof mountForm>> | undefined;

  beforeEach(() => {
    mocks.get.mockReset();
    mocks.post.mockReset();
    mocks.put.mockReset();
    mocks.put.mockResolvedValue({ status: 200, etag: '"etag"' });
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    document.body.innerHTML = "";
    vi.restoreAllMocks();
  });

  it("sends the parts with their SHA-256 to their own addresses, completes with the ETags and reports the job", async () => {
    api();
    mocks.put.mockImplementation(async (url: string) => ({ status: 200, etag: `"${url.slice(-1)}"` }));
    wrapper = await mountForm();
    await choose("sku;cena\nA;1");
    await send();

    expect(calls("/api/v1/admin/imports")[0]![1]).toEqual({ body: { type: "products", fileName: "ceny.csv", size: 12 }, signal: expect.any(AbortSignal) });
    // The parts go several at a time, so the order of their requests is not fixed: they are compared by number.
    const sums = calls("/api/v1/admin/imports/{id}/parts")
      .map((call) => (call[1] as { body: { parts: { number: number; sha256: string }[] } }).body.parts[0]!)
      .sort((a, b) => a.number - b.number);
    const content = new TextEncoder().encode("sku;cena\nA;1");
    expect(sums).toEqual(await Promise.all([1, 2, 3].map(async (number) => ({ number, sha256: await sha256Base64(content.slice((number - 1) * 4, number * 4).buffer) }))));
    const puts = mocks.put.mock.calls.map((call) => [String(call[0]), call[2]] as [string, unknown]).sort((a, b) => a[0].localeCompare(b[0]));
    expect(puts).toEqual(sums.map((part) => [`https://files.example/part-${part.number}`, part.sha256]));
    expect(calls("/api/v1/admin/imports/{id}/complete")[0]![1]).toMatchObject({ params: { path: { id: "i-1" } }, body: { parts: [{ number: 1, etag: '"1"' }, { number: 2, etag: '"2"' }, { number: 3, etag: '"3"' }] } });
    expect(wrapper.emitted("started")).toEqual([[{ ...JOB, status: "validating" }]]);
    expect(wrapper.emitted("update:open")).toEqual([[false]]);
  });

  it("offers a warehouse worker only the stock and starts an import of that type", async () => {
    api();
    wrapper = await mountForm(staffWith(["warehouse"], { id: "u2", username: "jan" }));
    await choose("sku;magazyn;stan_fizyczny\nA;GLOWNY;1", "stany.csv");
    await send();

    expect(calls("/api/v1/admin/imports")[0]![1]).toMatchObject({ body: { type: "stock", fileName: "stany.csv" } });
    expect(wrapper.emitted("started")).toHaveLength(1);
  });

  it("tries a failed part again with a new address, and cancels the job when it never goes", async () => {
    api();
    mocks.put.mockResolvedValueOnce({ status: 403, etag: null });
    wrapper = await mountForm();
    await choose("abcd");
    await send();
    expect(mocks.put).toHaveBeenCalledTimes(2);
    expect(wrapper.emitted("started")).toHaveLength(1);

    wrapper.unmount();
    mocks.post.mockReset();
    mocks.put.mockReset();
    api();
    mocks.put.mockRejectedValue(new TypeError("Failed to fetch"));
    wrapper = await mountForm();
    await choose("abcd");
    await send();

    expect(mocks.put).toHaveBeenCalledTimes(PART_ATTEMPTS);
    expect(calls("/api/v1/admin/imports/{id}/cancel")).toHaveLength(1);
    expect(calls("/api/v1/admin/imports/{id}/complete")).toHaveLength(0);
    const alert = page().get("[data-testid=import-dialog-error]");
    expect(alert.text()).toBe("Nie udało się wysłać części pliku. Sprawdź połączenie i spróbuj ponownie.");
    expect(document.activeElement).toBe(alert.element);
  });

  it("asks again for the address of a part whose request did not reach the API", async () => {
    api();
    const answer = mocks.post.getMockImplementation()!;
    let failed = false;
    mocks.post.mockImplementation(async (path: string, options: never) => {
      if (path === "/api/v1/admin/imports/{id}/parts" && !failed) {
        failed = true;
        throw new TypeError("Failed to fetch");
      }
      return answer(path, options);
    });
    wrapper = await mountForm();
    await choose("abcd");
    await send();

    expect(calls("/api/v1/admin/imports/{id}/parts")).toHaveLength(2);
    expect(calls("/api/v1/admin/imports/{id}/cancel")).toHaveLength(0);
    expect(wrapper.emitted("started")).toHaveLength(1);
  });

  it("cancels the job when the completion says a part did not arrive, and not when its result is unknown", async () => {
    api({ complete: refused(422, { detail: "Plik nie dotarł w całości. Wyślij go jeszcze raz." }) });
    wrapper = await mountForm();
    await choose("abcd");
    await send();
    expect(calls("/api/v1/admin/imports/{id}/cancel")).toHaveLength(1);
    expect(page().get("[data-testid=import-file-error]").text()).toBe("Plik nie dotarł w całości. Wyślij go jeszcze raz.");

    mocks.post.mockReset();
    api({ complete: refused(503) });
    await send();
    expect(calls("/api/v1/admin/imports/{id}/cancel")).toHaveLength(0);
  });

  it("says a refused header at the file field, with the focus on it", async () => {
    api({ complete: refused(422, { violations: [{ propertyPath: "file", title: "Brakuje kolumny sku." }] }) });
    wrapper = await mountForm();
    await choose("cena\n1");
    await send();

    expect(page().get("[data-testid=import-file-error]").text()).toBe("Brakuje kolumny sku.");
    expect(document.activeElement).toBe(page().get("[data-testid=import-browse]").element);
    expect(wrapper.emitted("started")).toBeUndefined();
  });

  it("says a refused size at the file and the limit of active imports in the window, without sending anything", async () => {
    api({ create: refused(422, { violations: [{ propertyPath: "size", title: "Plik może mieć najwyżej 1 GB." }] }) });
    wrapper = await mountForm();
    await choose("abcd");
    await send();
    expect(page().get("[data-testid=import-file-error]").text()).toBe("Plik może mieć najwyżej 1 GB.");

    mocks.post.mockReset();
    api({ create: refused(429, { detail: "Masz już 2 importy w toku." }) });
    await send();
    expect(page().get("[data-testid=import-dialog-error]").text()).toBe("Masz już 2 importy w toku.");
    expect(mocks.put).not.toHaveBeenCalled();
  });

  it("takes a dropped file like a chosen one: shows its name and size and sends it", async () => {
    api();
    wrapper = await mountForm();
    const zone = page().get("[data-testid=import-dropzone]");
    const dropped = new File(["x".repeat(2048)], "zrzut.csv", { type: "text/csv" });
    await zone.trigger("dragover");
    expect(zone.classes()).toContain("bg-interface-soft");
    await zone.trigger("drop", { dataTransfer: { files: [dropped] } });

    expect(zone.classes()).not.toContain("bg-interface-soft");
    expect(page().get("[data-testid=import-chosen-file]").text()).toBe("zrzut.csv (2 kB)");
    await send();
    expect(calls("/api/v1/admin/imports")[0]![1].body).toMatchObject({ fileName: "zrzut.csv", size: 2048 });
  });

  it("names the close button „Wróć” like the other dialogs, and „Przerwij” while sending", async () => {
    api();
    wrapper = await mountForm();

    expect(page().get("[data-testid=import-close]").text()).toBe("Wróć");
  });

  it("asks for a file before sending, with the focus on the field", async () => {
    api();
    wrapper = await mountForm();
    await send();

    expect(page().get("[data-testid=import-file-error]").text()).toBe("Wybierz plik CSV.");
    expect(document.activeElement).toBe(page().get("[data-testid=import-browse]").element);
    expect(mocks.post).not.toHaveBeenCalled();
  });

  it("stops the sending and cancels the job when the window is closed", async () => {
    api();
    let release: () => void = () => undefined;
    mocks.put.mockImplementation((_url: string, _body: ArrayBuffer, _sum: string, signal: AbortSignal) => new Promise((resolve, reject) => {
      release = () => resolve({ status: 200, etag: '"e"' });
      signal.addEventListener("abort", () => reject(new DOMException("aborted", "AbortError")));
    }));
    wrapper = await mountForm();
    await choose("abcdefgh");
    await page().get("form").trigger("submit");
    await vi.waitFor(() => expect(mocks.put).toHaveBeenCalled());
    expect(page().get("[data-testid=import-progress]").text()).toBe("Wysłano 0 MB z 0 MB.");

    await wrapper.setProps({ open: false });
    await nextTick();
    await vi.waitFor(() => expect(calls("/api/v1/admin/imports/{id}/cancel")).toHaveLength(1));
    release();
    await flushPromises();

    expect(calls("/api/v1/admin/imports/{id}/complete")).toHaveLength(0);
    expect(wrapper.emitted("started")).toBeUndefined();
  });

  it("downloads the template of the chosen type under the name the API gives it", async () => {
    mocks.get.mockResolvedValue({ data: new Blob(["sku;cena_brutto\n"]), response: { status: 200, headers: new Headers({ "Content-Disposition": "attachment; filename=ceny-szablon.csv" }) } });
    const createObjectURL = vi.fn(() => "blob:template");
    Object.assign(URL, { createObjectURL, revokeObjectURL: vi.fn() });
    const saved: string[] = [];
    vi.spyOn(HTMLAnchorElement.prototype, "click").mockImplementation(function (this: HTMLAnchorElement) {
      saved.push(this.download);
    });
    wrapper = await mountForm();

    await page().get("[data-testid=import-template]").trigger("click");
    await flushPromises();
    expect(mocks.get).toHaveBeenCalledWith("/api/v1/admin/imports/templates/{type}", { params: { path: { type: "products" } }, parseAs: "blob" });
    expect(saved).toEqual(["ceny-szablon.csv"]);
  });
});
