"""W13 stock check between two b/w13.sh snapshots (variant, physical, reserved, active reservations). stock.py <before> <after>"""
import sys


def read(path):
    return {r[0]: tuple(map(int, r[1:])) for r in (line.split('\t') for line in open(path).read().split('\n') if line)}


b, a = read(sys.argv[1]), read(sys.argv[2])
drift = sum(1 for k in a if k in b and (a[k][1] - a[k][2]) != (b[k][1] - b[k][2]))
bad = sum(1 for k in a if not 0 <= a[k][1] <= a[k][0])
print(f"variants={len(a)} reserved_minus_active_changed={drift} bounds_violated={bad} reserved_delta={sum(a[k][1] - b[k][1] for k in a if k in b)}")
