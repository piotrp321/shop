/**
 * Selection rules of the permission tree on the role form and the staff access form.
 *
 * The API rejects a set that lacks a requirement of one of its permissions (422), so the panel keeps every set
 * closed itself: checking a permission checks what it requires, unchecking it unchecks what depends on it. The
 * catalog (groups, order, requirements) comes from `GET /permissions`; nothing here knows a key.
 */
export interface CatalogPermission {
  key: string;
  label: string;
  description: string;
  requires: string[];
}

export interface CatalogGroup {
  key: string;
  label: string;
  permissions: CatalogPermission[];
}

export type GroupState = boolean | "indeterminate";

function byKey(catalog: readonly CatalogGroup[]): Map<string, CatalogPermission> {
  return new Map(catalog.flatMap((group) => group.permissions.map((permission) => [permission.key, permission])));
}

/** Keys in catalog order, so the saved set and the "changed" comparison do not depend on click order. */
export function inCatalogOrder(catalog: readonly CatalogGroup[], keys: Iterable<string>): string[] {
  const wanted = new Set(keys);
  return catalog.flatMap((group) => group.permissions.map((p) => p.key)).filter((key) => wanted.has(key));
}

/** The key and everything it requires, transitively. */
export function withRequirements(catalog: readonly CatalogGroup[], key: string): Set<string> {
  const permissions = byKey(catalog);
  const closure = new Set<string>();
  const pending = [key];
  while (pending.length > 0) {
    const next = pending.pop() as string;
    if (closure.has(next)) continue;
    closure.add(next);
    pending.push(...(permissions.get(next)?.requires ?? []));
  }
  return closure;
}

/** The key and everything that requires it, transitively. */
export function withDependants(catalog: readonly CatalogGroup[], key: string): Set<string> {
  const all = [...byKey(catalog).values()];
  const closure = new Set<string>();
  const pending = [key];
  while (pending.length > 0) {
    const next = pending.pop() as string;
    if (closure.has(next)) continue;
    closure.add(next);
    pending.push(...all.filter((p) => p.requires.includes(next)).map((p) => p.key));
  }
  return closure;
}

/**
 * Checks or unchecks one permission. A permission the actor may not grant (`allowed` false) is never added or
 * removed by a cascade either: the form shows it disabled and the API would answer 403.
 */
export function toggle(
  catalog: readonly CatalogGroup[],
  selected: readonly string[],
  key: string,
  checked: boolean,
  allowed: (key: string) => boolean = () => true,
): string[] {
  const next = new Set(selected);
  const affected = checked ? withRequirements(catalog, key) : withDependants(catalog, key);
  if ([...affected].some((k) => !allowed(k) && next.has(k) !== checked)) return inCatalogOrder(catalog, next);
  for (const k of affected) {
    if (checked) next.add(k);
    else next.delete(k);
  }
  return inCatalogOrder(catalog, next);
}

/** Checks or unchecks every permission of a group the actor may grant, keeping the set closed. */
export function toggleGroup(
  catalog: readonly CatalogGroup[],
  selected: readonly string[],
  groupKey: string,
  checked: boolean,
  allowed: (key: string) => boolean = () => true,
): string[] {
  const group = catalog.find((g) => g.key === groupKey);
  if (group === undefined) return [...selected];
  return group.permissions
    .filter((p) => allowed(p.key))
    .reduce((current, p) => toggle(catalog, current, p.key, checked, allowed), [...selected]);
}

export function groupState(group: CatalogGroup, selected: readonly string[]): GroupState {
  const count = group.permissions.filter((p) => selected.includes(p.key)).length;
  if (count === 0) return false;
  return count === group.permissions.length ? true : "indeterminate";
}

/** Labels of the selected permissions that require `key`, for the "checked because required by" note. */
export function requiredBy(catalog: readonly CatalogGroup[], selected: readonly string[], key: string): string[] {
  const permissions = byKey(catalog);
  return [...withDependants(catalog, key)]
    .filter((k) => k !== key && selected.includes(k))
    .map((k) => permissions.get(k)?.label ?? k);
}

/** Label of a key for lists outside the tree; a key the catalog no longer has shows as itself. */
export function permissionLabel(catalog: readonly CatalogGroup[], key: string): string {
  const permission = byKey(catalog).get(key);
  if (permission === undefined) return key;
  const group = catalog.find((g) => g.permissions.includes(permission));
  return group === undefined ? permission.label : `${group.label}: ${permission.label}`;
}
