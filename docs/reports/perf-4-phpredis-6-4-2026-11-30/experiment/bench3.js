import http from 'k6/http';
import { check } from 'k6';
export const options = { vus: Number(__ENV.VUS || 32), duration: __ENV.DUR || '60s' };
export default function () { const r = http.get(`http://${__ENV.HOST}/r3.php?${__ENV.Q}`); check(r, { ok: (x) => x.status === 200, closed: (x) => x.body === 'ok\n' }); }
