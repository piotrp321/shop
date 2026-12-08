// CPU profile of a running Node process over the inspector (opened with SIGUSR1): node cdp-profile.mjs <seconds> <out file>
import { writeFileSync } from 'node:fs';
const seconds = Number(process.argv[2] || 120), out = process.argv[3] || '/tmp/store.cpuprofile';
const list = await (await fetch('http://127.0.0.1:9229/json/list')).json();
const ws = new WebSocket(list[0].webSocketDebuggerUrl);
let id = 0; const pending = new Map();
ws.onmessage = (e) => { const m = JSON.parse(e.data); if (m.id && pending.has(m.id)) { pending.get(m.id)(m); pending.delete(m.id); } };
const send = (method, params = {}) => new Promise((res) => { const i = ++id; pending.set(i, res); ws.send(JSON.stringify({ id: i, method, params })); });
await new Promise((r) => (ws.onopen = r));
await send('Profiler.enable');
await send('Profiler.setSamplingInterval', { interval: 500 });
await send('Profiler.start');
console.error(`profiling ${seconds} s`);
await new Promise((r) => setTimeout(r, seconds * 1000));
const { result } = await send('Profiler.stop');
writeFileSync(out, JSON.stringify(result.profile));
console.error(`written ${out}`);
ws.close();
