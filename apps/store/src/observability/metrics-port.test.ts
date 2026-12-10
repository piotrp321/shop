import { describe, expect, it } from "vitest";
import { readMetricsPort } from "./metrics-port";

describe("readMetricsPort", () => {
  it.each([
    ["9464", 9464],
    [" 9464 ", 9464],
    ["1", 1],
    ["65535", 65535],
  ])("reads %j as the port %d", (written, port) => {
    expect(readMetricsPort({ STORE_METRICS_PORT: written })).toBe(port);
  });

  it.each([undefined, "", "   ", "0", "65536", "94a", "-1", "9464.5", "0x10"])("is off for %j", (written) => {
    expect(readMetricsPort({ STORE_METRICS_PORT: written })).toBeNull();
  });
});
