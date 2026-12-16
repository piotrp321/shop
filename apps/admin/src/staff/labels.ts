import type { StaffAccount } from "./useStaffList";

type BadgeVariant = "success" | "warning" | "danger" | "info" | "neutral" | "outline";

export interface StaffBadge {
  key: string;
  label: string;
  variant: BadgeVariant;
}

/** The first and the last name of the account, or null when it has neither. */
export function fullNameOf(account: StaffAccount): string | null {
  const name = [account.firstName, account.lastName].filter((part): part is string => !!part).join(" ");
  return name === "" ? null : name;
}

/** The TOTP of the account as the API reports it, and its exemption (docs/features/admin-totp/spec.md, T8). */
export function totpBadges(account: StaffAccount): StaffBadge[] {
  const badges: StaffBadge[] = [
    account.totpConfigured
      ? { key: "totp", label: "TOTP skonfigurowane", variant: "success" }
      : { key: "totp", label: "TOTP nieskonfigurowane", variant: "neutral" },
  ];
  if (account.totpExempt) {
    badges.push({ key: "exempt", label: "Zwolniony z TOTP", variant: "warning" });
  }
  return badges;
}

/** Whether the account may log in (D9 of docs/features/staff-admin/spec.md: an inactive account keeps its access). */
export function statusBadge(account: StaffAccount): StaffBadge {
  return account.enabled ? { key: "status", label: "Aktywne", variant: "success" } : { key: "status", label: "Nieaktywne", variant: "warning" };
}

/** The mark of a test account (`e2e/support/accounts.ts`). */
export const TEST_BADGE: StaffBadge = { key: "test", label: "Konto testowe", variant: "info" };
