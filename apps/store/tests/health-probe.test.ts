import { existsSync } from "node:fs";
import { join } from "node:path";
import { describe, expect, it } from "vitest";

/**
 * `GET /favicon.ico` is the probe of the store: the healthcheck of the `store` services in infra/docker-compose.yml and
 * the readiness probe in infra/k8s/charts/shop/templates/store.yaml, a static route that does not call the API; Sentry
 * drops its transactions (src/observability/server.ts). Without the file the store never becomes healthy or ready.
 */
describe("the probe of the store", () => {
  it("has the static app/favicon.ico to serve", () => {
    expect(existsSync(join(import.meta.dirname, "..", "app", "favicon.ico"))).toBe(true);
  });
});
