import { pageOfSegment } from "./catalog-href";
import { normalizePhrase } from "./listing-query";

/**
 * What the path of a search (`/szukaj/<phrase>` and its pages `/szukaj/<phrase>/<n>`) is: the phrase (the segment
 * decoded, in the form the store searches it) on a page, an address to redirect to (a phrase that is not normalised,
 * `/…/1`), or nothing (404: a segment that does not decode, a bad page, more segments).
 */
export type SearchPath =
  | { kind: "search"; phrase: string; page: number | undefined }
  | { kind: "redirect"; phrase: string; page: number | undefined }
  | { kind: "not-found" };

export function parseSearchPath(segment: string, rest: string[] = []): SearchPath {
  let phrase: string;
  try {
    phrase = decodeURIComponent(segment);
  } catch {
    return { kind: "not-found" };
  }
  if (rest.length > 1) return { kind: "not-found" };
  const page = rest.length === 0 || rest[0] === "1" ? undefined : pageOfSegment(rest[0]);
  if (page === null) return { kind: "not-found" };
  const normalized = normalizePhrase(phrase);
  return normalized !== phrase || rest[0] === "1" ? { kind: "redirect", phrase: normalized, page } : { kind: "search", phrase, page };
}
