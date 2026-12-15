import { defineStore } from "pinia";
import { ref } from "vue";
import { getApiClient } from "@/api/client";
import type { components } from "@/api/schema";
import { LOGOUT_MESSAGE, reportLoginProblem } from "@/auth/loginProblem";
import { getUserManager } from "@/auth/userManager";
import { setSentryUser } from "@/observability";

export type StaffMe = components["schemas"]["StaffMeResponse"];

/** The reloads of /me after a 403 are at least this far apart: one for a burst of refused requests, never a loop. */
export const FORBIDDEN_RELOAD_INTERVAL_MS = 30_000;

export const useAuthStore = defineStore("auth", () => {
  /** The signed-in staff member as the API reports them; the roles and permissions come from the API, never from the token. */
  const staff = ref<StaffMe | null>(null);
  const error = ref<string | null>(null);
  const logoutFailed = ref(false);
  /** True from the moment the sign-out redirect starts until it fails; views must not hold back the page leaving then. */
  const signingOut = ref(false);

  async function load(): Promise<void> {
    error.value = null;
    try {
      const { data } = await getApiClient().GET("/api/v1/admin/me");
      if (data) {
        staff.value = data;
        setSentryUser(data.id);
      } else {
        error.value = "Nie udało się pobrać danych pracownika.";
      }
    } catch {
      error.value = "Nie udało się pobrać danych pracownika.";
    }
  }

  let reloading = false;
  let lastReload = Number.NEGATIVE_INFINITY;

  /**
   * After a 403 the permissions may have changed (docs/features/staff-rbac/spec.md, D9: a change works from the next
   * request): /me is read once more and the menu, the routes and the actions follow it. A reload that fails keeps what was
   * shown; the screen that got the 403 says so itself.
   */
  async function refreshAfterForbidden(): Promise<void> {
    if (staff.value === null || reloading || Date.now() - lastReload < FORBIDDEN_RELOAD_INTERVAL_MS) {
      return;
    }
    reloading = true;
    lastReload = Date.now();
    try {
      const { data } = await getApiClient().GET("/api/v1/admin/me");
      if (data) {
        staff.value = data;
      }
    } catch {
      // Nothing to say: the screen that was refused shows its own message.
    } finally {
      reloading = false;
    }
  }

  async function logout(): Promise<void> {
    signingOut.value = true;
    // The identity leaves the events as soon as the sign-out starts, also when it then fails: the session is being ended.
    // The next successful load of /me sets it again.
    setSentryUser(null);
    try {
      await getUserManager().signoutRedirect();
      logoutFailed.value = false;
    } catch {
      signingOut.value = false;
      logoutFailed.value = true;
      reportLoginProblem(LOGOUT_MESSAGE);
    }
  }

  return { staff, error, logoutFailed, signingOut, load, refreshAfterForbidden, logout };
});
