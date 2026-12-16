import { computed, onBeforeUnmount, onMounted, type Ref, ref, watch } from "vue";
import { problemDetail, splitViolations } from "@/api/problem";
import { OTHER_VERSION_MESSAGE, type ReadResult, type RequestComparison, type WriteOutcome } from "@/composables/formRequests";
import { type FormSafetyState, useFormSafety } from "@/composables/useFormSafety";

export type Report = (path: string, title: string) => void;

/** How an action ended; null when it did not start or its answer came after the form was left. */
export type ActionResult = "success" | "failure" | null;

export const MODIFIED_MESSAGE = "Treść została w międzyczasie zmieniona. Twoje zmiany zostają w formularzu.";
export const FORBIDDEN_MESSAGE = "Nie masz dostępu do treści sklepu.";

/** What the form of a content object (banner, section, information page, featured categories) is made of. */
export interface ContentFormConfig<V extends { version: number }, F, B> {
  /** The key of the object being edited (id or slug), null for a new one. Read again when the route changes. */
  key: () => string | null;
  empty: () => F;
  fromView: (view: V) => F;
  /** What the form sends for `typed`, or null when a typed value cannot be sent at all; `report` gets the error and its field. */
  buildBody: (typed: F, report: Report | null) => B | null;
  /** The text the unsaved changes are compared as; defaults to JSON of the draft. */
  snapshot?: (typed: F) => string;
  /** Whether a path of a violation belongs to a field of the form. */
  isField: (propertyPath: string) => boolean;
  read: (key: string) => Promise<ReadResult<V>>;
  create?: (body: B) => Promise<WriteOutcome<V>>;
  revise: (key: string, body: B, version: number) => Promise<WriteOutcome<V>>;
  compare?: RequestComparison;
  /** Whether the form has a request of its own (an upload) that a read must not overlap. */
  hasOwnRequest?: () => boolean;
  texts: {
    saved: string;
    /** The object in the genitive for „Nie udało się pobrać …”, e.g. „baneru”. */
    noun: string;
    notFound: string;
    gone: string;
    unknownCreate: string;
  };
  onSaved: () => void;
  onLateSaved?: (message: string) => void;
}

/** What `ContentFormFrame` needs from the form of a content object. */
export interface ContentFormHandle {
  loaded: Readonly<{ value: boolean }>;
  loadError: Readonly<{ value: string | null }>;
  busy: Readonly<{ value: boolean }>;
  locked: Readonly<{ value: boolean }>;
  safety: FormSafetyState;
  dirty: Readonly<{ value: boolean }>;
  canSave: Readonly<{ value: boolean }>;
  message: Readonly<{ value: string | null }>;
  error: Readonly<{ value: string | null }>;
  save: () => Promise<ActionResult>;
  discard: () => boolean;
}

/**
 * The form of one content object (docs/features/content/spec.md): loads it (or starts an empty one), tracks unsaved
 * changes, saves with the version it shows and puts the answers of the API at the right place. The rules of the values
 * are the API's: its 422 answers land at the field they name. A 409 of a change is a version that moved on (the draft
 * stays, „Odrzuć moje zmiany…” shows the server state); a 409 of a creation is the limit of objects. The requests are
 * run by `useFormSafety` (fields locked from the save to its answer, an unknown result is never „nie udało się”).
 */
export function useContentForm<V extends { version: number }, F, B>(config: ContentFormConfig<V, F, B>) {
  const snapshot = config.snapshot ?? ((typed: F) => JSON.stringify(typed));
  const form = ref(config.empty()) as Ref<F>;
  const view = ref<V | null>(null) as Ref<V | null>;
  const baseline = ref(snapshot(config.empty()));
  const loaded = ref(false);
  const loadError = ref<string | null>(null);
  const message = ref<string | null>(null);
  const error = ref<string | null>(null);
  const fieldErrors = ref<Record<string, string[]>>({});
  let latest = 0;

  const safety = useFormSafety<V, B>({
    id: () => config.key(),
    read: fetchObject,
    version: () => view.value?.version ?? null,
    draftRequest: () => config.buildBody(form.value, null),
    servedRequest: (served) => config.buildBody(config.fromView(served), null),
    adopt: (served) => {
      apply(served);
      clearFeedback();
    },
    onLateSuccess: (text) => config.onLateSaved?.(text),
    compare: config.compare,
    hasOwnRequest: config.hasOwnRequest,
    newObject: { unknownMessage: config.texts.unknownCreate, ownNote: "Możliwe, że utworzył go Twój wcześniejszy zapis." },
  });

  const busy = computed(() => safety.writing.value);
  const locked = computed(() => safety.locked.value);
  const dirty = computed(() => snapshot(form.value) !== baseline.value);
  const canSave = computed(() => !busy.value && !safety.reading.value && loaded.value && (view.value === null || dirty.value));

  function errorsAt(path: string): string[] {
    return fieldErrors.value[path] ?? [];
  }

  function addFieldError(path: string, title: string): void {
    fieldErrors.value = { ...fieldErrors.value, [path]: [...(fieldErrors.value[path] ?? []), title] };
  }

  function clearFeedback(): void {
    message.value = null;
    error.value = null;
    fieldErrors.value = {};
  }

  function apply(data: V): void {
    form.value = config.fromView(data);
    view.value = data;
    baseline.value = snapshot(form.value);
  }

  function startNew(): void {
    form.value = config.empty();
    view.value = null;
    baseline.value = snapshot(form.value);
    loadError.value = null;
    loaded.value = true;
  }

  async function fetchObject(key: string): Promise<ReadResult<V>> {
    try {
      return await config.read(key);
    } catch {
      return null;
    }
  }

  async function load(key: string): Promise<void> {
    const request = ++latest;
    loadError.value = null;
    const result = await fetchObject(key);
    if (request !== latest) {
      return;
    }
    if (result !== null && "data" in result) {
      apply(result.data);
      loaded.value = true;
    } else if (result === null) {
      loadError.value = `Nie udało się pobrać ${config.texts.noun}. Sprawdź połączenie z API.`;
    } else if (result.status === 404) {
      loadError.value = config.texts.notFound;
    } else if (result.status === 403) {
      loadError.value = FORBIDDEN_MESSAGE;
    } else {
      loadError.value = `Nie udało się pobrać ${config.texts.noun} (HTTP ${result.status}).`;
    }
  }

  function open(key: string | null): void {
    safety.reset();
    clearFeedback();
    if (key === null) {
      latest++;
      startNew();
    } else {
      loaded.value = false;
      view.value = null;
      void load(key);
    }
  }

  onMounted(() => open(config.key()));
  onBeforeUnmount(() => {
    latest++;
    safety.dispose();
  });
  watch(
    () => config.key(),
    (key) => open(key),
  );

  /** Throws away the unsaved changes (true when a message about the server took the focus). */
  function discard(): boolean {
    const current = view.value;
    if (current === null || busy.value || locked.value) {
      return false;
    }
    form.value = config.fromView(current);
    clearFeedback();
    return safety.draftDiscarded();
  }

  function validationFailure(body: unknown, status: number): void {
    const { fields, message: rest } = splitViolations(body, config.isField, `API odrzuciło dane (HTTP ${status}).`);
    for (const { propertyPath, title } of fields) {
      addFieldError(propertyPath, title);
    }
    if (rest !== null) {
      error.value = rest;
    }
  }

  /** Returns whether the staff member may ask for the object as the API has it. */
  function failure(status: number, body: unknown): boolean {
    switch (status) {
      case 409:
        if (view.value === null) {
          error.value = problemDetail(body) ?? "Nie udało się zapisać (HTTP 409).";
          return false;
        }
        error.value = MODIFIED_MESSAGE;
        return true;
      case 422:
        validationFailure(body, status);
        return false;
      case 403:
        error.value = "Nie masz uprawnień do zmiany treści sklepu.";
        return false;
      case 404:
        error.value = config.texts.gone;
        return false;
      default:
        error.value = `Nie udało się zapisać (HTTP ${status}).`;
        return false;
    }
  }

  async function save(): Promise<ActionResult> {
    if (!canSave.value) {
      return null;
    }
    const current = view.value;
    const key = config.key();
    clearFeedback();
    const body = config.buildBody(form.value, addFieldError);
    if (body === null) {
      return "failure";
    }
    const result = await safety.write(
      () => {
        if (current === null || key === null) {
          return config.create!(body);
        }
        return config.revise(key, body, current.version);
      },
      {
        onSuccess: (saved) => {
          apply(saved);
          message.value = config.texts.saved;
          config.onSaved();
        },
        onRefused: (status, refusedBody) => {
          if (failure(status, refusedBody)) {
            safety.offerRestore(OTHER_VERSION_MESSAGE);
          }
        },
      },
    );
    return result === null ? null : result === "success" ? "success" : "failure";
  }

  return { form, view, loaded, loadError, busy, locked, safety, dirty, canSave, message, error, errorsAt, save, discard };
}

/** Reads an object through the generated client in the shape `useFormSafety` wants. */
export async function toRead<V>(request: Promise<{ data?: V; response: { status: number } }>): Promise<ReadResult<V>> {
  const result = await request;
  return result.data ? { data: result.data } : { status: result.response.status };
}
