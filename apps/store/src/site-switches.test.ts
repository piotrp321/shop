import { describe, expect, it } from "vitest";
import { readSiteSwitches } from "./site-switches";

describe("readSiteSwitches", () => {
  it("defaults to no demo notice, customer accounts on and no Sentry when the variables are not set", () => {
    expect(readSiteSwitches({})).toEqual({ demoNotice: false, customerAccounts: true, sentry: null });
  });

  it.each([
    ["true", "true", true, true],
    ["true", "false", true, false],
    ["false", "true", false, true],
    ["false", "false", false, false],
  ])("STORE_DEMO_NOTICE=%s and STORE_CUSTOMER_ACCOUNTS=%s", (demo, accounts, demoNotice, customerAccounts) => {
    expect(readSiteSwitches({ STORE_DEMO_NOTICE: demo, STORE_CUSTOMER_ACCOUNTS: accounts })).toEqual({ demoNotice, customerAccounts, sentry: null });
  });

  it("reads each variable on its own", () => {
    expect(readSiteSwitches({ STORE_DEMO_NOTICE: "true" })).toMatchObject({ demoNotice: true, customerAccounts: true });
    expect(readSiteSwitches({ STORE_CUSTOMER_ACCOUNTS: "false" })).toMatchObject({ demoNotice: false, customerAccounts: false });
  });

  it("ignores case and surrounding spaces of true and false", () => {
    expect(readSiteSwitches({ STORE_DEMO_NOTICE: " TRUE ", STORE_CUSTOMER_ACCOUNTS: "False" })).toMatchObject({ demoNotice: true, customerAccounts: false });
  });

  it.each(["", "1", "0", "yes", "no", "on", "tru"])("falls back to the default for the unknown value %j", (value) => {
    expect(readSiteSwitches({ STORE_DEMO_NOTICE: value, STORE_CUSTOMER_ACCOUNTS: value })).toMatchObject({ demoNotice: false, customerAccounts: true });
  });

  it("gives the browser no Sentry without SENTRY_DSN", () => {
    expect(readSiteSwitches({ SENTRY_ENVIRONMENT: "demo", SENTRY_RELEASE: "abc123" }).sentry).toBeNull();
    expect(readSiteSwitches({ SENTRY_DSN: "  " }).sentry).toBeNull();
  });

  it("gives the browser the DSN, the environment and the release of Sentry, never the sample rate", () => {
    expect(
      readSiteSwitches({ SENTRY_DSN: "https://public@o1.ingest.de.sentry.io/2", SENTRY_ENVIRONMENT: "demo", SENTRY_RELEASE: "abc123", SENTRY_TRACES_SAMPLE_RATE: "0.1" }).sentry,
    ).toEqual({ dsn: "https://public@o1.ingest.de.sentry.io/2", environment: "demo", release: "abc123" });
  });

  it("gives null for the environment and the release of Sentry that are not set", () => {
    expect(readSiteSwitches({ SENTRY_DSN: "https://public@o1.ingest.de.sentry.io/2" }).sentry).toEqual({
      dsn: "https://public@o1.ingest.de.sentry.io/2",
      environment: null,
      release: null,
    });
  });
});
