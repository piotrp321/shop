import { getApiClient } from "@/api/client";
import { problemDetail } from "@/api/problem";
import type { StaffAccount } from "./useStaffList";
import { OPERATION_UNAVAILABLE, OPERATION_UNKNOWN } from "./messages";

/** The operations on the account itself (docs/features/staff-admin/spec.md, „Panel”). */
export type AccountOperation = "deactivate" | "activate" | "invite";

/** What an operation did: `ok` with the account after it, or the message to say in its dialog. */
export type AccountOutcome = { ok: true; account: StaffAccount } | { ok: false; message: string };

/** A 403 of an account operation: the permission is gone, or the dominance (D4 and the rule of docs/features/staff-rbac/spec.md). */
export const ACCOUNT_FORBIDDEN_MESSAGE =
  "Nie możesz zmienić tego konta: nie masz uprawnienia do kont pracowników albo to Twoje konto, konto superadministratora lub konto z uprawnieniami, których nie masz.";

/** What the dialog of each operation says: the effect, as the API does it (D9 of the spec). */
export const ACCOUNT_OPERATIONS: Record<AccountOperation, { title: (username: string) => string; description: string; confirm: string; done: string; destructive: boolean }> = {
  deactivate: {
    title: (username) => `Dezaktywować konto ${username}?`,
    description:
      "Pracownik nie zaloguje się do panelu, a jego sesje się zakończą. Token, który już ma, działa jeszcze do 5 minut. Role i uprawnienia konta zostają, więc po aktywacji wróci z tym samym dostępem.",
    confirm: "Dezaktywuj",
    done: "Konto jest nieaktywne, a sesje pracownika zakończone.",
    destructive: true,
  },
  activate: {
    title: (username) => `Aktywować konto ${username}?`,
    description: "Pracownik znowu zaloguje się do panelu, z rolami i uprawnieniami, które konto ma teraz.",
    confirm: "Aktywuj",
    done: "Konto jest aktywne.",
    destructive: false,
  },
  invite: {
    title: (username) => `Wysłać zaproszenie do ${username} ponownie?`,
    description:
      "Pracownik dostanie e-mail z linkiem do ustawienia nowego hasła, ważnym 12 godzin. Jeśli ma już hasło, link je zmieni; wcześniejsze linki też działają do wygaśnięcia.",
    confirm: "Wyślij zaproszenie",
    done: "Zaproszenie wysłane.",
    destructive: false,
  },
};

function failureMessage(status: number, body: unknown): string {
  switch (status) {
    case 403:
      return ACCOUNT_FORBIDDEN_MESSAGE;
    case 404:
      return "Nie znaleźliśmy pracownika. Konto mogło zostać usunięte w Keycloaku.";
    case 409:
      return problemDetail(body) ?? `Operacja się nie powiodła (HTTP ${status}).`;
    case 503:
      return OPERATION_UNAVAILABLE;
    default:
      return `Operacja się nie powiodła (HTTP ${status}).`;
  }
}

function send(operation: AccountOperation, id: string) {
  const params = { params: { path: { id } } };
  const client = getApiClient();
  switch (operation) {
    case "deactivate":
      return client.POST("/api/v1/admin/staff/{id}/deactivate", params);
    case "activate":
      return client.POST("/api/v1/admin/staff/{id}/activate", params);
    case "invite":
      return client.POST("/api/v1/admin/staff/{id}/invitation", params);
  }
}

/** Runs an operation on an account; it never throws. Every operation is idempotent on the API, so a retry is safe. */
export async function runAccountOperation(operation: AccountOperation, id: string): Promise<AccountOutcome> {
  try {
    const result = await send(operation, id);
    if (result.data) {
      return { ok: true, account: result.data };
    }
    return { ok: false, message: failureMessage(result.response.status, result.error) };
  } catch {
    return { ok: false, message: OPERATION_UNKNOWN };
  }
}
