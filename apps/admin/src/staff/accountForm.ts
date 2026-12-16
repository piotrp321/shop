import { problemDetail, problemType, splitViolations } from "@/api/problem";
import type { StaffAccount } from "./useStaffList";

/** The fields of an account the panel types (the username only for a new account: it never changes). */
export interface StaffAccountFields {
  username: string;
  firstName: string;
  lastName: string;
  email: string;
}

/**
 * The account as `useFormSafety` takes it: Keycloak keeps no version of an account, so the version is always 0 and a
 * change made by someone else in the meantime is never a conflict (the last save wins, like in Keycloak itself).
 */
export type VersionedAccount = StaffAccount & { version: 0 };

export function versioned(account: StaffAccount): VersionedAccount {
  return { ...account, version: 0 };
}

/** Where the 422 and the 409 of an account land: the field they name, else the message above the form. */
export interface AccountFailure {
  fields: { path: string; title: string }[];
  message: string | null;
}

const FIELD_PATH = /^(username|firstName|lastName|email|roleIds|permissions)/;

export const ACCOUNT_KEY_REUSED_MESSAGE =
  "Ten formularz został już zapisany z inną treścią. Sprawdź listę pracowników; nowe konto załóż w nowym formularzu.";

/** The field a path of a violation belongs to (`roleIds[2]` belongs to `roleIds`). */
function fieldOf(path: string): string {
  return path.replace(/\[.*$/, "");
}

/** Sorts a refusal of a save of an account (docs/features/staff-admin/spec.md, „Kontrakt API”). */
export function accountFailure(status: number, body: unknown, forbidden: string): AccountFailure {
  switch (status) {
    case 422: {
      const split = splitViolations(body, (path) => FIELD_PATH.test(path), `API odrzuciło dane konta (HTTP ${status}).`);
      return { fields: split.fields.map(({ propertyPath, title }) => ({ path: fieldOf(propertyPath), title })), message: split.message };
    }
    case 409: {
      const detail = problemDetail(body) ?? `Konto koliduje z innym (HTTP ${status}).`;
      switch (problemType(body)) {
        case "staff-username-taken":
          return { fields: [{ path: "username", title: detail }], message: null };
        case "staff-email-taken":
          return { fields: [{ path: "email", title: detail }], message: null };
        default:
          return { fields: [], message: ACCOUNT_KEY_REUSED_MESSAGE };
      }
    }
    case 403:
      return { fields: [], message: forbidden };
    case 404:
      return { fields: [], message: "Nie znaleźliśmy pracownika albo jednej z ról. Mogły zostać usunięte." };
    default:
      return { fields: [], message: problemDetail(body) ?? `Nie udało się zapisać konta (HTTP ${status}).` };
  }
}

/** The e-mail as the API takes it: trimmed, and blank is no address (`null`); the format is checked by the API. */
export function emailOf(typed: string): string | null {
  const email = typed.trim();
  return email === "" ? null : email;
}
