/**
 * The lifetimes of the `use cache` reads of variants D and E (docs/features/frontend-cache/spec.md): Cache Components
 * with the default in-memory caches of each replica. A page in the incremental cache is revalidated after the shortest
 * lifetime of the reads it rendered from, stale while it renders again, and removed after `expire`.
 */
export const CATALOG_LIFE = { revalidate: 3600, expire: 30 * 24 * 3600 };

/** The listing HTML as in variant A (4 s, stale while it renders again); `expire` of 5 minutes keeps it prerenderable. */
export const LISTING_LIFE = { revalidate: 4, expire: 300 };

/** The one param of a dynamic route the build renders (Cache Components need at least one): a 404, no API call. */
export const BUILD_PLACEHOLDER = "__build__";
