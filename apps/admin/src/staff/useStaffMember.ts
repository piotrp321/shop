import { type MaybeRefOrGetter, onMounted, onUnmounted, ref, toValue, watch } from "vue";
import { getApiClient } from "@/api/client";
import type { StaffAccount } from "./useStaffList";
import { FORBIDDEN_MESSAGE, KEYCLOAK_UNAVAILABLE, OPERATION_UNAVAILABLE, OPERATION_UNKNOWN } from "./messages";

export const NOT_FOUND_MESSAGE = "Nie znaleźliśmy pracownika.";

/** The operations of the card (docs/features/admin-totp/spec.md, „Panel”). */
export type TotpOperation = "grant" | "revoke" | "reset";

/** What an operation did: `ok` with the account after it, or the message to say in its dialog. */
export type TotpOutcome = { ok: true; account: StaffAccount } | { ok: false; message: string };

/** The operations that end every session of the account: on one's own account they end the current one too. */
export const ENDS_SESSIONS: ReadonlySet<TotpOperation> = new Set(["revoke", "reset"]);

function loadFailureMessage(status: number): string {
  switch (status) {
    case 403:
      return FORBIDDEN_MESSAGE;
    case 503:
      return KEYCLOAK_UNAVAILABLE;
    default:
      return `Nie udało się pobrać pracownika (HTTP ${status}).`;
  }
}

function operationFailureMessage(status: number): string {
  switch (status) {
    case 403:
      return FORBIDDEN_MESSAGE;
    case 404:
      return `${NOT_FOUND_MESSAGE} Konto mogło zostać usunięte.`;
    case 503:
      return OPERATION_UNAVAILABLE;
    default:
      return `Operacja się nie powiodła (HTTP ${status}).`;
  }
}

/**
 * One staff account and its TOTP operations (docs/features/admin-totp/spec.md, T8–T11): the account as the API sent it,
 * and after an operation the account from its answer. A 404 on loading is no error to retry (`notFound`), a 403 is not
 * worth a retry either. `busy` is true while an operation runs, so the dialog holds its button; only the newest load may
 * change the state, and an operation's answer replaces the account only while it is still the one shown.
 */
export function useStaffMember(staffId: MaybeRefOrGetter<string>) {
  const account = ref<StaffAccount | null>(null);
  const loading = ref(false);
  const error = ref<string | null>(null);
  const forbidden = ref(false);
  const notFound = ref(false);
  const busy = ref(false);

  let latest = 0;

  async function load(): Promise<void> {
    const request = ++latest;
    loading.value = true;
    try {
      const result = await getApiClient().GET("/api/v1/admin/staff/{id}", { params: { path: { id: toValue(staffId) } } });
      if (request !== latest) {
        return;
      }
      forbidden.value = result.response.status === 403;
      notFound.value = result.response.status === 404;
      if (result.data) {
        account.value = result.data;
        error.value = null;
      } else if (notFound.value) {
        account.value = null;
        error.value = null;
      } else {
        error.value = loadFailureMessage(result.response.status);
      }
    } catch {
      if (request === latest) {
        error.value = "Nie udało się pobrać pracownika. Sprawdź połączenie z API.";
        forbidden.value = false;
        notFound.value = false;
      }
    } finally {
      if (request === latest) {
        loading.value = false;
      }
    }
  }

  function send(operation: TotpOperation, id: string) {
    const params = { params: { path: { id } } };
    const client = getApiClient();
    switch (operation) {
      case "grant":
        return client.PUT("/api/v1/admin/staff/{id}/totp-exemption", params);
      case "revoke":
        return client.DELETE("/api/v1/admin/staff/{id}/totp-exemption", params);
      case "reset":
        return client.POST("/api/v1/admin/staff/{id}/totp-reset", params);
    }
  }

  /** Runs an operation on the account that is shown. */
  async function run(operation: TotpOperation): Promise<TotpOutcome> {
    const id = toValue(staffId);
    busy.value = true;
    try {
      const result = await send(operation, id);
      if (result.data) {
        if (toValue(staffId) === id) {
          account.value = result.data;
        }
        return { ok: true, account: result.data };
      }
      return { ok: false, message: operationFailureMessage(result.response.status) };
    } catch {
      return { ok: false, message: OPERATION_UNKNOWN };
    } finally {
      busy.value = false;
    }
  }

  watch(
    () => toValue(staffId),
    () => {
      account.value = null;
      error.value = null;
      notFound.value = false;
      void load();
    },
  );

  onMounted(() => {
    void load();
  });

  onUnmounted(() => {
    latest++;
  });

  return { account, loading, error, forbidden, notFound, busy, retry: load, run };
}
