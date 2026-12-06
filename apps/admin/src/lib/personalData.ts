/**
 * The personal data of an order is removed 30 days after it was placed (docs/features/privacy/spec.md): the API then
 * sends empty texts. A name shows „Dane usunięte”, any other value „—”, so nothing reads as a blank or links nowhere.
 */
export const REMOVED_NAME = "Dane usunięte";
export const NO_VALUE = "—";

export function nameOrRemoved(name: string): string {
  return name === "" ? REMOVED_NAME : name;
}

export function valueOrDash(value: string): string {
  return value === "" ? NO_VALUE : value;
}
