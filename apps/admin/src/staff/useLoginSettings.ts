import { onMounted, onUnmounted, ref } from "vue";
import { getApiClient } from "@/api/client";
import { problemType } from "@/api/problem";
import { FORBIDDEN_MESSAGE, KEYCLOAK_UNAVAILABLE, OPERATION_UNAVAILABLE, OPERATION_UNKNOWN } from "./messages";

/** The API cannot tell the state: the login flow of the realm is not the one the Job keycloak-config builds. */
export const POLICY_UNKNOWN_MESSAGE =
  "Nie da się ustalić, czy TOTP jest wymagane: przepływ logowania w Keycloaku różni się od oczekiwanego. Uruchom ponownie konfigurację Keycloaka albo sprawdź log API.";

/** The message of a failed read (`unavailable` for a 503) or change (`OPERATION_UNAVAILABLE`), by the status and the problem. */
function failureMessage(status: number, body: unknown, unavailable: string, otherwise: string): string {
  switch (status) {
    case 403:
      return FORBIDDEN_MESSAGE;
    case 503:
      return problemType(body) === "login-policy-unknown" ? POLICY_UNKNOWN_MESSAGE : unavailable;
    default:
      return `${otherwise} (HTTP ${status}).`;
  }
}

/** What a change did: `ok`, or the message to say in its dialog. */
export type SettingsOutcome = { ok: true } | { ok: false; message: string };

/**
 * The login settings of the staff (docs/features/admin-totp/spec.md, „Panel”): whether TOTP is required of everyone.
 * The switch shows only the state the API sent (`totpRequired`, null while it is not known); a change asks the API and
 * takes the state from its answer, and a failed change loads the state again, because a failure may leave it changed.
 */
export function useLoginSettings() {
  const totpRequired = ref<boolean | null>(null);
  const loading = ref(false);
  const error = ref<string | null>(null);
  const forbidden = ref(false);
  const busy = ref(false);

  let latest = 0;

  async function load(): Promise<void> {
    const request = ++latest;
    loading.value = true;
    try {
      const result = await getApiClient().GET("/api/v1/admin/settings/login");
      if (request !== latest) {
        return;
      }
      forbidden.value = result.response.status === 403;
      if (result.data) {
        totpRequired.value = result.data.totpRequired;
        error.value = null;
      } else {
        totpRequired.value = null;
        error.value = failureMessage(result.response.status, result.error, KEYCLOAK_UNAVAILABLE, "Nie udało się pobrać ustawień logowania");
      }
    } catch {
      if (request === latest) {
        totpRequired.value = null;
        error.value = "Nie udało się pobrać ustawień logowania. Sprawdź połączenie z API.";
        forbidden.value = false;
      }
    } finally {
      if (request === latest) {
        loading.value = false;
      }
    }
  }

  async function change(required: boolean): Promise<SettingsOutcome> {
    busy.value = true;
    try {
      const result = await getApiClient().PUT("/api/v1/admin/settings/login", { body: { totpRequired: required } });
      if (result.data) {
        latest++;
        totpRequired.value = result.data.totpRequired;
        error.value = null;
        return { ok: true };
      }
      void load();
      return { ok: false, message: failureMessage(result.response.status, result.error, OPERATION_UNAVAILABLE, "Nie udało się zmienić ustawienia") };
    } catch {
      void load();
      return { ok: false, message: OPERATION_UNKNOWN };
    } finally {
      busy.value = false;
    }
  }

  onMounted(() => {
    void load();
  });

  onUnmounted(() => {
    latest++;
  });

  return { totpRequired, loading, error, forbidden, busy, retry: load, change };
}
