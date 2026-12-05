(async () => {
  // Outgoing HTTP requests of this process (undici: fetch) per page request, via diagnostics_channel; the subscribers
  // are removed at the end. Records origin, path+query, status, x-cache and duration of every API call.
  const dc = process.getBuiltinModule("node:diagnostics_channel");
  const http = process.getBuiltinModule("node:http");
  const PORT = Number(process.env.PORT || 3000);
  let current = null;
  const started = new WeakMap();
  const onCreate = ({ request }) => { started.set(request, performance.now()); if (current) current.calls.push({ req: request, origin: request.origin, path: request.path, method: request.method }); };
  const onHeaders = ({ request, response }) => {
    if (!current) return;
    const c = current.calls.find((x) => x.req === request);
    if (!c) return;
    c.status = response.statusCode;
    const h = response.headers; // array of Buffers [k, v, k, v]
    for (let i = 0; i < h.length; i += 2) { const k = String(h[i]).toLowerCase(); if (k === "x-cache" || k === "age" || k === "cache-control") c[k] = String(h[i + 1]); }
    c.ttfbMs = performance.now() - started.get(request);
  };
  const onTrailers = ({ request }) => { if (!current) return; const c = current.calls.find((x) => x.req === request); if (c) c.ms = performance.now() - started.get(request); };
  dc.subscribe("undici:request:create", onCreate);
  dc.subscribe("undici:request:headers", onHeaders);
  dc.subscribe("undici:request:trailers", onTrailers);
  const plan = __PLAN__;
  const out = [];
  try {
    for (const step of plan) {
      if (step.gapMs) await new Promise((r) => setTimeout(r, step.gapMs));
      current = { calls: [] };
      const t0 = performance.now();
      const res = await new Promise((resolve) => {
        http.get({ host: "127.0.0.1", port: PORT, path: step.path, headers: { host: __HOST__, "accept-encoding": "gzip", "x-forwarded-proto": "https" } }, (r) => {
          r.on("data", () => {}); r.on("end", () => resolve({ status: r.statusCode, cache: r.headers["x-nextjs-cache"] ?? null, wall: performance.now() - t0 }));
        }).on("error", (e) => resolve({ error: String(e) }));
      });
      await new Promise((r) => setTimeout(r, 400));
      out.push({ ...step, ...res, calls: current.calls.map(({ req, ...c }) => c) });
      current = null;
    }
  } finally {
    dc.unsubscribe("undici:request:create", onCreate);
    dc.unsubscribe("undici:request:headers", onHeaders);
    dc.unsubscribe("undici:request:trailers", onTrailers);
  }
  return out;
})()
