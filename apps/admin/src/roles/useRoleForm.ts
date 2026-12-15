import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue";
import { getApiClient } from "@/api/client";
import { problemDetail, problemType, splitViolations } from "@/api/problem";
import { OTHER_VERSION_MESSAGE, type ReadResult } from "@/composables/formRequests";
import { useFormSafety } from "@/composables/useFormSafety";
import { NO_DOMINANCE_MESSAGE } from "./messages";
import type { RoleView } from "./types";

/** What the staff member edits: the texts as typed and the permission keys in catalog order (`permissionTree.ts`). */
export interface RoleFormData {
  name: string;
  description: string;
  permissions: string[];
}

export interface RoleFormOptions {
  /** The id of the role being edited, null for a new one. Read again when the route changes. */
  roleId: () => string | null;
  /** Called after a save succeeded with the saved role, so that the view can go to its details. */
  onSaved: (role: RoleView) => void;
  onLateSaved?: (message: string) => void;
}

export type ActionResult = "success" | "failure" | null;

interface Body {
  name: string;
  description: string;
  permissions: string[];
}

const FIELD_ROOTS = new Set(["name", "description", "permissions"]);

export const SAVED_MESSAGE = "Rola zapisana.";
export const MODIFIED_MESSAGE = "Rola została w międzyczasie zmieniona. Twoje zmiany zostają w formularzu.";
const NAME_TAKEN_MESSAGE = "Rola o tej nazwie już istnieje.";

function emptyForm(): RoleFormData {
  return { name: "", description: "", permissions: [] };
}

function fromView(view: RoleView): RoleFormData {
  return { name: view.name, description: view.description, permissions: [...view.permissions] };
}

/** The request is the draft as typed: the rules of the values (length, uniqueness, closed set) are the API's. */
function buildBody(typed: RoleFormData): Body {
  return { name: typed.name, description: typed.description, permissions: [...typed.permissions] };
}

/**
 * The role form (docs/features/staff-rbac/spec.md, „Panel”): loads a role (or starts an empty one), tracks unsaved
 * changes and saves with `expectedVersion`. The tree keeps the permission set closed, the API still checks it (422 at
 * „permissions”). A taken name lands at „Nazwa”; another 409 keeps the draft and offers the role as the API has it.
 * Requests go through `useFormSafety`, like every form of the panel.
 */
export function useRoleForm(options: RoleFormOptions) {
  const form = ref<RoleFormData>(emptyForm());
  const view = ref<RoleView | null>(null);
  const baseline = ref(JSON.stringify(emptyForm()));
  const loaded = ref(false);
  const loadError = ref<string | null>(null);
  const message = ref<string | null>(null);
  const error = ref<string | null>(null);
  const fieldErrors = ref<Record<string, string[]>>({});
  let latest = 0;

  const safety = useFormSafety<RoleView, Body>({
    id: () => view.value?.id ?? options.roleId(),
    read: fetchRole,
    version: () => view.value?.version ?? null,
    draftRequest: () => buildBody(form.value),
    servedRequest: (served) => buildBody(fromView(served)),
    adopt: (served) => {
      apply(served);
      clearFeedback();
    },
    onLateSuccess: (text) => options.onLateSaved?.(text),
    newObject: { unknownMessage: "Nie wiemy, czy rola została utworzona.", ownNote: "Możliwe, że utworzył ją Twój wcześniejszy zapis." },
  });

  const busy = computed(() => safety.writing.value);
  const locked = computed(() => safety.locked.value);
  const dirty = computed(() => JSON.stringify(form.value) !== baseline.value);
  /** An existing role the staff member may not change (the dominance rule): the form only shows it. */
  const readOnly = computed(() => view.value !== null && !view.value.canManage);
  const canSave = computed(() => !busy.value && !safety.reading.value && loaded.value && !readOnly.value && (view.value === null || dirty.value));

  function errorsAt(path: string): string[] {
    return fieldErrors.value[path] ?? [];
  }

  function addFieldError(path: string, title: string): void {
    // A violation of one key of the set („permissions[3]”) is shown at the tree.
    const root = path.startsWith("permissions") ? "permissions" : path;
    fieldErrors.value = { ...fieldErrors.value, [root]: [...(fieldErrors.value[root] ?? []), title] };
  }

  function clearFeedback(): void {
    message.value = null;
    error.value = null;
    fieldErrors.value = {};
  }

  function apply(data: RoleView): void {
    form.value = fromView(data);
    view.value = data;
    baseline.value = JSON.stringify(form.value);
  }

  async function fetchRole(id: string): Promise<ReadResult<RoleView>> {
    try {
      const result = await getApiClient().GET("/api/v1/admin/roles/{id}", { params: { path: { id } } });
      return result.data ? { data: result.data } : { status: result.response.status };
    } catch {
      return null;
    }
  }

  async function loadRole(id: string): Promise<void> {
    const request = ++latest;
    loadError.value = null;
    const result = await fetchRole(id);
    if (request !== latest) return;
    if (result !== null && "data" in result) {
      apply(result.data);
      loaded.value = true;
    } else if (result === null) {
      loadError.value = "Nie udało się pobrać roli. Sprawdź połączenie z API.";
    } else if (result.status === 404) {
      loadError.value = "Ta rola nie istnieje.";
    } else if (result.status === 403) {
      loadError.value = "Nie masz dostępu do ról i uprawnień.";
    } else {
      loadError.value = `Nie udało się pobrać roli (HTTP ${result.status}).`;
    }
  }

  function open(id: string | null): void {
    safety.reset();
    clearFeedback();
    if (id === null) {
      latest++;
      form.value = emptyForm();
      view.value = null;
      baseline.value = JSON.stringify(form.value);
      loadError.value = null;
      loaded.value = true;
    } else {
      loaded.value = false;
      view.value = null;
      void loadRole(id);
    }
  }

  onMounted(() => open(options.roleId()));
  onBeforeUnmount(() => {
    latest++;
    safety.dispose();
  });
  watch(
    () => options.roleId(),
    (id) => open(id),
  );

  function discard(): boolean {
    const current = view.value;
    if (busy.value || locked.value) return false;
    form.value = current === null ? emptyForm() : fromView(current);
    clearFeedback();
    return safety.draftDiscarded();
  }

  /** Returns whether the staff member may ask for the role as the API has it. Only a 4xx reaches it. */
  function failure(status: number, body: unknown): boolean {
    switch (status) {
      case 409: {
        const type = problemType(body);
        if (type === "role-name-taken") {
          addFieldError("name", safety.withDuplicateNote(problemDetail(body) ?? NAME_TAKEN_MESSAGE));
          return false;
        }
        error.value = MODIFIED_MESSAGE;
        return view.value !== null;
      }
      case 422: {
        const { fields, message: other } = splitViolations(body, (path) => FIELD_ROOTS.has(path.replace(/\[.*$/, "")), `API odrzuciło dane (HTTP ${status}).`);
        for (const { propertyPath, title } of fields) addFieldError(propertyPath, title);
        if (other !== null) error.value = other;
        return false;
      }
      case 403:
        error.value = NO_DOMINANCE_MESSAGE;
        return false;
      case 404:
        error.value = "Ta rola już nie istnieje.";
        return false;
      default:
        error.value = `Nie udało się zapisać roli (HTTP ${status}).`;
        return false;
    }
  }

  async function save(): Promise<ActionResult> {
    if (!canSave.value) return null;
    const current = view.value;
    clearFeedback();
    const body = buildBody(form.value);
    const result = await safety.write(
      () =>
        current === null
          ? getApiClient().POST("/api/v1/admin/roles", { body })
          : getApiClient().PUT("/api/v1/admin/roles/{id}", {
              params: { path: { id: current.id } },
              body: { ...body, expectedVersion: current.version },
            }),
      {
        onSuccess: (saved) => {
          apply(saved);
          message.value = SAVED_MESSAGE;
          options.onSaved(saved);
        },
        onRefused: (status, refusedBody) => {
          if (failure(status, refusedBody)) safety.offerRestore(OTHER_VERSION_MESSAGE);
        },
      },
    );
    return result === null ? null : result === "success" ? "success" : "failure";
  }

  return { form, view, loaded, loadError, busy, locked, readOnly, safety, dirty, canSave, message, error, errorsAt, save, discard };
}
