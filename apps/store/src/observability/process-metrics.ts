import { createServer, type Server } from "node:http";
import type { AddressInfo } from "node:net";
import { constants, monitorEventLoopDelay, performance, PerformanceObserver, type EventLoopUtilization } from "node:perf_hooks";
import { getHeapStatistics } from "node:v8";

/**
 * The metrics of the Node.js process of the store, in the text format of Prometheus, on their own port
 * (`STORE_METRICS_PORT`) that only Alloy scrapes (docs/stack.md, "Sklep"). Only Node built-ins, no client library:
 * the names are the ones the allow-list of Alloy keeps (`infra/k8s/argocd/apps/monitoring.yaml`, `shop_store`).
 */

export interface ProcessMetrics {
  readonly port: number;
  close(): Promise<void>;
}

/** The port of the metrics, or null (off) for a missing or invalid value. */
export function readMetricsPort(env: Record<string, string | undefined>): number | null {
  const written = env.STORE_METRICS_PORT?.trim() ?? "";
  if (!/^[0-9]{1,5}$/.test(written)) return null;
  const port = Number(written);
  return port >= 1 && port <= 65535 ? port : null;
}

const GC_KINDS: ReadonlyArray<readonly [number, string]> = [
  [constants.NODE_PERFORMANCE_GC_MINOR, "minor"],
  [constants.NODE_PERFORMANCE_GC_MAJOR, "major"],
  [constants.NODE_PERFORMANCE_GC_INCREMENTAL, "incremental"],
  [constants.NODE_PERFORMANCE_GC_WEAKCB, "weakcb"],
];

function gauge(name: string, help: string, value: number): string {
  return `# HELP ${name} ${help}\n# TYPE ${name} gauge\n${name} ${value}\n`;
}

/** Starts the server of the metrics on the port (0: any free port, for tests). */
export function startProcessMetrics(port: number): Promise<ProcessMetrics> {
  // The delay and the utilization of the loop are for the window since the previous scrape. The monitor records from
  // its second tick after a reset, so the first 10 ms after each scrape are not measured.
  const delay = monitorEventLoopDelay({ resolution: 10 });
  delay.enable();
  let utilization: EventLoopUtilization = performance.eventLoopUtilization();

  const gcSeconds = new Map<number, number>(GC_KINDS.map(([kind]) => [kind, 0]));
  const gc = new PerformanceObserver((list) => {
    for (const entry of list.getEntries()) {
      // Entries of the type gc carry their kind in `detail` (NodeGCPerformanceDetail), which PerformanceEntry does not type.
      const kind = (entry as PerformanceEntry & { detail?: { kind?: number } }).detail?.kind;
      if (kind !== undefined && gcSeconds.has(kind)) gcSeconds.set(kind, (gcSeconds.get(kind) ?? 0) + entry.duration / 1000);
    }
  });
  gc.observe({ entryTypes: ["gc"] });

  function render(): string {
    const now = performance.eventLoopUtilization();
    const window = performance.eventLoopUtilization(now, utilization);
    utilization = now;
    const delayP99 = delay.percentile(99) / 1e9;
    const delayMax = delay.max / 1e9;
    delay.reset();
    const heap = getHeapStatistics();
    const memory = process.memoryUsage();

    let gcText =
      "# HELP nodejs_gc_duration_seconds_total Time spent in garbage collection by kind.\n" +
      "# TYPE nodejs_gc_duration_seconds_total counter\n";
    for (const [kind, name] of GC_KINDS) gcText += `nodejs_gc_duration_seconds_total{kind="${name}"} ${gcSeconds.get(kind) ?? 0}\n`;

    return (
      gauge("nodejs_eventloop_delay_p99_seconds", "p99 event loop delay since the previous scrape.", delayP99) +
      gauge("nodejs_eventloop_delay_max_seconds", "Maximum event loop delay since the previous scrape.", delayMax) +
      gauge("nodejs_eventloop_utilization_ratio", "Event loop utilization since the previous scrape.", window.utilization) +
      gcText +
      gauge("nodejs_heap_used_bytes", "V8 heap used.", heap.used_heap_size) +
      gauge("nodejs_heap_total_bytes", "V8 heap allocated.", heap.total_heap_size) +
      gauge("nodejs_heap_limit_bytes", "V8 heap size limit.", heap.heap_size_limit) +
      gauge("nodejs_external_memory_bytes", "Memory of C++ objects bound to JavaScript objects.", memory.external) +
      gauge("process_resident_memory_bytes", "Resident set size.", memory.rss)
    );
  }

  const server: Server = createServer((request, response) => {
    if (request.method !== "GET" || request.url !== "/metrics") {
      response.writeHead(404).end();
      return;
    }
    response.writeHead(200, { "Content-Type": "text/plain; version=0.0.4; charset=utf-8" }).end(render());
  });

  function stop(): void {
    delay.disable();
    gc.disconnect();
  }

  return new Promise((resolve, reject) => {
    server.once("error", (error) => {
      stop();
      reject(error);
    });
    server.listen(port, () => {
      // The server of the shop keeps the process alive; this one never does, so a process that runs register() and must
      // end (a worker of the build) ends.
      server.unref();
      resolve({
        port: (server.address() as AddressInfo).port,
        close: () =>
          new Promise<void>((done) => {
            stop();
            server.close(() => done());
          }),
      });
    });
  });
}
