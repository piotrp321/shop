// Analyzes a V8 .cpuprofile of the store: CPU by category, top self and total functions, folded stacks and an SVG
// flame graph. Positions in .next chunks are resolved through their source maps (node:module SourceMap) when a copy
// of the app directory with maps is given.
// node analyze.mjs <profile> <outPrefix> [appDir with .next and maps] [title]
import { readFileSync, writeFileSync, existsSync } from "node:fs";
import { SourceMap } from "node:module";

const [file, outPrefix, appDir, title = file] = process.argv.slice(2);
// Several profiles (comma separated) are merged: node ids are offset per profile.
const p = { nodes: [], samples: [], timeDeltas: [] };
let off = 0;
for (const f of file.split(",")) {
  const q = JSON.parse(readFileSync(f, "utf8"));
  let max = 0;
  for (const n of q.nodes) { max = Math.max(max, n.id); p.nodes.push({ ...n, id: n.id + off, children: (n.children ?? []).map((c) => c + off) }); }
  for (let i = 0; i < q.samples.length; i++) { p.samples.push(q.samples[i] + off); p.timeDeltas.push(q.timeDeltas[i + 1] ?? 0); }
  off += max + 1;
}
const byId = new Map(p.nodes.map((n) => [n.id, n]));
const parent = new Map();
for (const n of p.nodes) for (const c of n.children ?? []) parent.set(c, n.id);

const maps = new Map();
function sourceOf(url, line, col) {
  if (!appDir || !url.includes("/.next/")) return null;
  const path = appDir + url.slice(url.indexOf("/.next/"));
  if (!maps.has(path)) {
    const mp = path + ".map";
    maps.set(path, existsSync(mp) ? new SourceMap(JSON.parse(readFileSync(mp, "utf8"))) : null);
  }
  const m = maps.get(path);
  if (!m) return null;
  const e = m.findEntry(line, col);
  if (!e || !e.originalSource) return null;
  try { e.originalSource = decodeURIComponent(e.originalSource); } catch {}
  return e;
}
const SENTRY = /@sentry|@opentelemetry|@apm-js-collab|import-in-the-middle|require-in-the-middle|%40sentry|%40opentelemetry|%40apm-js-collab/;
const short = (s) => s.replace(/^.*?\/node_modules\//, "").replace(/^file:\/\/\/app\//, "").replace(/^.*\[project\]\//, "").replace(/ \[.*$/, "");

function frameInfo(n) {
  const cf = n.callFrame;
  let { url, functionName: fn, lineNumber: line, columnNumber: col } = cf;
  fn = fn || "(anonymous)";
  if (cf.scriptId === "0" || url === "") {
    if (["(garbage collector)", "(program)", "(idle)", "(root)"].includes(fn)) return { cat: fn, label: fn, special: true };
    if (url === "" && cf.scriptId !== "0") return { cat: "measurement client", label: `${fn} (eval)` };
    return { cat: null, label: `${fn} (native)` };
  }
  const src = sourceOf(url, line, col);
  let where = short(url);
  if (src) {
    where = short(src.originalSource) + ":" + (src.originalLine + 1);
    if (src.name) fn = fn.length <= 2 ? `${src.name}` : fn;
  } else where += ":" + (line + 1);
  let cat;
  if (url.startsWith("node:")) cat = "Node.js core (http, streams, zlib, timers)";
  else if (SENTRY.test(url)) cat = "Sentry / OpenTelemetry instrumentation";
  else if (url.includes("@redis") || url.includes("cache-handler")) cat = "ISR cache handler + Redis client";
  else if (url.includes("next-server/app-page")) cat = "Next.js + React runtime (RSC, SSR) [app-page runtime]";
  else if (url.includes("next-server/app-route")) cat = "Next.js route handler runtime";
  else if (url.includes("/node_modules/next/")) cat = "Next.js server (router, proxy, response, cache)";
  else if (url.includes("/.next/")) {
    const o = src ? src.originalSource : "";
    if (/\/(src|app)\//.test(o) && !o.includes("node_modules")) cat = "our code (src/, app/)";
    else if (SENTRY.test(o)) cat = "Sentry / OpenTelemetry instrumentation";
    else if (/lucide/i.test(o)) cat = "bundled: lucide-react (icons)";
    else if (o.includes("openapi-fetch")) cat = "bundled: openapi-fetch";
    else if (o.includes("node_modules/next/")) cat = "bundled: next (in app chunk)";
    else if (o.includes("node_modules/")) { const tail = o.split("node_modules/").pop(); cat = "bundled: other libs (" + tail.split("/").slice(0, tail.startsWith("@") ? 2 : 1).join("/") + ")"; }
    else cat = "app chunks (unmapped)";
  } else if (url.includes("/node_modules/")) cat = "other node_modules (" + url.split("/node_modules/")[1].split("/")[0] + ")";
  else cat = "other: " + short(url);
  return { cat, label: `${fn} ${where}` };
}
const info = new Map(p.nodes.map((n) => [n.id, frameInfo(n)]));
const CORE = "Node.js core (http, streams, zlib, timers)";
function ownerOf(id) {
  for (let cur = id; cur !== undefined; cur = parent.get(cur)) {
    const i = info.get(cur);
    if (i.special) { if (cur === id) return i.cat; continue; }
    if (i.cat && i.cat !== CORE) return i.cat;
  }
  return "Node.js core (no app caller: sockets, timers, event loop)";
}
function coreFile(id) {
  const n = byId.get(id); const u = n.callFrame.url;
  if (u.startsWith("node:")) return u;
  return null;
}
function catOf(id) {
  let cur = id;
  while (cur !== undefined) {
    const i = info.get(cur);
    if (i.cat) return i.cat;
    cur = parent.get(cur);
  }
  return "unknown";
}
function stackOf(id) {
  const s = [];
  for (let cur = id; cur !== undefined; cur = parent.get(cur)) {
    const i = info.get(cur);
    if (i.label !== "(root)") s.push(i.label);
  }
  return s.reverse();
}
// sample weights (µs)
const w = new Map();
for (let i = 0; i < p.samples.length; i++) {
  const dt = p.timeDeltas[i];
  w.set(p.samples[i], (w.get(p.samples[i]) ?? 0) + dt);
}
let total = 0, idle = 0;
const cats = new Map(), self = new Map(), folded = new Map(), owners = new Map(), coreFiles = new Map();
const inclusive = new Map();
for (const [id, us] of w) {
  const i = info.get(id);
  if (i.label === "(idle)") { idle += us; continue; }
  total += us;
  const c = catOf(id);
  cats.set(c, (cats.get(c) ?? 0) + us);
  const o = ownerOf(id); owners.set(o, (owners.get(o) ?? 0) + us);
  if (c === CORE) { let f = null; for (let cur = id; cur !== undefined && !f; cur = parent.get(cur)) f = coreFile(cur); f = f ?? "native"; coreFiles.set(f, (coreFiles.get(f) ?? 0) + us); }
  const key = i.label + (i.cat ? "" : "  <" + c + ">");
  self.set(key, (self.get(key) ?? 0) + us);
  const st = stackOf(id);
  const f = st.join(";");
  folded.set(f, (folded.get(f) ?? 0) + us);
  for (const lab of new Set(st)) inclusive.set(lab, (inclusive.get(lab) ?? 0) + us);
}
const ms = (us) => (us / 1000).toFixed(1);
const pct = (us) => ((100 * us) / total).toFixed(1) + "%";
let rep = `# ${title}\nCPU (non-idle) ${ms(total)} ms, idle ${ms(idle)} ms, samples ${p.samples.length}\n\n## By category (self time)\n`;
for (const [c, us] of [...cats].sort((a, b) => b[1] - a[1])) rep += `${pct(us).padStart(6)} ${ms(us).padStart(8)} ms  ${c}\n`;
rep += `\n## By owner (Node core and native time charged to the nearest calling category)\n`;
for (const [c, us] of [...owners].sort((a, b) => b[1] - a[1])) rep += `${pct(us).padStart(6)} ${ms(us).padStart(8)} ms  ${c}\n`;
rep += `\n## Node core self time by module\n`;
for (const [c, us] of [...coreFiles].sort((a, b) => b[1] - a[1]).slice(0, 15)) rep += `${pct(us).padStart(6)} ${ms(us).padStart(8)} ms  ${c}\n`;
rep += `\n## Top 40 self\n`;
for (const [k, us] of [...self].sort((a, b) => b[1] - a[1]).slice(0, 40)) rep += `${pct(us).padStart(6)} ${ms(us).padStart(8)} ms  ${k}\n`;
rep += `\n## Top 60 total (inclusive), our code and named frames\n`;
for (const [k, us] of [...inclusive].sort((a, b) => b[1] - a[1]).filter(([k]) => !k.startsWith("(")).slice(0, 60)) rep += `${pct(us).padStart(6)} ${ms(us).padStart(8)} ms  ${k}\n`;
rep += `\n## Our code (src/, app/) total\n`;
for (const [k, us] of [...inclusive].sort((a, b) => b[1] - a[1]).filter(([k]) => / (src|app)\//.test(k)).slice(0, 40)) rep += `${pct(us).padStart(6)} ${ms(us).padStart(8)} ms  ${k}\n`;
writeFileSync(outPrefix + ".txt", rep);
writeFileSync(outPrefix + ".folded", [...folded].map(([k, v]) => `${k} ${Math.round(v)}`).join("\n") + "\n");
writeFileSync(outPrefix + ".categories.json", JSON.stringify({ totalUs: total, idleUs: idle, categories: Object.fromEntries(cats), owners: Object.fromEntries(owners), coreFiles: Object.fromEntries(coreFiles) }, null, 1));

// SVG flame graph (root at the bottom), widths by CPU time, frames narrower than 0.1% merged away.
const tree = { name: "all", v: 0, kids: new Map() };
for (const [k, v] of folded) {
  let t = tree; t.v += v;
  for (const fr of k.split(";")) {
    if (!t.kids.has(fr)) t.kids.set(fr, { name: fr, v: 0, kids: new Map() });
    t = t.kids.get(fr); t.v += v;
  }
}
const W = 1600, H = 17, minW = Number(process.env.MINW ?? 0.4);
let depthMax = 0;
const rects = [];
(function walk(t, x, d) {
  depthMax = Math.max(depthMax, d);
  const wpx = (t.v / tree.v) * (W - 20);
  if (wpx < minW) return;
  rects.push({ x, d, wpx, name: t.name, v: t.v });
  let cx = x;
  for (const k of [...t.kids.values()].sort((a, b) => a.name.localeCompare(b.name))) { walk(k, cx, d + 1); cx += (k.v / tree.v) * (W - 20); }
})(tree, 10, 0);
const hgt = (depthMax + 2) * H + 40;
const esc = (s) => s.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
const color = (n) => {
  if (/ (src|app)\//.test(n)) return "#5b9bd5";
  if (n.includes("app-page")) return "#e8a33d";
  if (n.startsWith("(garbage")) return "#999";
  if (n.includes("node:") || n.includes("(native)")) return "#9bbb59";
  if (n.includes("@redis") || n.includes("cache-handler")) return "#c0504d";
  if (n.includes("next/")) return "#f2c14e";
  return "#d9a88f";
};
let svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${W}" height="${hgt}" font-family="monospace" font-size="11"><rect width="100%" height="100%" fill="#fff"/><text x="10" y="18" font-size="14">${esc(title)}: ${ms(tree.v)} ms CPU (blue: our code, orange: Next/React app-page runtime, yellow: Next server, green: Node core/native, red: ISR cache handler/Redis, grey: GC)</text>`;
for (const r of rects) {
  const y = hgt - (r.d + 1) * H - 10;
  const label = r.wpx > 40 ? esc(r.name.slice(0, Math.floor(r.wpx / 6.6))) : "";
  svg += `<g><title>${esc(r.name)} — ${ms(r.v)} ms (${pct(r.v)})</title><rect x="${r.x.toFixed(1)}" y="${y}" width="${r.wpx.toFixed(1)}" height="${H - 1}" fill="${r.d === 0 ? "#ddd" : color(r.name)}"/><text x="${(r.x + 2).toFixed(1)}" y="${y + 12}">${label}</text></g>`;
}
svg += "</svg>";
writeFileSync(outPrefix + ".svg", svg);
console.log(rep.split("\n## Top 40")[0]);
