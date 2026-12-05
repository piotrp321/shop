import { readFileSync } from 'node:fs';
const host = process.argv[3]; const port = process.env.PORT || 9229; const expr = readFileSync(process.argv[2], 'utf8');
const list = await (await fetch(`http://${host}:${port}/json`)).json();
const url = list[0].webSocketDebuggerUrl.replace(/\/\/[^/]+\//, `//${host}:${port}/`);
const ws = new WebSocket(url);
await new Promise((r, j) => { ws.onopen = r; ws.onerror = j; });
const call = (id, method, params) => new Promise(r => { const h = e => { const m = JSON.parse(e.data); if (m.id === id) { ws.removeEventListener('message', h); r(m); } }; ws.addEventListener('message', h); ws.send(JSON.stringify({ id, method, params })); });
const res = await call(1, 'Runtime.evaluate', { expression: expr, awaitPromise: true, returnByValue: true, timeout: 120000 });
console.log(res.result?.result?.value ?? JSON.stringify(res));
if (process.argv[4] === 'close') { ws.send(JSON.stringify({ id: 2, method: 'Runtime.evaluate', params: { expression: 'process._debugEnd()' } })); }
setTimeout(() => process.exit(0), 1000);
