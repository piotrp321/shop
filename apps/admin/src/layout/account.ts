import type { StaffMe } from "@/stores/auth";

/** The name the panel gives the superadministrator, who has every permission and no business role (D4). */
export const SUPER_ADMIN_LABEL = "Superadministrator";

/** The roles of an account as the panel names them: the names of its roles, or the superadministrator. */
export interface RoleSummary {
  /** The first name (the API sends the roles sorted by name), or null when the account has no role. */
  first: string | null;
  /** How many roles there are besides the first: „+N” (D11 of docs/features/staff-rbac/spec.md). */
  more: number;
  /** Every name, in the order of the API. */
  all: string[];
}

/** What the panel says about the roles of an account (`/me`, a staff account of the list or the card). */
export function roleSummary(account: Pick<StaffMe, "superAdmin" | "roles">): RoleSummary {
  const all = account.superAdmin ? [SUPER_ADMIN_LABEL] : account.roles.map((role) => role.name);
  return { first: all[0] ?? null, more: Math.max(all.length - 1, 0), all };
}
