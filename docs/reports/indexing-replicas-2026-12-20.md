# Repliki `worker-indexing`: 4, 6, 8, 12 na serwerze demo (2026-12-20)

Pomiar na worf.pl (`87.76.193.67`, pula 8 vCPU współdzielona przez wszystkie usługi, 32 GB RAM, NVMe), Elasticsearch 9.6.0,
profil danych `server` (10 mln produktów, baza 129 GB), wersja `main` `ee342fb1f` (po PR #1536, #1539, #1544). Okno
10:28–12:46 (czas polski), sklep zamknięty, ruch demo wyłączony, konta testowe włączone tylko na okno. Po oknie: 2 repliki
(chart), sklep otwarty, ruch demo wznowiony, nazwa działu i promocja przywrócone.

## Metoda

Tak jak w `es-tuning-2026-12-19.md` (etap 3 cd. i 9), ale z przeplotem, żeby nie powtarzać sprzątania:

- Promocja 10% na kategorii „Sporty wodne” (1 054 522 produktów): przy 4 i 8 replikach założenie, przy 6 i 12 zakończenie
  (ta sama praca przepisu na tych samych produktach, wynik nie jest więc idealnie porównywalny: wcześniej zakończenie trwało
  o ok. 11% dłużej niż założenie).
- Zmiana nazwy działu „Turystyka” (2 026 407 produktów, ok. 20% katalogu): przy 4 i 8 replikach dopisanie sufiksu, przy 6 i 12
  jego usunięcie.
- W trakcie każdej pracy 2 przebiegi `single` (`make -C infra/k8s measure`, zimne chybienia Varnisha), pierwszy zaczyna się
  od startu pracy; przy krótkich promocjach (8 i 12 replik) drugi przebieg częściowo wypada po jej końcu. Baseline: 1 przebieg
  `single` na 2 replikach bez pracy.
- Czas pracy: od żądania do końca kolejki `indexing` (promocja: 6 pustych próbek co 10 s, więc czas jest zawyżony o ok. 1 min)
  albo do końca przebiegu `catalog_category_reindex` (zmiana nazwy). Po jednym przebiegu na konfigurację.
- CPU, iowait i `steal`: `vmstat` węzła co 15 s. Odczyty PostgreSQL i pamięć: `pg_stat_database` oraz `MemAvailable`
  węzła, zbierane od kroku 8 replik (promocja 8 replik bez nich).

## Wyniki

| Repliki | Promocja 1 mln (D1, cel 15 min) | Zmiana nazwy 20% (W18, cel 30 min) |
|---|---|---|
| 4 | 14,8 min (założenie) | 21,3 min |
| 6 | 13,4 min (zakończenie) | 19,2 min |
| 8 | 11,4 min (założenie) | 13,9 min |
| 12 | 10,7 min (zakończenie) | 12,0 min |

Odczyty w trakcie pracy (zimne chybienia; średnia z 4 przebiegów `single` p50 / p95 / p99 w ms; W1: 200 / 500 / 1000):

| Repliki | sklep, wszystkie strony | sklep `home_deep` | API, wszystkie | API `home_deep` |
|---|---|---|---|---|
| baseline (2, bez pracy) | 102 / 293 / 373 | 130 / 354 / 657 | 14 / 204 / 262 | 203 / 301 / 357 |
| 4 | 133 / 351 / 528 | 237 / 503 / 789 | 25 / 255 / 318 | 258 / 350 / 380 |
| 6 | 166 / 420 / 560 | 333 / 553 / 903 | 31 / 273 / 343 | 272 / 360 / 381 |
| 8 | 191 / 490 / 628 | 373 / 590 / 928 | 37 / 310 / 402 | 308 / 426 / 468 |
| 12 | 256 / 634 / 827 | 515 / 944 / 1368 | 54 / 372 / 496 | 365 / 529 / 626 |

Węzeł (`vmstat`, średnie z fazy; procent czasu 8 vCPU):

| Faza | użytkownik+system | bezczynne | iowait | `steal` | odczyt z dysku |
|---|---|---|---|---|---|
| bez pracy | 23 | 75 | 1,8 | 0,7 | 13 MB/s |
| 4, promocja / nazwa | 39 / 41 | 40 / 38 | 19 / 20 | 2,0 / 1,3 | 145 / 169 MB/s |
| 6, promocja / nazwa | 48 / 48 | 29 / 25 | 21 / 25 | 2,0 / 2,4 | 179 / 196 MB/s |
| 8, promocja / nazwa | 52 / 60 | 24 / 17 | 22 / 21 | 3,0 / 2,3 | 195 / 267 MB/s |
| 12, promocja / nazwa | 64 / 72 | 16 / 11 | 14 / 12 | 6,1 / 4,6 | 244 / 309 MB/s |

PostgreSQL (od kroku 8 replik): trafienia bufora 81–82%, ok. 30–37 tys. bloków/s z dysku lub cache systemu plików, pod
PostgreSQL przy limicie pamięci: cgroup `memory.current` 9,4 GiB z limitu 10 GiB (8,9 GiB to cache plików, `memory.events max` 202 952
zdarzeń), a `kubectl top` pokazuje tylko ok. 1,6 GiB, bo pomija nieaktywny cache. `MemAvailable` węzła 18–19 GB przez cały czas.

## Wnioski

- Czas pracy maleje z liczbą replik podliniowo: z 4 na 12 replik promocja jest szybsza o 28%, zmiana nazwy o 44%. D1 mieści się
  już przy 4 replikach (14,8 min, tuż pod limitem), W18 przy 4 (21,3 min, zapas, wcześniej 26,3 min).
- Odczyty w trakcie pracy pogarszają się z liczbą replik. W1 dla wszystkich rodzajów stron trzyma przy 4, 6 i 8 replikach
  (przy 8 p95 sklepu 490 ms, tuż pod limitem), a przy 12 jest przekroczony (sklep p50 256, p95 634 ms). `home_deep` ma p50 powyżej
  200 ms już przy 4 replikach (API 258 ms; sam baseline ma tam 203 ms).
- Zasób ograniczający: do ok. 6 replik odczyt z dysku (iowait 19–25% wobec limitu W15 5%, odczyt z dysku rośnie z 13 do ok.
  190 MB/s), a od 8 i 12 także procesor puli 8 vCPU (bezczynne 24→11%, `steal` do 6%; pula jest współdzielona przez wszystkie
  usługi). Powyżej 8 replik procesor się kończy, więc zysk czasu jest mały, a odczyty sklepu rosną.
- Cache plików PostgreSQL jest ograniczony limitem poda (10 GiB) przy bazie 129 GB, a węzeł ma wolne 18 GB. To hipoteza
  kierunku dla etapu 2 programu PERF („Pamięć”), nie zmierzona poprawka: nie sprawdzono, ile zyskałby podniesiony limit.
- Rekomendacja: **4 repliki** w zwykłej pracy (najmniejsza liczba spełniająca D1 i W18; odczyty najbliżej baseline). Przy
  6 repliki dają ok. 10% krótszą pracę przy gorszych odczytach; 8 i 12 nie opłacają się. Zmiany chartu nie wykonano, decyzja
  należy do właściciela.

## Ograniczenia

- Po jednym przebiegu na konfigurację (bez powtórzenia 4 replik), promocja na przemian jako założenie i zakończenie.
- Czas liczony z kolejki (promocja) jest zawyżony o ok. 1 min.
- Pomiar w niedzielę przed południem; `steal` 0,7–6,1%, więc wyniki są porównawcze między konfiguracjami z tego okna, nie
  z nocnym baseline raportu strojenia.
- Odczyty PostgreSQL i pamięć zebrane dopiero od kroku 8 replik (promocja 8 replik bez nich).
