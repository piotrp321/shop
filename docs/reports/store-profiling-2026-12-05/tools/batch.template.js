(async () => {
  // Sequential page requests to this very process (127.0.0.1:PORT), with the CPU of the process per request:
  // from the start of a request until SETTLE ms after its last byte (so work done after the response, e.g. the ISR
  // write to Redis, is counted). The client side uses raw http (no decompression), so its cost is small.
  const http = process.getBuiltinModule("node:http");
  const plan = __PLAN__; // [{label, path, gapMs}]
  const SETTLE = __SETTLE__;
  const PORT = Number(process.env.PORT || 3000);
  const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
  const cpu = () => { const u = process.cpuUsage(); return u.user + u.system; };
  const idle0 = cpu(); const idleT0 = performance.now();
  await sleep(2000);
  const idleRateUsPerMs = (cpu() - idle0) / (performance.now() - idleT0);
  const results = [];
  for (const step of plan) {
    if (step.gapMs) await sleep(step.gapMs);
    const c0 = cpu(); const t0 = performance.now();
    const r = await new Promise((resolve) => {
      const req = http.get({ host: "127.0.0.1", port: PORT, path: step.path, headers: { host: __HOST__, "accept-encoding": "gzip", "x-forwarded-proto": "https", "user-agent": "perf-profiling" } }, (res) => {
        let bytes = 0; let ttfb = null;
        res.on("data", (d) => { if (ttfb === null) ttfb = performance.now() - t0; bytes += d.length; });
        res.on("end", () => resolve({ status: res.statusCode, cache: res.headers["x-nextjs-cache"] ?? null, rewrite: res.headers["x-middleware-rewrite"] ?? null, bytes, ttfb, wall: performance.now() - t0 }));
      });
      req.on("error", (e) => resolve({ status: 0, error: String(e), wall: performance.now() - t0 }));
      req.setTimeout(30000, () => req.destroy(new Error("timeout")));
    });
    await sleep(SETTLE);
    const elapsed = performance.now() - t0;
    const cpuUs = cpu() - c0;
    results.push({ ...step, ...r, cpuMs: cpuUs / 1000, cpuNetMs: (cpuUs - idleRateUsPerMs * elapsed) / 1000 });
  }
  return { idleRateUsPerMs, results };
})()
