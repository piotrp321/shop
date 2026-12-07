// tags.mjs <total> (run inside a store replica): POST /api/revalidate to this replica with <total> distinct random product-<uuid>
// tags, 100 per request, 8 requests at a time; every 100 000 tags prints the RSS and heap of the server from its port 9464.
// The secret is read from the environment of the container and never printed.
import { randomUUID } from 'node:crypto';
const total = Number(process.argv[2] || 1000000);
const secret = process.env.STORE_REVALIDATE_SECRET;
const metrics = async () => {
  const t = await (await fetch('http://127.0.0.1:9464/metrics')).text();
  const g = (n) => Math.round(Number(t.match(new RegExp(`^${n} (\\S+)`, 'm'))[1]) / 2 ** 20);
  return `rss ${g('process_resident_memory_bytes')} MiB heap used ${g('nodejs_heap_used_bytes')} total ${g('nodejs_heap_total_bytes')} MiB`;
};
const one = async () => {
  const tags = Array.from({ length: 100 }, () => `product-${randomUUID()}`);
  const r = await fetch('http://127.0.0.1:3000/api/revalidate', {
    method: 'POST', headers: { authorization: `Bearer ${secret}`, 'content-type': 'application/json' }, body: JSON.stringify({ tags }),
  });
  if (r.status !== 200) throw new Error(`status ${r.status}`);
};
console.log(`0 tags: ${await metrics()}`);
const t0 = Date.now();
for (let sent = 0; sent < total; ) {
  await Promise.all(Array.from({ length: 8 }, one));
  sent += 800;
  if (sent % 100000 === 0) console.log(`${sent} tags (${((Date.now() - t0) / 1000).toFixed(0)} s): ${await metrics()}`);
}
await new Promise((r) => setTimeout(r, 15000));
console.log(`15 s after: ${await metrics()}`);
