(async () => {
  const { Worker } = process.getBuiltinModule('node:worker_threads');
  const os = process.getBuiltinModule('node:os');
  const work = `
    const { parentPort, workerData } = require('node:worker_threads');
    const { createHash } = require('node:crypto');
    const obj = { id: 1, name: 'Produkt testowy zażółć gęślą jaźń', tags: Array.from({ length: 40 }, (_, i) => 'tag-' + i),
      price: { amount: 12999, currency: 'PLN' }, variants: Array.from({ length: 20 }, (_, i) => ({ sku: 'SKU-' + i, stock: i * 3, attrs: { size: 'XL', color: 'red' } })) };
    let ops = 0; const end = Date.now() + workerData.ms;
    while (Date.now() < end) {
      for (let i = 0; i < 20; i++) {
        const s = JSON.stringify(obj); const o = JSON.parse(s);
        createHash('sha256').update(s).digest('hex');
        s.replace(/a/g, 'b').split(',').length + o.tags.length;
      }
      ops += 20;
    }
    parentPort.postMessage(ops);`;
  const run = (n, ms) => Promise.all(Array.from({ length: n }, () => new Promise((res, rej) => {
    const w = new Worker(work, { eval: true, workerData: { ms } }); w.once('message', res); w.once('error', rej);
  }))).then(r => Math.round(r.reduce((a, b) => a + b, 0) / (ms / 1000)));
  const ms = 5000; const out = { node: process.version, cpus: os.cpus().length, model: os.cpus()[0]?.model, results: [] };
  await run(1, 1000);
  for (const n of [1, 1, 1, 2, 4, 8, ...(os.cpus().length >= 16 ? [12, 16] : [])]) out.results.push({ threads: n, opsPerSec: await run(n, ms) });
  return JSON.stringify(out);
})()
