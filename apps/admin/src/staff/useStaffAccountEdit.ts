import { type Ref, computed, onBeforeUnmount, ref, watch } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import type { ReadResult } from "@/composables/formRequests";
import { useFormSafety } from "@/composables/useFormSafety";
import { type VersionedAccount, accountFailure, emailOf, versioned } from "./accountForm";
import { ACCOUNT_FORBIDDEN_MESSAGE } from "./accountOperations";
import type { StaffAccount } from "./useStaffList";

type Body = components["schemas"]["StaffAccountUpdateRequest"];

export interface AccountEditDraft {
  firstName: string;
  lastName: string;
  email: string;
}

export type ActionResult = "success" | "failure" | null;

export const ACCOUNT_SAVED_MESSAGE = "Dane konta zapisane.";

function fromAccount(account: StaffAccount): AccountEditDraft {
  return { firstName: account.firstName ?? "", lastName: account.lastName ?? "", email: account.email ?? "" };
}

function buildBody(draft: AccountEditDraft): Body {
  return { firstName: draft.firstName, lastName: draft.lastName, email: emailOf(draft.email) };
}

/**
 * The edit of the names and the e-mail of an account in the section „Konto” of the staff card (docs/features/staff-admin/
 * spec.md, „Panel”): `start` opens the form with the account the card shows, `save` sends `PUT /staff/{id}`, its answer
 * replaces the account of the card (`onSaved`) and closes the form. A blank e-mail removes the address. The rules of the
 * values are the API's (422 at the field, a taken e-mail at the e-mail). The save runs through `useFormSafety`; the
 * account has no version, so „Sprawdź stan” only says whether the server has the draft.
 */
export function useStaffAccountEdit(options: { staffId: () => string; account: Ref<StaffAccount | null>; onSaved: (account: StaffAccount) => void; onLateSaved?: (message: string) => void }) {
  const editing = ref(false);
  const form = ref<AccountEditDraft>({ firstName: "", lastName: "", email: "" });
  const baseline = ref("");
  const error = ref<string | null>(null);
  const fieldErrors = ref<Record<string, string[]>>({});

  async function read(id: string): Promise<ReadResult<VersionedAccount>> {
    try {
      const result = await getApiClient().GET("/api/v1/admin/staff/{id}", { params: { path: { id } } });
      return result.data ? { data: versioned(result.data) } : { status: result.response.status };
    } catch {
      return null;
    }
  }

  const safety = useFormSafety<VersionedAccount, Body>({
    id: () => options.staffId(),
    read,
    version: () => (options.account.value === null ? null : 0),
    draftRequest: () => buildBody(form.value),
    draftState: () => form.value,
    servedRequest: (served) => buildBody(fromAccount(served)),
    adopt: (served) => {
      options.onSaved(served);
      apply(served);
      clearFeedback();
    },
    onLateSuccess: (text) => options.onLateSaved?.(text),
    newObject: { unknownMessage: "Nie wiemy, czy dane konta zostały zapisane.", ownNote: "Możliwe, że zapisał je Twój wcześniejszy zapis." },
  });

  const busy = computed(() => safety.writing.value);
  const locked = computed(() => safety.locked.value);
  const dirty = computed(() => editing.value && JSON.stringify(buildBody(form.value)) !== baseline.value);
  const canSave = computed(() => editing.value && !busy.value && !safety.reading.value);

  function errorsAt(path: string): string[] {
    return fieldErrors.value[path] ?? [];
  }

  function clearFeedback(): void {
    error.value = null;
    fieldErrors.value = {};
  }

  function apply(account: StaffAccount): void {
    form.value = fromAccount(account);
    baseline.value = JSON.stringify(buildBody(form.value));
  }

  /** Opens the form with the account the card shows. */
  function start(): void {
    const account = options.account.value;
    if (account === null || editing.value) {
      return;
    }
    safety.reset();
    clearFeedback();
    apply(account);
    editing.value = true;
  }

  /** „Anuluj”: the form closes and the draft goes; nothing while a request runs. */
  function cancel(): boolean {
    if (busy.value || locked.value) {
      return false;
    }
    safety.reset();
    clearFeedback();
    editing.value = false;
    return true;
  }

  // Another account on the card: the form of the previous one closes, its answers are ignored.
  watch(
    () => options.staffId(),
    () => {
      safety.reset();
      clearFeedback();
      editing.value = false;
    },
  );

  onBeforeUnmount(() => safety.dispose());

  async function save(): Promise<ActionResult> {
    if (!canSave.value) {
      return null;
    }
    clearFeedback();
    const id = options.staffId();
    const body = buildBody(form.value);
    const result = await safety.write(
      async () => {
        const outcome = await getApiClient().PUT("/api/v1/admin/staff/{id}", { params: { path: { id } }, body });
        return { ...outcome, data: outcome.data === undefined ? undefined : versioned(outcome.data) };
      },
      {
        onSuccess: (saved) => {
          options.onSaved(saved);
          apply(saved);
          editing.value = false;
        },
        onRefused: (status, refused) => {
          const { fields, message } = accountFailure(status, refused, ACCOUNT_FORBIDDEN_MESSAGE);
          for (const { path, title } of fields) {
            fieldErrors.value = { ...fieldErrors.value, [path]: [...(fieldErrors.value[path] ?? []), title] };
          }
          error.value = message;
        },
      },
    );
    return result === null ? null : result === "success" ? "success" : "failure";
  }

  return { editing, form, busy, locked, safety, dirty, canSave, error, errorsAt, start, cancel, save };
}
