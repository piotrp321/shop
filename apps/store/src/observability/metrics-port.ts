/**
 * The port of the metrics of the Node.js process (`STORE_METRICS_PORT`, src/observability/process-metrics.ts). Apart from
 * the server of the metrics because `instrumentation.ts` imports it statically and Next.js compiles that file for the
 * Edge runtime too, where the Node built-ins of the server do not exist.
 */

/** The port of the metrics, or null (off) for a missing or invalid value. */
export function readMetricsPort(env: Record<string, string | undefined>): number | null {
  const written = env.STORE_METRICS_PORT?.trim() ?? "";
  if (!/^[0-9]{1,5}$/.test(written)) return null;
  const port = Number(written);
  return port >= 1 && port <= 65535 ? port : null;
}
