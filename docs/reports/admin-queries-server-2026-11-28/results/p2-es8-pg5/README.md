# P2 na ES 8 GiB / PG 5 GiB / 8 vCPU (stos `perf-server`, 2026-11-29 15:05–15:38)

- Kod gałęzi 7513c465. Zapytania panelu do PostgreSQL są takie jak w 6ca4880d.
- Zasoby: `../resources-es8-pg5/override.yml`.
- Narzędzie: `scripts/p2-http.py run`, te same przypadki co w `../cases.json`.
- Szum poza stosem (`noise.txt`): mediana 14%, p90 107%, maks. 195% jednego rdzenia.
- `results-noisy-run.json` to wcześniejszy przebieg 13:49–14:22. W tym czasie kontener testów innej sesji zajmował do
  17 rdzeni. Przebieg jest tylko do porównania, bez wniosków.

`p2-compare.txt`: maks. czas przypadku teraz wobec P2 przy PG 2 GiB (`../results.json`, `../p2-summary.txt`).

| Grupa | Pomiary | Powyżej 2000 ms albo nie 200 | Maks. |
|---|---|---|---|
| listy | 4 | 0 | 51 ms |
| kategorie | 22 | 0 | 758 ms |
| fraza | 66 | 4 | 13 574 ms |
| kombinacje | 43 | 15 | 78 063 ms (500, `max_execution_time` 30 s PHP) |
| zamówienia | 42 | 2 | 5 939 ms (fragment z samą interpunkcją) |
| klienci | 26 | 0 | 657 ms |
| inne | 12 | 0 | 126 ms |
| razem | 215 | 21 | – |

Przy PG 2 GiB takich pomiarów było 32 ze 187.

## Wnioski

- Więcej pamięci PostgreSQL skraca czasy, ale nie usuwa przekroczeń W7.
  - Zostają przypadki z frazą: sama fraza i fraza z kategorią, działem albo bez zdjęć.
  - Zostają też dział ze szkicami i fragmenty numeru albo e-maila zamówienia z samą interpunkcją.
- Najwięcej czasu zajmują zapytania z `name ILIKE` (`pgss-top-time.csv`). Jedno wykonanie z warunkiem bez zdjęć czyta
  średnio 2,2 GB.
- Produkty z frazą i filtrami mieszczą się w ES w 86 ms przy n-gramach (`../d15/README.md`).
- Zamówienia i klienci zostają w PostgreSQL (PERF-7-5).
