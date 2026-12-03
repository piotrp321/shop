import * as Sentry from "@sentry/nextjs";
import { afterAll, beforeAll, describe, expect, it, vi } from "vitest";
import { register } from "../../instrumentation";

/**
 * The server of the store as the chart starts it by default and in `prod` (spec: docs/features/sentry/spec.md, P4):
 * a DSN and no sample rate. Tracing is off, not only unsampled: with any rate, 0 too, the SDK would instrument every
 * request. Errors still go to Sentry (`server.test.ts`).
 */
beforeAll(async () => {
  vi.stubEnv("NEXT_RUNTIME", "nodejs");
  vi.stubEnv("SENTRY_DSN", "http://public@127.0.0.1:9/1");
  vi.stubEnv("SENTRY_TRACES_SAMPLE_RATE", undefined);
  await register();
});

afterAll(async () => {
  await Sentry.close(0);
  vi.unstubAllEnvs();
});

describe("the server without a sample rate", () => {
  it("starts the SDK for errors with tracing off", () => {
    const client = Sentry.getClient();
    expect(client?.getOptions().dsn).toContain("public@127.0.0.1");
    expect(client?.getOptions().tracesSampleRate).toBeUndefined();
  });
});
