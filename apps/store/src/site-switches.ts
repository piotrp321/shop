import { type BrowserSentryConfig, browserSentryConfig } from "@/observability/config";

/**
 * The switches of this deployment and the configuration of Sentry for the browser, written into the HTML of every page by
 * the root layout (`SiteSwitchesProvider`), so the browser asks for nothing. They are the same for every visitor and
 * constant for a deployment, so Varnish may keep the page; a change of the variables reaches the pages of Varnish with the
 * purge of the tag `pages` that every deployment does (docs/features/frontend-cache/spec.md, F13).
 */
export type SiteSwitches = { demoNotice: boolean; customerAccounts: boolean; sentry: BrowserSentryConfig | null };

function flag(value: string | undefined, fallback: boolean): boolean {
  switch (value?.trim().toLowerCase()) {
    case "true":
      return true;
    case "false":
      return false;
    default:
      return fallback;
  }
}

/**
 * `{ demoNotice, customerAccounts, sentry }` from the server variables `STORE_DEMO_NOTICE` (default `false`),
 * `STORE_CUSTOMER_ACCOUNTS` (default `true`) and `SENTRY_DSN`, `SENTRY_ENVIRONMENT`, `SENTRY_RELEASE` (`sentry` is `null` without
 * a DSN; spec: docs/features/sentry/spec.md, D2). A value is `true` or `false` (any case, spaces around ignored); anything
 * else, also an empty value, gives the default. Read at the request, never at the build.
 */
export function readSiteSwitches(env: Record<string, string | undefined> = process.env): SiteSwitches {
  return {
    demoNotice: flag(env.STORE_DEMO_NOTICE, false),
    customerAccounts: flag(env.STORE_CUSTOMER_ACCOUNTS, true),
    sentry: browserSentryConfig(env),
  };
}
