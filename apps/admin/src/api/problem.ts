/** Readers of an API problem details body (RFC 9457). They only read what the API said; they decide nothing. */

const PROBLEM_TYPE_PREFIX = "tag:piotrp321.github.io,2026:shop/problems/";

export type Violation = { propertyPath: string; title: string };

function field(body: unknown, name: string): unknown {
  return typeof body === "object" && body !== null ? (body as Record<string, unknown>)[name] : undefined;
}

/** The `detail` of the body, null when it is missing or empty. */
export function problemDetail(body: unknown): string | null {
  const detail = field(body, "detail");
  return typeof detail === "string" && detail !== "" ? detail : null;
}

/** The `type` of the body without the prefix of the shop's problem types (`product-modified`), any other type as it is (`about:blank`). */
export function problemType(body: unknown): string | null {
  const type = field(body, "type");
  if (typeof type !== "string" || type === "") {
    return null;
  }
  return type.startsWith(PROBLEM_TYPE_PREFIX) ? type.slice(PROBLEM_TYPE_PREFIX.length) : type;
}

/** The violations of a 422 that have a title; a violation without a path has the path "" (it belongs to no field). */
export function violationsOf(body: unknown): Violation[] {
  const violations = field(body, "violations");
  if (!Array.isArray(violations)) {
    return [];
  }
  return violations.flatMap((violation): Violation[] => {
    const title = field(violation, "title");
    const propertyPath = field(violation, "propertyPath");
    return typeof title === "string" && title !== "" ? [{ propertyPath: typeof propertyPath === "string" ? propertyPath : "", title }] : [];
  });
}
