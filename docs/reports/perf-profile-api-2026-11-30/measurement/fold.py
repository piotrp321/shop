"""SPX full reports (*.txt.gz) -> folded stacks of self wall time (us) and a top table. fold.py <out_prefix> <files...>"""
import gzip, sys, collections
out, files = sys.argv[1], sys.argv[2:]
folded = collections.Counter(); selft = collections.Counter(); inclt = collections.Counter(); total = 0
for f in files:
    lines = gzip.open(f, 'rt', errors='replace').read().split('\n')
    i = lines.index('[functions]'); ev = lines[1:i]; fn = lines[i+1:]
    stack = []  # [fn, start_wt, child_wt]
    for l in ev:
        if not l: continue
        p = l.split(); k, s, wt = int(p[0]), p[1] == '1', int(p[2])
        if s: stack.append([k, wt, 0]); continue
        k0, st, ch = stack.pop(); d = wt - st; self_ = d - ch
        if stack: stack[-1][2] += d
        else: total += d
        names = [fn[x[0]] for x in stack] + [fn[k0]]
        folded[';'.join(n.replace(';', ':') for n in names)] += self_
        selft[fn[k0]] += self_
        if fn[k0] not in [fn[x[0]] for x in stack]: inclt[fn[k0]] += d
n = len(files)
with open(out + '.folded', 'w') as o:
    for k, v in folded.items():
        if v > 0: o.write(f'{k} {v // 1000}\n')
with open(out + '.top.txt', 'w') as o:
    o.write(f'requests={n} wall_per_request_ms={total/n/1e6:.2f}\n# self ms/request, % of wall\n')
    for k, v in selft.most_common(25): o.write(f'{v/n/1e6:8.3f} {100*v/total:5.1f}% {k}\n')
    o.write('# inclusive ms/request (selected)\n')
    for k, v in inclt.most_common(60): o.write(f'{v/n/1e6:8.3f} {100*v/total:5.1f}% {k}\n')
