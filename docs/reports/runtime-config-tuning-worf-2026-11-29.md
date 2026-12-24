# PERF-1, zadanie 6: strojenie na worf.pl pod ruchem k6 (2026-11-29)

> Surowe dane i skrypty pomiaru, których nic poza raportem nie cytuje, usunięto z repozytorium 2026-12-22; są w historii
> gita (commit `67f69761a`).

Zadanie RUNTIME-CONFIG-6 (spec `docs/features/runtime-config/spec.md`, „Pomiar”). Wdrożona rewizja `77d84840` (PR #975,
przebieg wdrożenia 46263360048), profil danych `server` (10 mln produktów), sklep zamknięty regułą `shop-closed`. Limity
w klastrze według Grafany: Elasticsearch 8 GiB (sterta 2 GiB), Postgres 5 GiB, Redis 1152 MiB.

Ruch: `make -C infra/k8s measure MEASURE_STAGES=k6` (Job w przestrzeni `shop`, adres `http://varnish`, tylko GET),
mieszanka `read` (`home:10,category:20,product:35,search:25`) i `product` (`product:100`). Zasoby z Grafana Cloud
(cAdvisor, node-exporter, eksportery Alloy), okno każdego przebiegu. Godziny są czasem polskim.

## 1. Przebiegi

| Przebieg | Start | Rampa (iteracje/s) | Wynik |
|---|---|---|---|
| A | 14:08 | `read` 5→20, krok 60 s | bez nasycenia, 0% 5xx, 0 × 429 |
| B | 14:15 | `read` 10→50 i `product` 10→80, krok 30 s | `product` bez nasycenia; `read` nasycony przy 40/s (p95), k6 przerwał rampę progiem `abortOnFail` |
| C | 16:38 | `read` 10→40 co 5, krok 60 s (krótkie powtórzenie z eksporterami baz) | nasycony przy 40/s (p95), przerwany progiem |

W przebiegach A i B eksportery Postgresa i Elasticsearcha nie zbierały metryk: reguła `shop-closed` na serwerze pochodziła
ze starszej wersji `make generate`, bez wyjątku dla Alloy (poprawka skryptu: PR #999). Przed przebiegiem C regułę
zastąpiono jednorazowo bieżącym manifestem z `generate.sh` (zgoda właściciela; jedyna różnica to wejście Alloy na porty
5432 i 9200; bez otwarcia sklepu, restartów i zmian danych); od 16:36 `pg_up` i `elasticsearch_node_stats_up` mają 1.

## 2. Czasy odpowiedzi (k6)

p95 w ms; błędy 5xx i sieci 0% we wszystkich krokach, 0 odpowiedzi 429 i 409.

| Tempo `read` | A | B | C |
|---|---|---|---|
| 5/s | 492 | – | – |
| 10/s | 355 | 317 | 341 |
| 15/s | 317 | – | 315 |
| 20/s | 295 | 369 | 315 |
| 25/s | – | – | 350 |
| 30/s | – | 454 | 925 |
| 35/s | – | – | 752 |
| 40/s | – | 2 102 | 2 151 |

Najwyższe tempo utrzymane: 29,83/s (B) i 34,97/s (C). Przebieg C według scenariuszy (cała rampa): `product` p95 69 ms,
`home` 1 197 ms, `category` 1 427 ms, `search` 1 309 ms, `search_filtered` 1 498 ms. Mieszanka `product` (B): p95 6–8 ms
od 20 do 80/s (strony z Varnisha).

## 3. Zasoby

Maksima z okna przebiegu.

| Miara | A i B | C |
|---|---|---|
| Elasticsearch working set | 5,9 GiB z 8 GiB | 5,83 GiB z 8 GiB |
| Elasticsearch sterta, GC, wyłączniki | brak metryk | sterta do 66% z 2 GiB; tylko młode GC (do 0,1 zbiórki/s, ok. 0,09% czasu), bez GC starej generacji; 0 zadziałań wyłączników |
| Postgres working set | 1,2 GiB z 5 GiB | 1,19 GiB z 5 GiB |
| Postgres połączenia, bufory, pliki tymczasowe | brak metryk | 12 ze 100; odczyty z dysku do 7,9% bloków; 0 B plików tymczasowych |
| Pamięć dostępna węzła (minimum) | ≥ 14 GiB | 13,7 GiB |
| PSI pamięci węzła | 0 | ≤ 0,07% |
| OOM, restarty kontenerów `shop` | 0 | 0 |
| CPU węzła | 60% | 56% |
| CPU kontenerów (rdzenie) | sklep 1,0–1,3 | sklep 1,16; Elasticsearch 1,71; API 0,32; Postgres 0,30; Varnish 0,03 |

## 4. Wnioski

- Pamięć nie ogranicza ruchu odczytu: przy nasyceniu Elasticsearch i Postgres mają zapas do limitu, węzeł ma ponad
  13 GiB dostępnej pamięci, PSI bliska zeru, bez GC starej generacji, wyłączników, OOM i restartów. Wartości z PR #975
  zostają bez zmian (decyzja właściciela 2026-11-29: Elasticsearch 8 GiB, Postgres 5 GiB, pozostałe zasoby jak są).
- p95 mieszanki `read` rośnie od 30/s (C: 925 ms; B: 454 ms) i przekracza 2 s przy 40/s, bez błędów. Rosną strony
  renderowane przez sklep z danymi wyszukiwarki (`home`, `category`, `search`), strona produktu z Varnisha nie.
  Przyczyna nie jest ustalona: przy nasyceniu ani CPU węzła (56–60%), ani pamięć nie są wyczerpane. To, czy ogranicza
  CPU procesu sklepu, Elasticsearch, czy kolejkowanie, jest hipotezą do pomiaru w dalszych etapach programu PERF.
- Różnica między B i C przy 30/s (454 i 925 ms) pochodzi z różnych ramp (krok 30 i 60 s) i list adresów; z dwóch
  przebiegów nie wynika trend.

## 5. Otwarte

- W1–W20, W14, W15 w definicji D4, szczyt dysku (D6) i W8: pomiar akceptacyjny PERF-9.
- Logi Elasticsearcha nie trafiają do Lokiego (strumień `pod="elasticsearch-0"` pusty w oknie pomiaru); nie badano.

Wyniki k6 (`k6-*.txt`, `k6-*.jsonl`), parametry przebiegu (`run-parameters.txt`: rewizja lokalnego checkoutu, skróty
narzędzi, obraz k6, seed) i `kubectl top` co 15 s (`top.log`) są w katalogu
`runtime-config-tuning-worf-2026-11-29/`, w podkatalogach `a`, `b` i `c`.
