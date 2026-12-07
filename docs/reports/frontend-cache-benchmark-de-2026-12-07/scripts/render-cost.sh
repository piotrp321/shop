#!/bin/sh
# render-cost.sh <out>: on an idle store, the CPU of the store container (cgroup usage_usec) per request in sequential bursts of N
# URLs (default 20) not visited before, directly to store:3000 from the Varnish container (one shell loop of curl per burst):
#   product pages (SEED picks them from the pool): HTML first visit, the same again, RSC navigations to other fresh products, the
#   same again, RSC navigations to the products of the HTML bursts; category listings (a leaf category of the pool and page 2..30):
#   HTML first, again, RSC of other fresh listings.
# Per burst: ms of CPU per request during the burst (fg) and in the 3 s after it (bg, the work in the background), ms of wall time
# per request, the mean size of the answers, the status and x-nextjs-cache counts.
out=$1; N=${N:-20}
wt=/Users/pp/Development/claude/shop/.claude/worktrees/perf-server
cd "$wt" || exit 1
sid=$(docker compose ps -q store)
cpu() { docker exec "$sid" awk '/^usage_usec/{print $2}' /sys/fs/cgroup/cpu.stat; }
now() { python3 -I -c 'import time; print(time.time())'; }
tree=$(python3 -I -c "import json,urllib.parse; print(urllib.parse.quote(json.dumps(['',{'children':['__PAGE__',{}]},None,None,16],separators=(',',':')), safe=\"-_.!~*'()\"))")
rscp=$(python3 -I -c "import hashlib,base64,sys; print(base64.urlsafe_b64encode(hashlib.sha256(('0,0,'+sys.argv[1]+',0').encode()).digest()[:12]).decode().rstrip('='))" "$tree")
lists=$(python3 -I -c "
import json,random
d=json.load(open('/Users/pp/shop-load/cache-abc/pool/pool.json')); random.seed(int('${SEED:-11}')); n=$N
s=random.sample(d['slugs'], 2*n)
print(' '.join('/p/'+x for x in s[:n])); print(' '.join('/p/'+x for x in s[n:]))
leaves=sorted({c for f in d['categoryFacets'] for c in f.get('categories',[])} or {f['path'] for f in d['categoryFacets']})
c=set()
while len(c)<2*n: c.add('/c/%s?page=%d' % (random.choice(leaves), random.randint(2,30)))
c=sorted(c); random.shuffle(c)
print(' '.join(c[:n])); print(' '.join(c[n:]))")
p_html=$(echo "$lists" | sed -n 1p); p_rsc=$(echo "$lists" | sed -n 2p); c_html=$(echo "$lists" | sed -n 3p); c_rsc=$(echo "$lists" | sed -n 4p)
burst() { # <html|rsc> <label> <paths>
  urls=""; for s in $3; do if [ "$1" = rsc ]; then case $s in *\?*) urls="$urls 'http://store:3000$s&_rsc=$rscp'" ;; *) urls="$urls 'http://store:3000$s?_rsc=$rscp'" ;; esac; else urls="$urls 'http://store:3000$s'"; fi; done
  h=""; [ "$1" = rsc ] && h="-H 'RSC: 1' -H 'Next-Router-State-Tree: $tree'"
  c0=$(cpu); t0=$(now)
  res=$(docker compose exec -T varnish sh -c "for u in $urls; do curl -s -o /dev/null $h -w '%{size_download} ' -D /tmp/rch \"\$u\"; grep -i -E '^HTTP|x-nextjs-cache' /tmp/rch | tr -d '\r' | awk '{print \$2}' | tr '\n' ' '; echo; done")
  t1=$(now); c1=$(cpu); sleep 3; c2=$(cpu)
  size=$(echo "$res" | awk '{s+=$1; n++} END{printf "%.0f", s/n/1024}')
  echo "$2 fg $(( (c1 - c0) / 1000 / N )) bg $(( (c2 - c1) / 1000 / N )) ms_cpu/req  $(python3 -I -c "print(round(($t1-$t0)*1000/$N))") ms_wall/req  ${size} KiB  $(echo "$res" | cut -d' ' -f2- | sort | uniq -c | tr '\n' ';' | tr -s ' ')" | tee -a "$out"
}
c0=$(cpu); sleep 5; c1=$(cpu); echo "idle 5 s: $(( (c1 - c0) / 1000 )) ms, N=$N SEED=${SEED:-11}" | tee "$out"
burst html product-html-first "$p_html"; burst html product-html-second "$p_html"
burst rsc product-rsc-first "$p_rsc"; burst rsc product-rsc-second "$p_rsc"; burst rsc product-rsc-after-html "$p_html"
burst html category-html-first "$c_html"; burst html category-html-second "$c_html"
burst rsc category-rsc-first "$c_rsc"; burst rsc category-rsc-second "$c_rsc"
