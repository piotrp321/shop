/** Polish plural: one, few (2–4 except 12–14) and many. */
export function plural(count: number, one: string, few: string, many: string): string {
  if (count === 1) return one;
  const tens = count % 100;
  const units = count % 10;
  return units >= 2 && units <= 4 && (tens < 12 || tens > 14) ? few : many;
}

export function membersLabel(count: number): string {
  return `${count} ${plural(count, "członek", "członków", "członków")}`;
}

export function permissionsLabel(count: number): string {
  return `${count} ${plural(count, "uprawnienie", "uprawnienia", "uprawnień")}`;
}

/** Who loses the role, for the confirmation of a deletion. */
export function losingLabel(count: number): string {
  if (count === 0) return "Rola nie ma członków, więc nikt nie straci uprawnień.";
  return `Rolę i jej uprawnienia straci ${count} ${plural(count, "pracownik", "pracowników", "pracowników")}.`;
}
