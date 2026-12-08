import { computed, onBeforeUnmount, onMounted, ref } from "vue";
import { getApiClient } from "@/api/client";
import { splitViolations } from "@/api/problem";
import type { components } from "@/api/schema";
import { OTHER_VERSION_MESSAGE, type ReadResult } from "@/composables/formRequests";
import { useFormSafety } from "@/composables/useFormSafety";

export type ShopSettingsView = components["schemas"]["ShopSettingsResponse"];
type Body = Omit<components["schemas"]["ReviseShopSettingsRequest"], "version">;

/** What the administrator edits: the texts as typed and the two switches of KSeF. */
export interface ShopSettingsFormData {
  sellerName: string;
  sellerNip: string;
  sellerStreet: string;
  sellerPostalCode: string;
  sellerCity: string;
  ksefEnabled: boolean;
  ksefSimulateRejections: boolean;
}

/** How a save ended; null when it did not start or its answer came after the form was left. */
export type ActionResult = "success" | "failure" | null;

/** The settings are one object: the id of the requests of `useFormSafety`. */
const SETTINGS_ID = "shop-settings";
const FIELD_ROOTS = new Set(["sellerName", "sellerNip", "sellerStreet", "sellerPostalCode", "sellerCity", "ksefEnabled", "ksefSimulateRejections"]);

export const SAVED_MESSAGE = "Ustawienia sklepu zapisane.";
/** The settings changed while the administrator edited them: the draft stays. */
export const MODIFIED_MESSAGE = "Ustawienia sklepu zostały w międzyczasie zmienione. Twoje zmiany zostają w formularzu.";

function fromView(view: ShopSettingsView): ShopSettingsFormData {
  return {
    sellerName: view.sellerName,
    sellerNip: view.sellerNip,
    sellerStreet: view.sellerStreet,
    sellerPostalCode: view.sellerPostalCode,
    sellerCity: view.sellerCity,
    ksefEnabled: view.ksefEnabled,
    ksefSimulateRejections: view.ksefSimulateRejections,
  };
}

/** The request is the draft as typed: every rule of the values (NIP, postal code, lengths, characters) is the API's. */
function buildBody(typed: ShopSettingsFormData): Body {
  return { ...typed };
}

/**
 * The form of the settings of the shop (docs/features/invoicing/spec.md, C1): loads the one object of the settings, tracks
 * unsaved changes and saves with the version it shows. The 422 answers land at the field they name; a 409 keeps the draft
 * and offers the settings as the API has them (`safety.restore`). Saves and reads that replace the form go through `safety`
 * (`useFormSafety`), which locks the fields until the answer and turns a missing answer or a 5xx into an unknown result.
 */
export function useShopSettingsForm(options: { onLateSaved?: (message: string) => void } = {}) {
  const form = ref<ShopSettingsFormData | null>(null);
  const view = ref<ShopSettingsView | null>(null);
  const baseline = ref("");
  const loadError = ref<string | null>(null);
  const message = ref<string | null>(null);
  const error = ref<string | null>(null);
  const fieldErrors = ref<Record<string, string[]>>({});
  let disposed = false;

  const safety = useFormSafety<ShopSettingsView, Body>({
    id: () => SETTINGS_ID,
    read: fetchSettings,
    version: () => view.value?.version ?? null,
    draftRequest: () => (form.value === null ? null : buildBody(form.value)),
    servedRequest: (served) => buildBody(fromView(served)),
    adopt: (served) => {
      apply(served);
      clearFeedback();
    },
    onLateSuccess: (text) => options.onLateSaved?.(text),
    newObject: { unknownMessage: "Nie wiemy, czy ustawienia sklepu zostały zapisane.", ownNote: "Możliwe, że zapisał je Twój wcześniejszy zapis." },
  });

  const loaded = computed(() => form.value !== null);
  const busy = computed(() => safety.writing.value);
  const locked = computed(() => safety.locked.value);
  const dirty = computed(() => form.value !== null && JSON.stringify(form.value) !== baseline.value);
  const canSave = computed(() => !busy.value && !safety.reading.value && dirty.value);

  function errorsAt(path: string): string[] {
    return fieldErrors.value[path] ?? [];
  }

  function clearFeedback(): void {
    message.value = null;
    error.value = null;
    fieldErrors.value = {};
  }

  function apply(data: ShopSettingsView): void {
    form.value = fromView(data);
    view.value = data;
    baseline.value = JSON.stringify(form.value);
  }

  async function fetchSettings(): Promise<ReadResult<ShopSettingsView>> {
    try {
      const result = await getApiClient().GET("/api/v1/admin/shop-settings");
      return result.data ? { data: result.data } : { status: result.response.status };
    } catch {
      return null;
    }
  }

  async function load(): Promise<void> {
    const result = await fetchSettings();
    if (disposed) {
      return;
    }
    if (result !== null && "data" in result) {
      apply(result.data);
    } else if (result === null) {
      loadError.value = "Nie udało się pobrać ustawień sklepu. Sprawdź połączenie z API.";
    } else if (result.status === 403) {
      loadError.value = "Nie masz dostępu do ustawień sklepu.";
    } else {
      loadError.value = `Nie udało się pobrać ustawień sklepu (HTTP ${result.status}).`;
    }
  }

  onMounted(() => void load());
  onBeforeUnmount(() => {
    disposed = true;
    safety.dispose();
  });

  /** Throws away the unsaved changes (true when a message about the server took the focus), without a request. */
  function discard(): boolean {
    const current = view.value;
    if (current === null || busy.value || locked.value) {
      return false;
    }
    form.value = fromView(current);
    clearFeedback();
    return safety.draftDiscarded();
  }

  /** Returns whether the administrator may ask for the settings as the API has them. Only a 4xx reaches it. */
  function failure(status: number, body: unknown): boolean {
    switch (status) {
      case 409:
        error.value = MODIFIED_MESSAGE;
        return true;
      case 422: {
        const { fields, message: other } = splitViolations(body, (path) => FIELD_ROOTS.has(path), `API odrzuciło dane (HTTP ${status}).`);
        for (const { propertyPath, title } of fields) {
          fieldErrors.value = { ...fieldErrors.value, [propertyPath]: [...(fieldErrors.value[propertyPath] ?? []), title] };
        }
        if (other !== null) {
          error.value = other;
        }
        return false;
      }
      case 403:
        error.value = "Nie masz uprawnień do zmiany ustawień sklepu.";
        return false;
      default:
        error.value = `Nie udało się zapisać ustawień sklepu (HTTP ${status}).`;
        return false;
    }
  }

  async function save(): Promise<ActionResult> {
    const current = view.value;
    if (!canSave.value || form.value === null || current === null) {
      return null;
    }
    clearFeedback();
    const body = buildBody(form.value);
    const result = await safety.write(() => getApiClient().PUT("/api/v1/admin/shop-settings", { body: { ...body, version: current.version } }), {
      onSuccess: (saved) => {
        apply(saved);
        message.value = SAVED_MESSAGE;
      },
      onRefused: (status, refusedBody) => {
        if (failure(status, refusedBody)) {
          safety.offerRestore(OTHER_VERSION_MESSAGE);
        }
      },
    });
    return result === null ? null : result === "success" ? "success" : "failure";
  }

  return { form, view, loaded, loadError, busy, locked, safety, dirty, canSave, message, error, errorsAt, save, discard };
}
