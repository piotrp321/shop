"""Profiled API requests: drive.py <n> <spx 0|1>. Runs in a python container in the perf-server network; the admin refresh
token is in /w/rt.txt (never printed). Prints per scenario: count, codes, p50 ms (client side)."""
import json, os, random, sys, time, urllib.request, urllib.parse, uuid, statistics, collections
N, SPX = int(sys.argv[1]), sys.argv[2] == '1'
API = 'http://prof-api'
COOKIE = 'SPX_ENABLED=1; SPX_KEY=dev; SPX_REPORT=full; SPX_METRICS=wt,ct,io,zm' if SPX else ''
res = collections.defaultdict(list)
def call(name, method, path, body=None, headers=None, profile=True):
    h = {'Content-Type': 'application/json', 'CF-Connecting-IP': f'10.{random.randint(1,250)}.{random.randint(1,250)}.{random.randint(1,250)}'}
    if profile and COOKIE: h['Cookie'] = COOKIE
    h.update(headers or {})
    r = urllib.request.Request(API + path, data=json.dumps(body).encode() if body is not None else None, method=method, headers=h)
    t = time.perf_counter()
    try:
        with urllib.request.urlopen(r, timeout=30) as f: code, data = f.status, f.read()
    except urllib.error.HTTPError as e: code, data = e.code, e.read()
    if name: res[name].append((code, (time.perf_counter() - t) * 1000))
    try: return code, json.loads(data) if data else None
    except ValueError: return code, None
def token():
    rt = open('/w/rt.txt').read().strip()
    d = urllib.parse.urlencode({'grant_type': 'refresh_token', 'client_id': 'admin', 'refresh_token': rt}).encode()
    with urllib.request.urlopen('http://keycloak:8080/realms/backoffice/protocol/openid-connect/token', d) as f:
        return json.loads(f.read())['access_token']
_, cats = call(None, 'GET', '/api/v1/categories', profile=False)
paths = []
def walk(n):
    for c in n if isinstance(n, list) else n.get('items', n.get('children', [])):
        p = c.get('id')
        if p: paths.append(p)
        walk(c.get('children', []))
walk(cats)
_, lst = call(None, 'GET', '/api/v1/products?perPage=48', profile=False)
items = lst.get('items', lst) if isinstance(lst, dict) else lst
slugs = [p['slug'] for p in items if 'slug' in p]
variants = []
for s in slugs[:20]:
    _, p = call(None, 'GET', f'/api/v1/products/{s}', profile=False)
    for v in (p or {}).get('variants', [])[:2]:
        _, sc = call(None, 'POST', '/api/v1/guest-carts', {}, profile=False)
        if call(None, 'POST', f"/api/v1/guest-carts/{sc['id']}/items", {'variantId': v['variantId'], 'quantity': 1}, profile=False)[0] < 300:
            variants.append(v['variantId'])
print('data', len(paths), len(slugs), len(variants), file=sys.stderr)
tok = token(); adm = {'Authorization': 'Bearer ' + tok}
for i in range(N):
    call('listing', 'GET', '/api/v1/products?category=' + urllib.parse.quote(random.choice(paths)) + '&perPage=24')
    call('product', 'GET', '/api/v1/products/' + random.choice(slugs))
    _, cart = call('cart_create', 'POST', '/api/v1/guest-carts', {})
    cid = cart['id']
    call('cart_add', 'POST', f'/api/v1/guest-carts/{cid}/items', {'variantId': random.choice(variants), 'quantity': 1})
    _, c = call('cart_read', 'GET', f'/api/v1/guest-carts/{cid}')
    lines = [{'variantId': l['variantId'], 'quantity': l['quantity']} for l in c.get('lines', [])]
    opt = (c.get('delivery') or {}).get('options', [{}])[0]
    k = uuid.uuid4().hex
    call('order', 'POST', '/api/v1/orders', {'cartId': cid, 'email': f'prof-{k}@example.com', 'fullName': 'Jan Kowalski', 'phone': '600100200',
         'street': 'Długa 5/3', 'postalCode': '00-950', 'city': 'Warszawa', 'deliveryMethodId': opt.get('methodId'),
         'expectedLines': lines, 'expectedTotalGross': opt.get('totalGross')}, {'Idempotency-Key': k})
    call('admin_orders', 'GET', '/api/v1/admin/orders?perPage=25', headers=adm)
    call('admin_products', 'GET', '/api/v1/admin/products?perPage=25', headers=adm)
for k, v in res.items():
    print(f"{k:15} n={len(v)} codes={dict(collections.Counter(c for c, _ in v))} p50={statistics.median(t for _, t in v):.1f}ms")
