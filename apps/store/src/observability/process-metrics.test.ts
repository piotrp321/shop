import { spawn } from "node:child_process";
import { request } from "node:http";
import { afterEach, describe, expect, it } from "vitest";
import { readMetricsPort, startProcessMetrics, type ProcessMetrics } from "./process-metrics";

/**
 * The metrics of the process of Node.js of the store (docs/stack.md, "Sklep"): the text Alloy scrapes on the port of
 * `STORE_METRICS_PORT`, never on the port of the shop.
 */

let running: ProcessMetrics | null = null;

afterEach(async () => {
  await running?.close();
  running = null;
});

function get(port: number, path: string): Promise<{ status: number; type: string; body: string }> {
  return new Promise((resolve, reject) => {
    request({ host: "127.0.0.1", port, path }, (response) => {
      let body = "";
      response.on("data", (chunk) => (body += chunk));
      response.on("end", () => resolve({ status: response.statusCode ?? 0, type: response.headers["content-type"] ?? "", body }));
    })
      .on("error", reject)
      .end();
  });
}

/** The value of one series of the text, by its name and labels as written. */
function value(text: string, series: string): number {
  const line = text.split("\n").find((l) => l.startsWith(`${series} `));
  if (line === undefined) throw new Error(`no series ${series} in:\n${text}`);
  return Number(line.slice(series.length + 1));
}

async function start(): Promise<number> {
  running = await startProcessMetrics(0);
  return running.port;
}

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

describe("the metrics server", () => {
  it("serves the metrics of the process in the text format of Prometheus", async () => {
    const port = await start();
    const { status, type, body } = await get(port, "/metrics");

    expect(status).toBe(200);
    expect(type).toBe("text/plain; version=0.0.4; charset=utf-8");
    expect(value(body, "nodejs_heap_used_bytes")).toBeGreaterThan(0);
    expect(value(body, "nodejs_heap_total_bytes")).toBeGreaterThanOrEqual(value(body, "nodejs_heap_used_bytes"));
    expect(value(body, "nodejs_heap_limit_bytes")).toBeGreaterThan(value(body, "nodejs_heap_total_bytes"));
    expect(value(body, "process_resident_memory_bytes")).toBeGreaterThan(0);
    expect(value(body, "nodejs_external_memory_bytes")).toBeGreaterThanOrEqual(0);
    const utilization = value(body, "nodejs_eventloop_utilization_ratio");
    expect(utilization).toBeGreaterThanOrEqual(0);
    expect(utilization).toBeLessThanOrEqual(1);
    expect(body).toContain("# TYPE nodejs_gc_duration_seconds_total counter\n");
    expect(body.endsWith("\n")).toBe(true);
  });

  it("gives the delay of the event loop since the previous scrape, in seconds", async () => {
    const port = await start();
    await get(port, "/metrics");
    // The monitor records from its second tick after the start or a reset (resolution 10 ms): a block right after the
    // scrape is not seen.
    await new Promise((resolve) => setTimeout(resolve, 30));
    // Blocks the loop for 120 ms: the maximum delay of the next scrape is at least about that long.
    const until = Date.now() + 120;
    while (Date.now() < until) {
      /* busy */
    }
    await new Promise((resolve) => setTimeout(resolve, 30));
    const blocked = await get(port, "/metrics");
    expect(value(blocked.body, "nodejs_eventloop_delay_max_seconds")).toBeGreaterThan(0.08);
    expect(value(blocked.body, "nodejs_eventloop_delay_max_seconds")).toBeLessThan(5);
    expect(value(blocked.body, "nodejs_eventloop_delay_p99_seconds")).toBeLessThanOrEqual(
      value(blocked.body, "nodejs_eventloop_delay_max_seconds"),
    );

    // The window starts again at each scrape: the block does not count twice.
    await new Promise((resolve) => setTimeout(resolve, 30));
    const after = await get(port, "/metrics");
    expect(value(after.body, "nodejs_eventloop_delay_max_seconds")).toBeLessThan(0.08);
  });

  it("counts the time of the garbage collection by its kind", async () => {
    const port = await start();
    let garbage: number[][] = [];
    for (let i = 0; i < 200; i++) {
      garbage.push(new Array(10_000).fill(i));
      if (garbage.length > 20) garbage = [];
    }
    // The observer of the collections reports them asynchronously.
    await new Promise((resolve) => setTimeout(resolve, 50));
    const { body } = await get(port, "/metrics");
    const kinds = body
      .split("\n")
      .filter((line) => line.startsWith("nodejs_gc_duration_seconds_total{"))
      .map((line) => /kind="([a-z]+)"/.exec(line)?.[1]);
    expect(kinds).toEqual(["minor", "major", "incremental", "weakcb"]);
    expect(value(body, 'nodejs_gc_duration_seconds_total{kind="minor"}')).toBeGreaterThan(0);
  });

  it("does not keep the process alive by itself", async () => {
    const script = `import("./src/observability/process-metrics.ts").then((m) => m.startProcessMetrics(0))`;
    const child = spawn(process.execPath, ["--experimental-strip-types", "-e", script], { stdio: "ignore" });
    const code = await new Promise<number | null>((resolve) => {
      const timer = setTimeout(() => {
        child.kill();
        resolve(-1);
      }, 10_000);
      child.on("exit", (exitCode) => {
        clearTimeout(timer);
        resolve(exitCode);
      });
    });
    expect(code).toBe(0);
  });

  it("answers 404 to any other path, so it serves nothing of the shop", async () => {
    const port = await start();
    expect((await get(port, "/")).status).toBe(404);
    expect((await get(port, "/metrics/x")).status).toBe(404);
  });
});
