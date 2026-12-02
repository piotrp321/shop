"""Folded stacks -> static SVG flame graph (hover shows name and share). flame.py <in.folded> <out.svg> <title>"""
import sys, html, zlib
src, dst, title = sys.argv[1:4]
root = {}; tot = 0
for l in open(src):
    st, v = l.rsplit(' ', 1); v = int(v); tot += v; node = root
    for f in st.split(';'):
        node = node.setdefault(f, [0, {}]); node[0] += v; node = node[1]
W, H, PX = 1200, 16, 1200 / max(tot, 1); rects = []; depth = [0]
def walk(ch, x, d):
    depth[0] = max(depth[0], d)
    for name, (v, sub) in sorted(ch.items()):
        w = v * PX
        if w >= 0.3: rects.append((x, d, w, name, v))
        walk(sub, x, d + 1); x += w
walk(root, 0, 0)
Ht = (depth[0] + 3) * H
o = [f'<svg xmlns="http://www.w3.org/2000/svg" width="{W}" height="{Ht}" font-family="monospace" font-size="11">',
     f'<rect width="100%" height="100%" fill="#fff"/><text x="4" y="13">{html.escape(title)}</text>']
for x, d, w, name, v in rects:
    y = Ht - (d + 1) * H; h = zlib.crc32(name.encode()) 
    c = f'hsl({20 + h % 40},{70 + h % 25}%,{55 + h % 15}%)'
    lab = html.escape(name[: int(w / 7)]) if w > 21 else ''
    o.append(f'<g><title>{html.escape(name)} ({100*v/tot:.1f}%)</title><rect x="{x:.1f}" y="{y}" width="{w:.1f}" height="{H-1}" fill="{c}"/><text x="{x+2:.1f}" y="{y+11}">{lab}</text></g>')
o.append('</svg>'); open(dst, 'w').write('\n'.join(o))
