import { computed, onBeforeUnmount, onMounted, ref, watch } from "vue";
import { getApiClient } from "@/api/client";
import { splitViolations } from "@/api/problem";
import { OTHER_VERSION_MESSAGE, type ReadResult } from "@/composables/formRequests";
import { useFormSafety } from "@/composables/useFormSafety";
import { FORBIDDEN_MESSAGE, NO_DOMINANCE_MESSAGE } from "@/roles/messages";
import type { StaffAccess } from "@/roles/types";

/** What the staff member edits: the role ids (sorted, so the order of clicks is no change) and the individual permissions. */
export interface StaffAccessFormData {
  roleIds: string[];
  permissions: string[];
}

interface Body {
  roleIds: string[];
  permissions: string[];
}

export type ActionResult = "success" | "failure" | null;

const FIELD_ROOTS = new Set(["roleIds", "permissions"]);

export const SAVED_MESSAGE = "Dostęp pracownika zapisany.";
export const MODIFIED_MESSAGE = "Dostęp pracownika został w międzyczasie zmieniony. Twoje zmiany zostają w formularzu.";

function fromView(view: StaffAccess): StaffAccessFormData {
  return { roleIds: view.roles.map((role) => role.id).sort(), permissions: [...view.permissions] };
}

function buildBody(typed: StaffAccessFormData): Body {
  return { roleIds: [...typed.roleIds].sort(), permissions: [...typed.permissions] };
}

/**
 * The access of one staff member (docs/features/staff-rbac/spec.md, „Kontrakt API”): `GET /staff/{id}/access` shows the
 * roles, the individual permissions and the effective ones with their sources; the form changes the roles and the
 * individual permissions with `expectedVersion` (`PUT`). A superadministrator, and anyone the API says the staff member
 * may not change (`canManage`), is shown read-only. Requests go through `useFormSafety`.
 */
export function useStaffAccessForm(options: { staffId: () => string; onLateSaved?: (message: string) => void }) {
  const form = ref<StaffAccessFormData>({ roleIds: [], permissions: [] });
  const view = ref<StaffAccess | null>(null);
  const baseline = ref("");
  const loadError = ref<string | null>(null);
  const message = ref<string | null>(null);
  const error = ref<string | null>(null);
  const fieldErrors = ref<Record<string, string[]>>({});
  let latest = 0;

  const safety = useFormSafety<StaffAccess, Body>({
    id: () => options.staffId(),
    read: fetchAccess,
    version: () => view.value?.version ?? null,
    draftRequest: () => buildBody(form.value),
    servedRequest: (served) => buildBody(fromView(served)),
    adopt: (served) => {
      apply(served);
      clearFeedback();
    },
    onLateSuccess: (text) => options.onLateSaved?.(text),
    newObject: { unknownMessage: "Nie wiemy, czy dostęp pracownika został zapisany.", ownNote: "Możliwe, że zapisał go Twój wcześniejszy zapis." },
  });

  const loaded = computed(() => view.value !== null);
  const busy = computed(() => safety.writing.value);
  const locked = computed(() => safety.locked.value);
  const editable = computed(() => view.value !== null && view.value.canManage && !view.value.superAdmin);
  const dirty = computed(() => view.value !== null && JSON.stringify(buildBody(form.value)) !== baseline.value);
  const canSave = computed(() => editable.value && !busy.value && !safety.reading.value && dirty.value);

  function errorsAt(path: string): string[] {
    return fieldErrors.value[path] ?? [];
  }

  function clearFeedback(): void {
    message.value = null;
    error.value = null;
    fieldErrors.value = {};
  }

  function apply(data: StaffAccess): void {
    form.value = fromView(data);
    view.value = data;
    baseline.value = JSON.stringify(buildBody(form.value));
  }

  async function fetchAccess(id: string): Promise<ReadResult<StaffAccess>> {
    try {
      const result = await getApiClient().GET("/api/v1/admin/staff/{id}/access", { params: { path: { id } } });
      return result.data ? { data: result.data } : { status: result.response.status };
    } catch {
      return null;
    }
  }

  async function load(): Promise<void> {
    const request = ++latest;
    loadError.value = null;
    const result = await fetchAccess(options.staffId());
    if (request !== latest) return;
    if (result !== null && "data" in result) {
      apply(result.data);
    } else if (result === null) {
      loadError.value = "Nie udało się pobrać dostępu pracownika. Sprawdź połączenie z API.";
    } else if (result.status === 403) {
      loadError.value = FORBIDDEN_MESSAGE;
    } else {
      loadError.value = `Nie udało się pobrać dostępu pracownika (HTTP ${result.status}).`;
    }
  }

  function open(): void {
    safety.reset();
    clearFeedback();
    view.value = null;
    void load();
  }

  onMounted(open);
  onBeforeUnmount(() => {
    latest++;
    safety.dispose();
  });
  watch(() => options.staffId(), open);

  function discard(): boolean {
    const current = view.value;
    if (current === null || busy.value || locked.value) return false;
    form.value = fromView(current);
    clearFeedback();
    return safety.draftDiscarded();
  }

  function failure(status: number, body: unknown): boolean {
    switch (status) {
      case 409:
        error.value = MODIFIED_MESSAGE;
        return true;
      case 422: {
        const { fields, message: other } = splitViolations(body, (path) => FIELD_ROOTS.has(path.replace(/\[.*$/, "")), `API odrzuciło dane (HTTP ${status}).`);
        for (const { propertyPath, title } of fields) {
          const root = propertyPath.replace(/\[.*$/, "");
          fieldErrors.value = { ...fieldErrors.value, [root]: [...(fieldErrors.value[root] ?? []), title] };
        }
        if (other !== null) error.value = other;
        return false;
      }
      case 403:
        error.value = NO_DOMINANCE_MESSAGE;
        return false;
      case 404:
        error.value = "Ten pracownik albo jedna z ról już nie istnieje.";
        return false;
      default:
        error.value = `Nie udało się zapisać dostępu pracownika (HTTP ${status}).`;
        return false;
    }
  }

  async function save(): Promise<ActionResult> {
    const current = view.value;
    if (!canSave.value || current === null) return null;
    clearFeedback();
    const body = buildBody(form.value);
    const result = await safety.write(
      () =>
        getApiClient().PUT("/api/v1/admin/staff/{id}/access", {
          params: { path: { id: options.staffId() } },
          body: { ...body, expectedVersion: current.version },
        }),
      {
        onSuccess: (saved) => {
          apply(saved);
          message.value = SAVED_MESSAGE;
        },
        onRefused: (status, refusedBody) => {
          if (failure(status, refusedBody)) safety.offerRestore(OTHER_VERSION_MESSAGE);
        },
      },
    );
    return result === null ? null : result === "success" ? "success" : "failure";
  }

  return { form, view, loaded, loadError, busy, locked, editable, safety, dirty, canSave, message, error, errorsAt, save, discard, retry: load };
}
