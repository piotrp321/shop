// Minimal Chrome DevTools Protocol client for the Node inspector (V8 CPU profiler).
// Usage:
//   node cdp.mjs eval <host:port> <expression>                 Runtime.evaluate, awaits a promise, prints the value
//   node cdp.mjs evalfile <host:port> <file.js>                 same, expression read from a file
//   node cdp.mjs run <host:port> <out.cpuprofile|-> <file.js> [intervalUs]
//        starts the CPU profiler (unless out is -), evaluates the file (an async expression), stops, writes the profile,
//        prints the value of the expression as JSON
import { readFileSync, writeFileSync } from "node:fs";

const [mode, target, ...rest] = process.argv.slice(2);
const list = await (await fetch(`http://${target}/json/list`)).json();
const ws = new WebSocket(list[0].webSocketDebuggerUrl);
let id = 0;
const pending = new Map();
ws.onmessage = (m) => {
  const msg = JSON.parse(m.data);
  if (msg.id && pending.has(msg.id)) {
    pending.get(msg.id)(msg);
    pending.delete(msg.id);
  }
};
await new Promise((r, j) => { ws.onopen = r; ws.onerror = j; });
const send = (method, params = {}) =>
  new Promise((resolve, reject) => {
    const n = ++id;
    pending.set(n, (msg) => (msg.error ? reject(new Error(JSON.stringify(msg.error))) : resolve(msg.result)));
    ws.send(JSON.stringify({ id: n, method, params }));
  });
const evaluate = async (expression) => {
  const r = await send("Runtime.evaluate", { expression, awaitPromise: true, returnByValue: true, includeCommandLineAPI: true });
  if (r.exceptionDetails) throw new Error(JSON.stringify(r.exceptionDetails));
  return r.result.value;
};

if (mode === "eval" || mode === "evalfile") {
  const expr = mode === "eval" ? rest[0] : readFileSync(rest[0], "utf8");
  console.log(JSON.stringify(await evaluate(expr)));
  ws.close();
  process.exit(0);
}

const [out, file, intervalArg] = rest;
const profiling = out !== "-";
if (profiling) {
  await send("Profiler.enable");
  await send("Profiler.setSamplingInterval", { interval: Number(intervalArg ?? 250) });
  await send("Profiler.start");
}
const value = await evaluate(readFileSync(file, "utf8"));
if (profiling) {
  const { profile } = await send("Profiler.stop");
  await send("Profiler.disable");
  writeFileSync(out, JSON.stringify(profile));
  console.error(`profile ${out}: ${profile.samples.length} samples`);
}
console.log(JSON.stringify(value));
ws.close();
process.exit(0);
