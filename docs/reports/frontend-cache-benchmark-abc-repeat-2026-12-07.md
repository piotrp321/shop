# Powtórzenia benchmarku A/B/C (2026-12-07)

> Surowe dane i skrypty pomiaru, których nic poza raportem nie cytuje, usunięto z repozytorium 2026-12-22; są w historii
> gita (commit `67f69761a`).

Dwa dodatkowe przebiegi wariantów A, B i C z raportu
[frontend-cache-benchmark-2026-12-07](frontend-cache-benchmark-2026-12-07.md) (przebieg 1) przed wyborem architektury.
Bez zmian w wariantach, bez optymalizacji między przebiegami, bez wdrażania na worf.pl. Poprzednie raporty są
niezmienione.

**Najważniejsze zastrzeżenie: przebiegi 2 i 3 nie odbyły się w warunkach przebiegu 1.** Między 10:42 a 12:58 (czas
polski) w budynku nie było prądu, a host to laptop (`pmset -g log`):

| okres | zasilanie hosta | przebiegi |
|---|---|---|
| przebieg 1 (6–7 grudnia, noc) | zasilacz, bateria 100% | A, B, C przebiegu 1 |
| 10:42–11:36 | bateria, 100% → 8% | R2 B (10:47–11:11), R2 C (11:11–11:35) |
| 11:36–12:58 | brak (uśpienie przy 8%) | R2 A przerwany w trakcie `make up`, odrzucony |
| od 12:58 | zasilacz z baterią 5–30%, przełączenia na baterię 13:45–13:50 (19% → 12%) | R2 A od nowa (13:08), R3 C (13:31), R3 A (13:55), R3 B (14:19), powtórka inval A (14:42) |

Po przerwie wszystkie warianty wypadają gorzej niż przed nią. CPU sklepu na odsłonę w B i C rośnie o ok. 20%,
a maksymalna przepustowość każdego wariantu kończy na 29,8 it/s (przed przerwą 39,8–49,8). Wskazuje to na
ograniczoną wydajność hosta przy rozładowanej baterii, a nie na różnicę między wariantami. Różnice **między
przebiegami** w CPU, opóźnieniach, przepustowości i świeżości nie są więc rozrzutem pomiaru i nie nadają się do oceny
powtarzalności. Na stałe warunki odporne są tylko hit ratio (Varnish, ISR) i pamięć cache.

| | |
|---|---|
| Commity | A `8c2aa218`; B i C `f53ffad7`; B z `STORE_ISR_CACHE=off`, `VARNISH_SIZE=512M`, zatrzymanym `redis-cache` (jak w przebiegu 1) |
| Skrypty k6 | przebiegi 2 i 3: `load/` z `fad9fa70`, z nagłówkiem `Next-Router-State-Tree` z maską `16`. **Przebieg 1 miał stary nagłówek (`true`).** Trasy A/B/C są statyczne i Next tego nagłówka w nich nie czyta, więc przebiegi są porównywalne, ale to różnica w narzędziu |
| Procedura na wariant | `docker compose down` bez wolumenów, `STORE_MODE=production make up`, ≥ 90 s przerwy i pusta kolejka `scheduled`, `warmup.js` 10 it/s 120 s, `steady` (zimny) i `steady-2` (rozgrzany) 25 it/s RSC 0.6 300 s, rampa `saturate.js`, unieważnianie: `steady` 25 it/s 300 s z `writes.sh` 40 zapisów/s od 60 do 240 s |
| Kolejność | przebieg 1: A, B, C; przebieg 2: B, C, A; przebieg 3: C, A, B |
| Dane, pula, maszyna | jak w przebiegu 1: stos `perf-server` (10 mln produktów), pula 1 mln stron, `LOAD_SEED=1`, i9-9880H, VM 16 CPU / 31 GiB, bez limitów CPU |
| Nowe w przebiegach 2 i 3 | `varnishncsa` po stronie klienta: hit ratio Varnisha osobno dla HTML i API (w przebiegu 1 tylko łączne) |
| Materiał | [`frontend-cache-benchmark-abc-repeat-2026-12-07/`](frontend-cache-benchmark-abc-repeat-2026-12-07/): `results/` (podsumowania przebiegów, `aggregate.md`), `scripts/` |

Wszystkie przebiegi są porównawcze (k6 na tej samej maszynie co stos).

## Wnioski

1. **Pomiar jest nierozstrzygający dla CPU, opóźnień, przepustowości i świeżości.** Przebiegi 2 i 3 szły na hoście
   z innym zasilaniem niż przebieg 1, a ich rozrzut (np. przepustowość 29,8–49,8 it/s, p95 na kroku 40 it/s
   0,3–3,6 s) odzwierciedla zasilanie, nie warianty. Rekomendacja: powtórzyć przebiegi 2 i 3 przy stałym zasilaniu
   i naładowanej baterii (ok. 2,5 h).
2. **W obrębie jednego przebiegu kolejność wariantów się nie odwraca.** W każdym przebiegu B i C zużywają mniej
   CPU sklepu na odsłonę niż A i mają niższe p95 HTML i RSC (rozgrzany): przebieg 1 A 40,7, B 33,9, C 33,1 ms;
   przebieg 3, cały po przerwie, A 46,6, B 41,9, C 39,6 ms. W przebiegu 2 A był mierzony już po przerwie, a B i C
   na baterii, więc tego przebiegu wprost nie porównujemy.
3. **Hit ratio jest powtarzalne** (rozrzut 0–2 p.p. dla Varnisha, ISR 44–51%). Varnish oddaje z cache ok. 63–71%
   odsłon HTML w B i C (przebiegi 2 i 3) i ok. 82–86% żądań API we wszystkich wariantach.
4. **Pamięć cache jest powtarzalna:** `redis-cache` 268–270 MiB w A i C, Varnish w B 395–536 MiB, w C 409–519 MiB
   (przebieg 1 wyżej, bo `steady-2` szedł tam po rampie, a w przebiegach 2 i 3 przed nią). RAM sklepu zależy od czasu pracy procesu
   (A przebieg 1 i B przebieg 2 po wcześniejszym obciążeniu) i między przebiegami nie jest porównywalny.
5. **Świeżość:** z przebiegów z poprawnym werdyktem p50 wynosi ok. 5 s w B i C. p95 w C jest powtarzalnie wyższe niż
   w B (12,0 i 13,2 s wobec 7,2 i 7,3 s), więc wynik C z przebiegu 1 nie był szumem. Inval A po przerwie (R2 A, R3 A
   i jego powtórka) daje p50 ok. 10 s i p95 47–65 s, a dwa z nich nie są pomiarem (zmiany niewidoczne w limicie
   świeżości). Przy stałym zasilaniu A miał 5,0 / 5,6 s. Bez powtórki przy stałym zasilaniu nie wiadomo, czy A
   gorzej znosi spowolniony host, czy to sam host.

## Wyniki: trzy przebiegi

Mediana, minimum, maksimum i rozrzut (maks. − min., także w % mediany) z trzech przebiegów; „—” to brak danych albo
pomiar bez poprawnego werdyktu. Rozgrzany = `steady-2`, zimny = `steady`. CPU to przyrost `usage_usec` cgroup
podzielony przez liczbę odsłon (HTML + RSC), RAM to średnia `memory.current` w oknie przebiegu.
**Przebieg 1: zasilacz; przebieg 2: B i C na baterii, A po przerwie; przebieg 3: po przerwie.**
### A

| | przebieg 1 | przebieg 2 | przebieg 3 | mediana | min | maks. | rozrzut | rozrzut % |
|---|---|---|---|---|---|---|---|---|
| sklep, ms CPU/odsłonę (rozgrzany) | 40,7 | 47,0 | 46,6 | 46,6 | 40,7 | 47,0 | 6,3 | 14% |
| sklep, ms CPU/odsłonę (zimny) | 44,8 | 50,6 | 49,6 | 49,6 | 44,8 | 50,6 | 5,8 | 12% |
| RAM sklep, MiB (rozgrzany, średnia) | 1729 | 595 | 572 | 595 | 572 | 1729 | 1156 | 194% |
| RAM Varnish, MiB (rozgrzany, średnia) | 230 | 165 | 164 | 165 | 164 | 230 | 66,5 | 40% |
| RAM redis-cache, MiB (rozgrzany, średnia) | 269 | 270 | 270 | 270 | 269 | 270 | 0,5 | 0% |
| HTML p95 ms (rozgrzany) | 292 | 496 | 439 | 439 | 292 | 496 | 205 | 47% |
| HTML p99 ms (rozgrzany) | 470 | 855 | 698 | 698 | 470 | 855 | 385 | 55% |
| RSC p95 ms (rozgrzany) | 300 | 523 | 476 | 476 | 300 | 523 | 224 | 47% |
| RSC p99 ms (rozgrzany) | 525 | 928 | 793 | 793 | 525 | 928 | 403 | 51% |
| maks. utrzymana przepustowość, it/s | 39,8 | 29,8 | 29,9 | 29,9 | 29,8 | 39,8 | 10,0 | 33% |
| p95 na kroku 40 it/s, ms | 1610 | 2551 | 3251 | 2551 | 1610 | 3251 | 1640 | 64% |
| Varnish hit/(hit+miss), % (rozgrzany) | 86,2 | 86,1 | 86,1 | 86,1 | 86,1 | 86,2 | 0,1 | 0% |
| Varnish API z cache, % żądań API | — | 86,1 | 86,1 | 86,1 | 86,1 | 86,1 | 0,1 | 0% |
| ISR redis-cache trafienia, % | 46,0 | 46,0 | 46,5 | 46,0 | 46,0 | 46,5 | 0,6 | 1% |
| świeżość ceny p50 s | 5,0 | 10,8 | — | 7,9 | 5,0 | 10,8 | 5,8 | 73% |
| świeżość ceny p95 s | 5,6 | 46,9 | — | 26,2 | 5,6 | 46,9 | 41,3 | 157% |

### B

| | przebieg 1 | przebieg 2 | przebieg 3 | mediana | min | maks. | rozrzut | rozrzut % |
|---|---|---|---|---|---|---|---|---|
| sklep, ms CPU/odsłonę (rozgrzany) | 33,9 | 33,7 | 41,9 | 33,9 | 33,7 | 41,9 | 8,2 | 24% |
| sklep, ms CPU/odsłonę (zimny) | 39,8 | 40,8 | 45,0 | 40,8 | 39,8 | 45,0 | 5,1 | 13% |
| RAM sklep, MiB (rozgrzany, średnia) | 739 | 1639 | 589 | 739 | 589 | 1639 | 1050 | 142% |
| RAM Varnish, MiB (rozgrzany, średnia) | 536 | 452 | 395 | 452 | 395 | 536 | 141 | 31% |
| HTML p95 ms (rozgrzany) | 184 | 223 | 279 | 223 | 184 | 279 | 94,5 | 42% |
| HTML p99 ms (rozgrzany) | 348 | 416 | 507 | 416 | 348 | 507 | 158 | 38% |
| RSC p95 ms (rozgrzany) | 208 | 226 | 326 | 226 | 208 | 326 | 117 | 52% |
| RSC p99 ms (rozgrzany) | 406 | 492 | 607 | 492 | 406 | 607 | 200 | 41% |
| maks. utrzymana przepustowość, it/s | 39,8 | 49,8 | 29,8 | 39,8 | 29,8 | 49,8 | 20,0 | 50% |
| p95 na kroku 40 it/s, ms | 272 | 326 | 2865 | 326 | 272 | 2865 | 2593 | 794% |
| Varnish hit/(hit+miss), % (rozgrzany) | 84,3 | 83,5 | 83,7 | 83,7 | 83,5 | 84,3 | 0,8 | 1% |
| Varnish HTML z cache, % odsłon HTML | — | 63,0 | 67,2 | 65,1 | 63,0 | 67,2 | 4,2 | 7% |
| Varnish API z cache, % żądań API | — | 86,2 | 86,3 | 86,2 | 86,2 | 86,3 | 0,1 | 0% |
| świeżość ceny p50 s | 5,1 | — | 5,1 | 5,1 | 5,1 | 5,1 | 0,0 | 0% |
| świeżość ceny p95 s | 7,3 | — | 7,2 | 7,3 | 7,2 | 7,3 | 0,2 | 2% |

### C

| | przebieg 1 | przebieg 2 | przebieg 3 | mediana | min | maks. | rozrzut | rozrzut % |
|---|---|---|---|---|---|---|---|---|
| sklep, ms CPU/odsłonę (rozgrzany) | 33,1 | 32,7 | 39,6 | 33,1 | 32,7 | 39,6 | 7,0 | 21% |
| sklep, ms CPU/odsłonę (zimny) | 39,0 | 37,8 | 48,8 | 39,0 | 37,8 | 48,8 | 11,1 | 28% |
| RAM sklep, MiB (rozgrzany, średnia) | 572 | 576 | 579 | 576 | 572 | 579 | 7,7 | 1% |
| RAM Varnish, MiB (rozgrzany, średnia) | 519 | 420 | 409 | 420 | 409 | 519 | 110 | 26% |
| RAM redis-cache, MiB (rozgrzany, średnia) | 268 | 269 | 268 | 268 | 268 | 269 | 1,2 | 0% |
| HTML p95 ms (rozgrzany) | 215 | 185 | 334 | 215 | 185 | 334 | 149 | 69% |
| HTML p99 ms (rozgrzany) | 397 | 368 | 610 | 397 | 368 | 610 | 241 | 61% |
| RSC p95 ms (rozgrzany) | 227 | 230 | 395 | 230 | 227 | 395 | 168 | 73% |
| RSC p99 ms (rozgrzany) | 418 | 496 | 726 | 496 | 418 | 726 | 308 | 62% |
| maks. utrzymana przepustowość, it/s | 39,8 | 39,8 | 29,8 | 39,8 | 29,8 | 39,8 | 10,0 | 25% |
| p95 na kroku 40 it/s, ms | 597 | 1308 | 3605 | 1308 | 597 | 3605 | 3008 | 230% |
| Varnish hit/(hit+miss), % (rozgrzany) | 80,0 | 80,2 | 79,0 | 80,0 | 79,0 | 80,2 | 1,2 | 2% |
| Varnish HTML z cache, % odsłon HTML | — | 71,4 | 62,9 | 67,1 | 62,9 | 71,4 | 8,5 | 13% |
| Varnish API z cache, % żądań API | — | 82,1 | 81,6 | 81,8 | 81,6 | 82,1 | 0,6 | 1% |
| ISR redis-cache trafienia, % | 44,1 | 51,1 | 50,1 | 50,1 | 44,1 | 51,1 | 7,1 | 14% |
| świeżość ceny p50 s | 5,2 | — | 5,1 | 5,1 | 5,1 | 5,2 | 0,1 | 2% |
| świeżość ceny p95 s | 12,0 | — | 13,2 | 12,6 | 12,0 | 13,2 | 1,2 | 9% |

### Unieważnianie

Świeżość ceny w indeksie przy 40 zapisach/s. W tabelach wariantów są tylko przebiegi z poprawnym werdyktem
`writes.js`; tutaj wszystkie, z zastrzeżeniami.

| wariant | przebieg | zasilanie | świeżość p50 / p95 s | werdykt `writes.js` | zapisy nadrabiane |
|---|---|---|---|---|---|
| A | 1 | zasilacz | 5,0 / 5,6 | pomiar przy tempie, indeks spójny | 0 |
| A | 2 | po przerwie | 10,8 / 46,9 | pomiar przy tempie, indeks spójny | 0 |
| A | 3 | po przerwie | 9,6 / 47,4 | NO MEASUREMENT: 2 zmiany niewidoczne w limicie świeżości (20 próbek) | 0 |
| A | 3, powtórka inval | po przerwie | 10,1 / 64,8 | NO MEASUREMENT: 1 zmiana niewidoczna w limicie świeżości (26 próbek); odczyty: 539 iteracji porzuconych | 0 |
| B | 1 | zasilacz | 5,1 / 7,3 | pomiar przy tempie, indeks spójny | 0 |
| B | 2 | bateria | 5,3 / 8,4 (z zastrzeżeniem) | NO MEASUREMENT: generator nie utrzymał tempa zapisów | 16 |
| B | 3 | po przerwie | 5,1 / 7,2 | pomiar przy tempie, indeks spójny | 0 |
| C | 1 | zasilacz | 5,2 / 12,0 | pomiar przy tempie, indeks spójny | 0 |
| C | 2 | bateria | 5,1 / 8,4 (z zastrzeżeniem) | NO MEASUREMENT: generator nie utrzymał tempa zapisów | 5 |
| C | 3 | po przerwie | 5,1 / 13,2 | pomiar przy tempie, indeks spójny | 0 |

Powtórka samego inval A (procedura: `make up`, rozgrzewka, inval) była jedna, jak ustalono.

## Przerwa w zasilaniu i powtórzone pomiary

- R2 B i R2 C (na baterii) są kompletne i nie były powtarzane. Inval w obu ma werdykt „NO MEASUREMENT” przez zapisy
  nadrabiane (16 i 5); świeżość pokazana obok, z zastrzeżeniem.
- R2 A (start 11:35) przerwało uśpienie hosta przy 8% baterii w trakcie `make up`. Rozgrzewka i `steady` ruszyły
  dopiero ok. 13:02, na stosie z częściowo zrestartowanymi kontenerami. Wynik odrzucono, a R2 A zmierzono od nowa
  w całości (pełny `down` bez wolumenów i `up`) od 13:08.
- Inval R3 A dał „NO MEASUREMENT”, więc dopisano jedną powtórkę samego inval A. Ona też dała „NO MEASUREMENT”.
- Przebiegi 2 i 3 nie mają innych odstępstw od procedury. Między przebiegami nic nie optymalizowano.

## Czego nie zmierzono

- Powtarzalności przy stałym zasilaniu: przebiegi 2 i 3 trzeba powtórzyć, zanim posłużą do oceny rozrzutu CPU,
  opóźnień, przepustowości i świeżości.
- Podziału hit ratio Varnisha na HTML i API w przebiegu 1 (brak logów `varnishncsa`).
- Częstotliwości CPU hosta w czasie przebiegów (macOS jej nie zapisuje). Ograniczenie wydajności wynika z dziennika
  zasilania i wyników, nie z bezpośredniego pomiaru.
