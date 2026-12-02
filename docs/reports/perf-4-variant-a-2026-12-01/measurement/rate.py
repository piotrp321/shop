"""Half of 70 % of the median A throughput of P1 (a) at N=32 for one kind, in requests per second. rate.py <pa.txt> <kind>"""
import re, statistics, sys

rates = [float(m.group(1)) for line in open(sys.argv[1])
         if f' p1a ' in line and f' {sys.argv[2]} a N=32 ' in line and (m := re.search(r' rps=([0-9.]+)', line))]
if not rates:
    sys.exit(f'no P1 (a) result for {sys.argv[2]}')
print(int(statistics.median(rates) * 0.7 / 2))
