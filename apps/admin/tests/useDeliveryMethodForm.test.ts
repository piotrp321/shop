import { flushPromises, mount } from "@vue/test-utils";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { defineComponent, ref } from "vue";
import type { components } from "@/api/schema";
import { useDeliveryMethodForm } from "@/delivery/useDeliveryMethodForm";

type Method = components["schemas"]["DeliveryMethodResponse"];

const mocks = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), put: vi.fn() }));

vi.mock("@/api/client", () => ({ getApiClient: () => ({ GET: mocks.get, POST: mocks.post, PUT: mocks.put }) }));

const PREFIX = "tag:piotrp321.github.io,2026:shop/problems/";

const UNKNOWN = "Nie wiemy, czy zapis się powiódł. Twoje zmiany zostają w formularzu.";
const OTHER_VERSION = "Na serwerze jest inna wersja niż ta, którą edytujesz.";
const LATE = "Wcześniejszy zapis został wykonany.";
const MODIFIED = "Metoda dostawy została w międzyczasie zmieniona. Twoje zmiany zostają w formularzu.";
const UNKNOWN_NEW =
  "Nie wiemy, czy metoda dostawy została utworzona. Wcześniejszy zapis może się jeszcze wykonać. Sprawdź listę przed ponownym zapisem.";
const TAKEN = "Metoda dostawy o tej nazwie już istnieje.";

function method(overrides: Partial<Method> = {}): Method {
  return {
    id: "method-1",
    name: "Kurier",
    description: "Dostawa w 2–3 dni robocze",
    priceGross: 1999,
    freeFromGross: 29900,
    active: true,
    position: 10,
    trackingUrlTemplate: "https://tracking.example.com/{numer}",
    version: 3,
    ...overrides,
  };
}

function ok(data: unknown, status = 200) {
  return { data, response: { status } };
}

function problem(status: number, body: Record<string, unknown> = {}) {
  return { data: undefined, error: body, response: { status } };
}

function conflict(kind: string, detail = "Szczegóły z API.") {
  return problem(409, { type: kind === "about:blank" ? kind : `${PREFIX}${kind}`, title: "Conflict", status: 409, detail });
}

function serve(data: Method | null = method()) {
  mocks.get.mockImplementation(async () => (data ? ok(data) : problem(404)));
}

async function start(options: { id?: string | null } = {}) {
  const id = ref<string | null>(options.id === undefined ? "method-1" : options.id);
  const onSaved = vi.fn();
  const onLateSaved = vi.fn();
  let form!: ReturnType<typeof useDeliveryMethodForm>;
  const wrapper = mount(
    defineComponent({
      setup() {
        form = useDeliveryMethodForm({ methodId: () => id.value, onSaved, onLateSaved });
        return () => null;
      },
    }),
  );
  await flushPromises();
  return { form, wrapper, id, onSaved, onLateSaved };
}

describe("useDeliveryMethodForm: the draft and the unknown result of a save (stage 2, B1, B3 and B4)", () => {
  let wrapper: Awaited<ReturnType<typeof start>>["wrapper"] | undefined;

  beforeEach(() => {
    for (const mock of Object.values(mocks)) {
      mock.mockReset();
    }
    vi.useFakeTimers({ toFake: ["setTimeout", "clearTimeout", "Date"] });
    serve();
  });

  afterEach(() => {
    wrapper?.unmount();
    wrapper = undefined;
    vi.useRealTimers();
  });

  const advance = (ms: number) => vi.advanceTimersByTimeAsync(ms);

  async function open(data: Method = method(), options: { id?: string | null } = {}) {
    serve(data);
    const result = await start(options);
    wrapper = result.wrapper;
    return result;
  }

  /** Holds every call of a mock; `calls[n].resolve` answers the n-th. */
  function holdCalls(mock: typeof mocks.put) {
    const calls: { resolve: (value: unknown) => void; reject: (reason: unknown) => void }[] = [];
    mock.mockImplementation(
      () =>
        new Promise((resolve, reject) => {
          calls.push({ resolve, reject });
        }),
    );
    return calls;
  }

  /** The price typed, and the first save of it started and held. */
  async function savingFirst(price = "25,00") {
    const result = await open();
    result.form.form.value.price = price;
    const puts = holdCalls(mocks.put);
    const saving = result.form.save();
    return { ...result, puts, saving };
  }

  /** The first save ended with an error that does not reach the API: the result is unknown. */
  async function unknownEdit(price = "25,00") {
    const result = await open();
    result.form.form.value.price = price;
    mocks.put.mockRejectedValueOnce(new TypeError("network down"));
    expect(await result.form.save()).toBe("failure");
    mocks.put.mockReset();
    return result;
  }

  describe("B1: the lock while a save runs", () => {
    it("locks the fields from the save to its answer, and a second save sends nothing", async () => {
      const { form, puts, saving } = await savingFirst();

      expect(form.locked.value).toBe(true);
      expect(form.busy.value).toBe(true);
      expect(form.canSave.value).toBe(false);
      expect(await form.save()).toBeNull();
      expect(mocks.put).toHaveBeenCalledTimes(1);
      puts[0]!.resolve(ok(method({ priceGross: 2500, version: 4 })));
      expect(await saving).toBe("success");
      expect(form.locked.value).toBe(false);
    });

    it("unlocks the fields with the values that were sent after a 422", async () => {
      const { form } = await open();
      form.form.value.price = "25,00";
      mocks.put.mockResolvedValue(problem(422, { violations: [{ propertyPath: "priceGross", title: "Za wysoka cena." }] }));

      expect(await form.save()).toBe("failure");

      expect(form.locked.value).toBe(false);
      expect(form.form.value.price).toBe("25,00");
      expect(form.errorsAt("priceGross")).toEqual(["Za wysoka cena."]);
      expect(form.safety.unknown.value).toBeNull();
    });
  });

  describe("B3: a read that replaces the form", () => {
    it("says „Odświeżamy…”, locks the fields, and replaces the draft only with the answer 200", async () => {
      const { form } = await open();
      form.form.value.price = "25,00";
      let release!: (value: unknown) => void;
      mocks.get.mockImplementation(() => new Promise((resolve) => (release = resolve)));

      const restoring = form.safety.restore();

      expect(form.safety.status.value).toBe("Odświeżamy…");
      expect(form.locked.value).toBe(true);
      expect(form.canSave.value).toBe(false);
      expect(form.form.value.price).toBe("25,00");
      release(ok(method({ version: 9 })));
      await restoring;

      expect(form.form.value.price).toBe("19,99");
      expect(form.view.value?.version).toBe(9);
      expect(form.locked.value).toBe(false);
    });
  });

  describe("a 409 of a save (E7)", () => {
    it("keeps the draft, the base and the version after a 409 of the version, says the changes stay, and reads nothing", async () => {
      const { form } = await open();
      form.form.value.price = "25,00";
      mocks.put.mockResolvedValue(conflict("about:blank", "Odśwież ją i spróbuj ponownie."));
      mocks.get.mockClear();

      expect(await form.save()).toBe("failure");
      await advance(30_000);

      expect(form.error.value).toBe(MODIFIED);
      expect(form.form.value.price).toBe("25,00");
      expect(form.view.value?.version).toBe(3);
      expect(form.dirty.value).toBe(true);
      expect(form.safety.restoreOffered.value).toBe(true);
      expect(mocks.get).not.toHaveBeenCalled();
    });

    it("says the changes stay when the 409 of the version has no detail, too", async () => {
      const { form } = await open();
      form.form.value.price = "25,00";
      mocks.put.mockResolvedValue(problem(409, { type: "about:blank", status: 409 }));

      await form.save();

      expect(form.error.value).toBe(MODIFIED);
    });

    it("replaces the draft only after „Odrzuć moje zmiany i pokaż stan z serwera” got the answer 200", async () => {
      const { form } = await open();
      form.form.value.price = "25,00";
      mocks.put.mockResolvedValue(conflict("about:blank"));
      await form.save();
      let release!: (value: unknown) => void;
      mocks.get.mockImplementation(() => new Promise((resolve) => (release = resolve)));

      const restoring = form.safety.restore();
      expect(form.form.value.price).toBe("25,00");
      expect(form.locked.value).toBe(true);
      release(ok(method({ priceGross: 800, version: 7 })));
      await restoring;

      expect(form.form.value.price).toBe("8,00");
      expect(form.view.value?.version).toBe(7);
      expect(form.error.value).toBeNull();
      expect(form.safety.restoreOffered.value).toBe(false);
      expect(form.dirty.value).toBe(false);
    });

    it("does not offer the server state after a 409 on the name or on the limit, which keep what was typed", async () => {
      const { form } = await open();
      form.form.value.name = "Kurier 2";
      mocks.put.mockResolvedValue(conflict("delivery-method-name-taken", TAKEN));
      mocks.get.mockClear();

      await form.save();
      await advance(30_000);

      expect(form.error.value).toBe(TAKEN);
      expect(form.safety.restoreOffered.value).toBe(false);
      expect(form.form.value.name).toBe("Kurier 2");
      expect(mocks.get).not.toHaveBeenCalled();
    });
  });

  describe("B4 (a): the limit of a save", () => {
    it("says after 10 s that the result is unknown, keeps the fields locked, and does not abort the request; a released success is an ordinary success", async () => {
      const { form, puts, saving, onSaved } = await savingFirst();

      await advance(9_999);
      expect(form.safety.unknown.value).toBeNull();
      await advance(1);

      expect(form.safety.unknown.value).toMatchObject({ pending: true, text: UNKNOWN });
      expect(form.locked.value).toBe(true);
      expect(form.canSave.value).toBe(false);
      expect(mocks.put.mock.calls[0]![1]).not.toHaveProperty("signal");
      puts[0]!.resolve(ok(method({ priceGross: 2500, version: 4 })));

      expect(await saving).toBe("success");
      expect(form.view.value?.version).toBe(4);
      expect(form.message.value).toBe("Metoda dostawy zapisana.");
      expect(form.safety.unknown.value).toBeNull();
      expect(form.locked.value).toBe(false);
      expect(form.dirty.value).toBe(false);
      expect(onSaved).toHaveBeenCalledTimes(1);
    });
  });

  describe("B4 (b): a 5xx", () => {
    it("makes the result unknown after a 5xx, unlocks with the draft, and says nothing of a failure", async () => {
      const { form } = await open();
      form.form.value.price = "25,00";
      form.form.value.active = false;
      mocks.put.mockResolvedValue(problem(502));

      expect(await form.save()).toBe("failure");

      expect(form.safety.unknown.value).toMatchObject({ pending: false, kind: "unknown", text: UNKNOWN });
      expect(form.error.value).toBeNull();
      expect(form.locked.value).toBe(false);
      expect(form.form.value.price).toBe("25,00");
      expect(form.form.value.active).toBe(false);
      expect(form.view.value?.version).toBe(3);
      expect(form.dirty.value).toBe(true);
    });
  });

  describe("B4 (c): „Sprawdź stan”", () => {
    it("takes the method from the server when it equals the draft, and sends no write", async () => {
      const { form } = await unknownEdit();
      mocks.get.mockResolvedValue(ok(method({ priceGross: 2500, version: 4 })));

      await form.safety.check();

      expect(form.view.value?.version).toBe(4);
      expect(form.dirty.value).toBe(false);
      expect(form.safety.unknown.value).toBeNull();
      expect(form.safety.status.value).toBe("Stan na serwerze odpowiada formularzowi.");
      expect(form.locked.value).toBe(false);
      expect(mocks.put).not.toHaveBeenCalled();
      expect(mocks.post).not.toHaveBeenCalled();
    });
  });

  describe("B4 (d): what counts as the same request", () => {
    /** The first save of the price 25,00 ended unknown; `change` edits the draft; the read answers `served`. */
    async function checkWith(change: (form: ReturnType<typeof useDeliveryMethodForm>) => void, served: Method) {
      const { form } = await open();
      form.form.value.price = "25,00";
      mocks.put.mockRejectedValueOnce(new TypeError("network down"));
      await form.save();
      change(form);
      mocks.get.mockResolvedValue(ok(served));
      await form.safety.check();
      return form;
    }
    const PLAIN = method({ priceGross: 2500, version: 4 });

    it.each([
      ["the name", (form: ReturnType<typeof useDeliveryMethodForm>) => (form.form.value.name = "Kurier DPD")],
      ["the description", (form: ReturnType<typeof useDeliveryMethodForm>) => (form.form.value.description = "Inny opis")],
      ["the threshold", (form: ReturnType<typeof useDeliveryMethodForm>) => (form.form.value.freeFrom = "300,00")],
      ["the switch", (form: ReturnType<typeof useDeliveryMethodForm>) => (form.form.value.active = false)],
      ["the position", (form: ReturnType<typeof useDeliveryMethodForm>) => (form.form.value.position = "11")],
      ["the link", (form: ReturnType<typeof useDeliveryMethodForm>) => (form.form.value.trackingUrlTemplate = "https://tracking.example.com/t/{numer}")],
    ])("is not the same when one field differs: %s", async (_name, change) => {
      const form = await checkWith(change, PLAIN);
      expect(form.view.value?.version).toBe(3);
      expect(form.dirty.value).toBe(true);
      expect(form.safety.unknown.value?.kind).toBe("otherVersion");
    });

    it.each([
      ["the name", (form: ReturnType<typeof useDeliveryMethodForm>) => (form.form.value.name = "Kurier ")],
      ["the description", (form: ReturnType<typeof useDeliveryMethodForm>) => (form.form.value.description = " Dostawa w 2–3 dni robocze")],
      ["the link", (form: ReturnType<typeof useDeliveryMethodForm>) => (form.form.value.trackingUrlTemplate = "https://tracking.example.com/{numer} ")],
    ])("is not the same when a space that is not trimmed makes the difference, as the text is sent as typed: %s", async (_name, change) => {
      const form = await checkWith(change, PLAIN);
      expect(form.view.value?.version).toBe(3);
      expect(form.dirty.value).toBe(true);
      expect(form.safety.unknown.value?.kind).toBe("otherVersion");
    });

    it("is the same when an empty description and an empty link are null on the server", async () => {
      const { form } = await open(method({ description: "Dostawa", trackingUrlTemplate: null, freeFromGross: null }));
      form.form.value.description = "   ";
      mocks.put.mockRejectedValueOnce(new TypeError("network down"));
      await form.save();
      mocks.get.mockResolvedValue(ok(method({ description: "", trackingUrlTemplate: null, freeFromGross: null, version: 4 })));

      await form.safety.check();

      expect(form.view.value?.version).toBe(4);
      expect(form.safety.unknown.value).toBeNull();
    });

    it("is not the same when no request can be built from the draft, and the check puts no error at the field", async () => {
      const form = await checkWith((current) => (current.form.value.price = "abc"), PLAIN);
      expect(form.view.value?.version).toBe(3);
      expect(form.errorsAt("priceGross")).toEqual([]);
      expect(form.safety.unknown.value?.kind).toBe("otherVersion");
    });
  });

  describe("discarding the draft after a 409 or an unknown result", () => {
    it("keeps the way to the server state after a 409 of the version, with the context that the version is another, and nothing unknown", async () => {
      const { form } = await open();
      form.form.value.price = "25,00";
      mocks.put.mockResolvedValue(conflict("about:blank", "Ktoś zmienił."));
      await form.save();
      expect(form.safety.restoreOffered.value).toBe(true);

      form.discard();

      expect(form.error.value).toBeNull();
      expect(form.form.value.price).toBe("19,99");
      expect(form.safety.restoreOffered.value).toBe(true);
      expect(form.safety.restoreNote.value).toBe(OTHER_VERSION);
      expect(form.safety.unknown.value).toBeNull();
    });

    it("does nothing while a read replaces the form", async () => {
      const { form } = await open();
      form.form.value.price = "25,00";
      mocks.get.mockReturnValue(new Promise(() => {}));
      void form.safety.restore();

      form.discard();

      expect(form.form.value.price).toBe("25,00");
    });
  });

  describe("B4 (l): a new method", () => {
    async function startNew() {
      const result = await start({ id: null });
      wrapper = result.wrapper;
      Object.assign(result.form.form.value, { name: "Paczkomat", price: "12,99", position: "20" });
      return result;
    }

    async function fillNew() {
      const result = await startNew();
      const posts = holdCalls(mocks.post);
      const saving = result.form.save();
      return { ...result, posts, saving };
    }

    it("says after 10 s that the result is unknown and unlocks with „Odblokuj formularz”, then a changed field is kept", async () => {
      const { form, posts, saving } = await fillNew();
      await advance(10_000);
      expect(form.safety.unknown.value).toMatchObject({ pending: true, created: true, text: UNKNOWN });
      expect(form.locked.value).toBe(true);

      form.safety.unblock();

      expect(form.locked.value).toBe(false);
      expect(form.safety.unknown.value?.text).toBe(UNKNOWN_NEW);
      form.form.value.name = "Inna";
      posts[0]!.resolve(ok(method({ id: "created", name: "Paczkomat" }), 201));
      await saving;
      expect(form.form.value.name).toBe("Inna");
    });

    it("shows a toast for the late success and does not change the fields or the route", async () => {
      const { form, posts, saving, onSaved, onLateSaved } = await fillNew();
      await advance(10_000);
      form.safety.unblock();
      form.form.value.name = "Inna";

      posts[0]!.resolve(ok(method({ id: "created", name: "Paczkomat" }), 201));
      await saving;

      expect(onLateSaved).toHaveBeenCalledWith(LATE);
      expect(onSaved).not.toHaveBeenCalled();
      expect(form.view.value).toBeNull();
      expect(form.form.value.name).toBe("Inna");
    });

    it("adds that the earlier save may have created it to a 409 on the name that follows", async () => {
      const { form } = await fillNew();
      await advance(10_000);
      form.safety.unblock();
      mocks.post.mockResolvedValue(conflict("delivery-method-name-taken", TAKEN));

      await form.save();

      expect(form.error.value).toBe(`${TAKEN} Możliwe, że utworzył ją Twój wcześniejszy zapis.`);
    });

    it("adds no note to a 409 on the limit of active methods", async () => {
      const result = await startNew();
      mocks.post.mockRejectedValueOnce(new TypeError("network down"));
      await result.form.save();
      mocks.post.mockResolvedValue(conflict("delivery-method-limit-reached", "Za dużo aktywnych."));

      await result.form.save();

      expect(result.form.error.value).toBe("Za dużo aktywnych.");
    });
  });
});
