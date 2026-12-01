"""Self wall and CPU time per request by category, from SPX full reports. buckets.py <groups.json>"""
import gzip, json, sys, collections, re
B = [('pg_connect', r'PgSQL\\Driver::doConnect'), ('sql', r'^Doctrine\\DBAL\\Driver\\PDO\\(Statement|Connection)::'),
     ('elasticsearch', r'HttpClient|Elastic\\'), ('redis', r'Redis|Lock\\Store'), ('orm', r'^Doctrine\\(ORM|Persistence|Common|DBAL)'),
     ('autoload', r'Composer\\Autoload|ClassLoader'), ('kernel_di_routing_events', r'Container|DependencyInjection|HttpKernel|EventDispatcher|Routing|Symfony\\Component\\Config|Runtime'),
     ('serialization_validation', r'Serializer|Validator|PropertyAccess|PropertyInfo|OpenApi|json'), ('jwt_security', r'Jose|Security|Brick'),
     ('logging_sentry', r'Monolog|Sentry'), ('app', r'^App\\'), ('symfony_other', r'^Symfony\\'), ('other', r'')]
groups = json.load(open(sys.argv[1]))
print(f"{'scenario':15} {'wall':>6} {'cpu':>6} " + ' '.join(f'{b[:10]:>10}' for b, _ in B))
for k, files in groups.items():
    if k == 'other': continue
    w = collections.Counter(); tw = tc = 0
    for f in files:
        lines = gzip.open(f, 'rt', errors='replace').read().split('\n'); i = lines.index('[functions]'); fn = lines[i+1:]
        st = []
        for l in lines[1:i]:
            if not l: continue
            p = l.split(); idx, s, wt, ct = int(p[0]), p[1] == '1', int(p[2]), int(p[3])
            if s: st.append([idx, wt, ct, 0]); continue
            k0, w0, c0, ch = st.pop(); d = wt - w0
            if st: st[-1][3] += d
            else: tw += d; tc += ct - c0
            name = fn[k0]
            for b, rx in B:
                if re.search(rx, name): w[b] += d - ch; break
    n = len(files)
    print(f"{k:15} {tw/n/1e6:6.1f} {tc/n/1e6:6.1f} " + ' '.join(f'{w[b]/n/1e6:10.2f}' for b, _ in B))
