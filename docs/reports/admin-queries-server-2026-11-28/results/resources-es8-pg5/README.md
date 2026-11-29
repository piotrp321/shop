# P4 przy tempie nominalnym: ES 8 GiB, PG 5 GiB, 8 vCPU (stos `perf-server`, 2026-11-29 11:21–11:52)

## Konfiguracja

Plik `override.yml`: zasoby #975 z dwiema zmianami.
- Elasticsearch: 8 GiB, sterta 2 GiB.
- PostgreSQL: 5 GiB, `shared_buffers` 1280 MB, `effective_cache_size` 3840 MB, `postgresql.conf` z #975.
- Cały stos na `cpuset 0-7`, czyli razem 8 vCPU.
- Kod 6ca4880d bez `statement_timeout` z #975.

Różnice sprzętowe wobec worf.pl:
- Rdzenie Apple M4 Max są szybsze od vCPU VPS.
- Dysk to lokalny NVMe: PostgreSQL czytał 400–640 MB/s.
- Na tej samej maszynie są inne, bezczynne stosy.
- Wyniki zależne od I/O będą na worf.pl gorsze.

## Przebieg

Narzędzie: `load/panel.sh p4`. Rozgrzewka 120 s, potem 3 przebiegi bez panelu i 3 z panelem, na przemian, po 180 s.

Sklep:
- 15 zimnych listingów/s i 5 koszyków/s;
- adresy z `baseline.py urls --seed 1130`.

Panel:
- mieszanka W7 5/s (PostgreSQL, dzisiejszy kod);
- 8 wątków najgorszych przypadków;
- cięcie mapy strony co 30 s.

Zasoby próbkuje `scripts/resources-sampler.sh`. Pełne liczby: `report.txt` i `resources-per-run.txt`.

## Wyniki

| | Bez panelu (mediana, rozrzut) | Z panelem |
|---|---|---|
| listingi p50 / p95 / p99 | 36 / 177 / 401 ms (p95 162–300) | 17,7–40,3 / 25,0–50,3 / 25,6–51,0 s |
| koszyki p50 / p95 / p99 | 24 / 45 / 77 ms | 16,6–40,0 / 24,6–50,2 / 25,6–50,9 s |
| niewysłane żądania sklepu | 0 | 292–887 listingów, 255–364 koszyków na przebieg |
| sesje PostgreSQL aktywne (średnio / maks.) | 1,2 / 3 | 18,6–19,4 / 24 |
| CPU PostgreSQL / API / ES (średnio) | 0,24–0,33 / 0,48–0,74 / 0,77–0,99 rdzenia | 2,7–3,1 / 0,84–0,89 / 0,48–0,85 rdzenia |
| odczyt PostgreSQL z dysku na przebieg | 0,24–0,26 GB | 74–115 GB |
| PSI I/O PostgreSQL (some, maks. avg10) | 0,5–1,6% | 63–69% |
| PSI CPU API (maks. avg10) | 12–36% | 43–52% |
| ES: anon / cache plików (maks.) | 2,60 / 5,06–5,37 GiB | 2,60 / 5,21–5,37 GiB |
| ES: sterta maks., GC młode na przebieg, GC starej generacji | 93–94%, 0,6–1,3 s, 0 | 91–94%, 0,9–1,0 s, 0 |
| OOM (wszystkie kontenery), PSI pamięci ES | 0, 0 | 0, 0 |

Mieszanka panelu z panelem: 25–55 błędów 5xx i 76–165 niewysłanych żądań na przebieg.

## Wnioski

- **Bez panelu sklep spełnia W1 przy tempie nominalnym** (p50 ≤ 200, p95 ≤ 500, p99 ≤ 1000 ms) bez błędów.
  - Przy ES 4 GiB ten sam ruch dawał 42% błędów i OOM.
  - Elasticsearch utrzymywał 5,1–5,4 GiB cache plików i 2,6 GiB pamięci anon, bez presji pamięci i bez starego GC.
  - Na tym stosie nie mierzyłem limitu 5 GiB z #975. Zostawia on około 2,4 GiB na cache.
- **Z panelem P4 nie jest spełnione o rzędy wielkości.**
  - Najgorsze przypadki panelu w PostgreSQL czytają 74–115 GB na przebieg (PSI I/O 63–69%) i zajmują 19–24 sesje.
  - W tym czasie wątki API czekają na bazę, więc żądania sklepu w tym samym API stoją w kolejce: p50 17–40 s i niewysłane żądania.
  - Więcej pamięci PostgreSQL tego nie rozwiązuje, bo czytane dane (`catalog_product`, 18 GB) nie mieszczą się w żadnym cache tego węzła.
