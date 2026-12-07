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

/** The marks of the account itself: a test account, an account that may not log in. */
export function accountBadges(account: StaffAccount): StaffBadge[] {
  const badges: StaffBadge[] = [];
  if (account.testAccount) {
    badges.push({ key: "test", label: "Konto testowe", variant: "info" });
  }
  if (!account.enabled) {
    badges.push({ key: "disabled", label: "Nieaktywne", variant: "danger" });
  }
  return badges;
}
