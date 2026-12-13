import { problemDetail, problemType, splitViolations } from "@/api/problem";
import { CYCLE_MESSAGE, DEPTH_MESSAGE } from "./tree";

export const MODIFIED_MESSAGE = "Kategoria została w międzyczasie zmieniona. Drzewo jest odświeżone, sprawdź je i spróbuj ponownie.";

/** Why a change of the tree was refused, in words for the staff member and with the place the message belongs to. */
export type CategoryProblem =
  /** A sibling has the slug, or a root slug is taken by a store address (a product `p<digits>`, a system route): said at the field. */
  | { kind: "slug-taken"; message: string }
  /** The category changed since the version the screen showed: the tree is reloaded. */
  | { kind: "modified"; message: string }
  /** Too deep, a cycle or not empty: the `detail` of the API, said in the window. */
  | { kind: "blocked"; message: string }
  /** A field is invalid (422): the titles of the violations by field; `message` is what belongs to no field. */
  | { kind: "invalid"; fields: { name?: string[]; slug?: string[] }; message: string | null }
  | { kind: "missing"; message: string }
  | { kind: "forbidden"; message: string }
  | { kind: "failed"; message: string };

const BLOCKED_FALLBACK: Record<string, string> = {
  "category-too-deep": DEPTH_MESSAGE,
  "category-cycle": CYCLE_MESSAGE,
  "category-not-empty": "Przenieś produkty do innej kategorii, zanim usuniesz tę.",
};
const SLUG_TAKEN_FALLBACK = "Ten adres jest już zajęty przez inną kategorię na tym poziomie.";
const SLUG_RESERVED_FALLBACK = "Ten adres jest zarezerwowany w sklepie. Podaj inny slug.";

function conflict(body: unknown, status: number): CategoryProblem {
  const name = problemType(body) ?? "";
  if (name === "category-modified") {
    return { kind: "modified", message: MODIFIED_MESSAGE };
  }
  if (name === "category-slug-taken") {
    return { kind: "slug-taken", message: problemDetail(body) ?? SLUG_TAKEN_FALLBACK };
  }
  if (name === "category-slug-reserved") {
    return { kind: "slug-taken", message: problemDetail(body) ?? SLUG_RESERVED_FALLBACK };
  }
  if (name in BLOCKED_FALLBACK) {
    return { kind: "blocked", message: problemDetail(body) ?? BLOCKED_FALLBACK[name]! };
  }
  return { kind: "failed", message: `Nie udało się zapisać zmiany kategorii (HTTP ${status}).` };
}

function invalid(body: unknown, status: number): CategoryProblem {
  const split = splitViolations(body, (path) => path === "name" || path === "slug", `API odrzuciło dane kategorii (HTTP ${status}).`);
  const fields: { name?: string[]; slug?: string[] } = {};
  for (const { propertyPath, title } of split.fields) {
    (fields[propertyPath as "name" | "slug"] ??= []).push(title);
  }
  return { kind: "invalid", fields, message: split.message };
}

/** The reason of a refused request of the category endpoints, from its status and its problem details body. The API decides; the panel only says it. */
export function categoryProblem(status: number, body: unknown): CategoryProblem {
  switch (status) {
    case 409:
      return conflict(body, status);
    case 422:
      return invalid(body, status);
    case 404:
      return { kind: "missing", message: "Ta kategoria już nie istnieje." };
    case 403:
      return { kind: "forbidden", message: "Nie masz uprawnień do zmiany kategorii." };
    default:
      return { kind: "failed", message: `Nie udało się zapisać zmiany kategorii (HTTP ${status}).` };
  }
}
