import { computed, onBeforeUnmount, ref } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { useFormSafety } from "@/composables/useFormSafety";
import { ACCOUNT_KEY_REUSED_MESSAGE, type StaffAccountFields, type VersionedAccount, accountFailure, versioned } from "./accountForm";
import type { StaffAccount } from "./useStaffList";

type Body = components["schemas"]["StaffAccountRequest"];

export interface NewStaffDraft extends StaffAccountFields {
  /** Sorted, so the order of the clicks is no change. */
  roleIds: string[];
  permissions: string[];
}

export type ActionResult = "success" | "failure" | null;

const FORBIDDEN = "Nie możesz założyć tego konta: nie masz uprawnienia do kont pracowników albo nadajesz role lub uprawnienia, których nie masz.";

function emptyDraft(): NewStaffDraft {
  return { username: "", firstName: "", lastName: "", email: "", roleIds: [], permissions: [] };
}

function buildBody(draft: NewStaffDraft): Body {
  return {
    username: draft.username.trim(),
    firstName: draft.firstName,
    lastName: draft.lastName,
    email: draft.email.trim(),
    roleIds: [...draft.roleIds].sort(),
    permissions: [...draft.permissions].sort(),
  };
}

/**
 * The form of a new staff account (docs/features/staff-admin/spec.md, „Panel”): the login, the names and the e-mail, and,
 * for a staff member with `staff.roles.manage`, the roles and the direct permissions. Every rule of the values is the
 * API's: its 422 lands at the field it names, a taken login or e-mail (409 `staff-username-taken`, `staff-email-taken`) at
 * its field. The account gets the invitation e-mail from the API.
 *
 * The creation carries an `Idempotency-Key` made once for the opened form and sent with every save of it, so a save
 * repeated after a lost answer (or a 503, which may leave the account done in part) creates the account once; the same key
 * with another content is a 409. The save runs through `useFormSafety`.
 */
export function useNewStaffForm(options: { onSaved: (account: StaffAccount) => void; onLateSaved?: (message: string) => void }) {
  const form = ref<NewStaffDraft>(emptyDraft());
  const baseline = ref(JSON.stringify(buildBody(emptyDraft())));
  const error = ref<string | null>(null);
  const fieldErrors = ref<Record<string, string[]>>({});
  // The key of this opened form; every save of it sends the same one.
  const idempotencyKey = crypto.randomUUID();

  const safety = useFormSafety<VersionedAccount, Body>({
    id: () => null,
    read: async () => null,
    version: () => null,
    draftRequest: () => buildBody(form.value),
    servedRequest: () => null,
    adopt: () => undefined,
    onLateSuccess: (text) => options.onLateSaved?.(text),
    newObject: { unknownMessage: "Nie wiemy, czy konto zostało założone.", ownNote: "Możliwe, że założył je Twój wcześniejszy zapis." },
  });

  const busy = computed(() => safety.writing.value);
  const locked = computed(() => safety.locked.value);
  const dirty = computed(() => JSON.stringify(buildBody(form.value)) !== baseline.value);
  const canSave = computed(() => !busy.value && !safety.reading.value);

  onBeforeUnmount(() => safety.dispose());

  function errorsAt(path: string): string[] {
    return fieldErrors.value[path] ?? [];
  }

  function clearFeedback(): void {
    error.value = null;
    fieldErrors.value = {};
  }

  function failure(status: number, body: unknown): void {
    const { fields, message } = accountFailure(status, body, FORBIDDEN);
    for (const { path, title } of fields) {
      fieldErrors.value = { ...fieldErrors.value, [path]: [...(fieldErrors.value[path] ?? []), title] };
    }
    error.value = message === ACCOUNT_KEY_REUSED_MESSAGE ? safety.withDuplicateNote(message) : message;
  }

  /** Creates the account; null when nothing was sent or the answer is not the form's any more. */
  async function save(): Promise<ActionResult> {
    if (!canSave.value) {
      return null;
    }
    clearFeedback();
    const body = buildBody(form.value);
    const result = await safety.write(
      async () => {
        const outcome = await getApiClient().POST("/api/v1/admin/staff", { params: { header: { "Idempotency-Key": idempotencyKey } }, body });
        return { ...outcome, data: outcome.data === undefined ? undefined : versioned(outcome.data) };
      },
      {
        onSuccess: (saved) => {
          // The draft is the account now: leaving the form asks nothing.
          baseline.value = JSON.stringify(buildBody(form.value));
          options.onSaved(saved);
        },
        onRefused: failure,
      },
    );
    return result === null ? null : result === "success" ? "success" : "failure";
  }

  return { form, busy, locked, safety, dirty, canSave, error, errorsAt, save };
}
