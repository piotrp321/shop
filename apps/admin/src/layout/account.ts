import type { StaffMe } from "@/stores/auth";

type Role = StaffMe["roles"][number];

const ROLE_LABELS: Record<Role, string> = {
  admin: "Administrator",
  support: "Obsługa klienta",
  warehouse: "Magazyn",
  marketing: "Marketing",
};

/** The Polish name of a role of the staff (the API sends the code). */
export function roleLabel(role: Role): string {
  return ROLE_LABELS[role] ?? role;
}
