import { type CatalogGroup, permissionLabel } from "./permissionTree";

/** What the history says about one change: its title and the lines of what was added, removed or renamed. */
export interface HistoryLine {
  kind: "added" | "removed" | "changed";
  text: string;
}

type State = Record<string, unknown> | null | undefined;

const KIND_LABELS: Record<string, string> = {
  role_created: "Utworzenie roli",
  role_changed: "Zmiana roli",
  role_deleted: "Usunięcie roli",
  member_added: "Nadanie roli",
  member_removed: "Odebranie roli",
  access_changed: "Zmiana dostępu",
  totp_reset: "Reset TOTP",
  totp_exemption_granted: "Przyznanie zwolnienia z TOTP",
  totp_exemption_revoked: "Odebranie zwolnienia z TOTP",
};

export function kindLabel(kind: string): string {
  return KIND_LABELS[kind] ?? kind;
}

function strings(state: State, field: string): string[] {
  const value = state?.[field];
  if (!Array.isArray(value)) return [];
  return value.map((item) => (typeof item === "string" ? item : typeof item === "object" && item !== null && "name" in item ? String(item.name) : String(item)));
}

function text(state: State, field: string): string | null {
  const value = state?.[field];
  return typeof value === "string" ? value : null;
}

/**
 * The lines of a change from the states before and after it that the API recorded: the name and the description that
 * changed, the permissions and roles that were added or removed. Labels come from the catalog; a key it no longer has
 * shows as itself.
 */
export function historyLines(before: State, after: State, catalog: CatalogGroup[] | null): HistoryLine[] {
  const lines: HistoryLine[] = [];
  // Granting and taking away one role record the role alone (`{ role: { id, name } }`).
  const role = before?.role ?? after?.role;
  if (typeof role === "object" && role !== null && "name" in role) lines.push({ kind: "changed", text: `Rola: ${String(role.name)}` });
  const name = [text(before, "name"), text(after, "name")];
  if (name[0] !== null && name[1] !== null && name[0] !== name[1]) lines.push({ kind: "changed", text: `Nazwa: ${name[0]} → ${name[1]}` });
  const description = [text(before, "description"), text(after, "description")];
  if (description[0] !== null && description[1] !== null && description[0] !== description[1]) lines.push({ kind: "changed", text: "Zmieniono opis" });

  const label = (key: string) => (catalog === null ? key : permissionLabel(catalog, key));
  const diff = (field: string, describe: (value: string) => string, noun: string) => {
    const old = strings(before, field);
    const now = strings(after, field);
    const added = now.filter((value) => !old.includes(value));
    const removed = old.filter((value) => !now.includes(value));
    if (added.length > 0) lines.push({ kind: "added", text: `${noun} dodane: ${added.map(describe).join(", ")}` });
    if (removed.length > 0) lines.push({ kind: "removed", text: `${noun} odebrane: ${removed.map(describe).join(", ")}` });
  };
  // The TOTP operations record a flag before and after: `totp` (configured) and `totpExempt`.
  if (before?.totp === true && after?.totp === false) lines.push({ kind: "removed", text: "Usunięto skonfigurowany TOTP" });
  if (after?.totpExempt === true) lines.push({ kind: "added", text: "Zwolnienie z TOTP przyznane" });
  if (before?.totpExempt === true && after?.totpExempt === false) lines.push({ kind: "removed", text: "Zwolnienie z TOTP odebrane" });
  diff("roles", (value) => value, "Role");
  diff("permissions", label, "Uprawnienia");
  return lines;
}
