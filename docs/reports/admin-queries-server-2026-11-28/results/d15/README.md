# D15: podciąg nazwy w Elasticsearchu, natywny `wildcard` wobec n-gramów (stos `perf-server`, 2026-11-29 14:25–15:22)

## Warunki

- Zasoby jak w `../resources-es8-pg5/override.yml`: ES 8 GiB ze stertą 2 GiB, PG 5 GiB, cały stos na 8 vCPU.
- Kod gałęzi 7513c465. Indeks publiczny i jego alias są bez zmian.
- Dwa indeksy tymczasowe zbudowane `_reindex` z aliasu `products` (`scripts/d15-build.sh`), 1 shard, bez replik. Po
  pomiarach oba usunięte.
  - `d15-wc`: `name.lc` (keyword z normalizatorem `lowercase`, wariant `keyword`) i `name_lower` (pole `wildcard`
    z nazwą małymi literami ze skryptu `_reindex`, wariant `wildcard`).
  - `d15-ng`: `name.ng` (`text`, tokenizer `ngram` 2–3 znaki ze wszystkimi znakami, filtr `lowercase`, bez norm), zapytanie
    `match_phrase` (wariant `ngram`).
  - Oba mają `id`, `status`, `category_ancestor_ids`, `version` i `name.sort`, czyli pola filtrów i sortów panelu.
- Na tej samej maszynie Dockera biegły kontenery innych sesji. Ich CPU zapisuje `scripts/host-noise.sh` (`noise-*.txt`,
  `load/noise.txt`).

## Dokładność wobec PostgreSQL (`scripts/d15-accuracy.py`, `accuracy-1.txt`, `accuracy-2.txt`)

Wzorzec to `name ILIKE '%fraza%'` z ucieczką `%`, `_` i `\`.

- 74 frazy:
  - frazy P2;
  - polskie znaki w trzech wielkościach liter;
  - 2-znakowe;
  - cyfry ze spacją;
  - pełne nazwy do 35 znaków;
  - frazy bez trafień ze znakami `%`, `_`, `\`, `*`, `?`.
- Każdy z trzech wariantów daje liczbę trafień równą PostgreSQL dla wszystkich 74 fraz, od 0 do 4 592 377.
- Dla 64 fraz z co najwyżej 200 000 trafień zgadzają się także zbiory id.
- Licznik ograniczony (`track_total_hits` 10001) jest poprawny wszędzie.
- Przejście wszystkich stron po 26 (`search_after`, sort nazwa i id) dla „Zapięcie rowerowe Sorroven”: 80 stron i 2059
  różnych id w każdym wariancie, tyle samo co PostgreSQL.
- Nazwy w danych nie mają interpunkcji, więc frazy z interpunkcją sprawdza tylko wcześniejszy test na sztucznych
  napisach (`../shared-index-2026-11-29.md`).

## Rozmiar i koszt budowy (`build.txt`, `d15-*-disk-usage.json`, `d15-*-samples.txt`)

| | `wildcard` (`name_lower`) | n-gramy (`name.ng`) | keyword (`name.lc`) |
|---|---|---|---|
| pole | 603 MiB (indeks 208, doc values 395) | 822 MiB (indeks odwrócony) | 185 MiB |
| dodatkowe `_source` | +129 MiB (nazwa małymi literami) | 0 | 0 |
| budowa 10 000 191 dokumentów | 352 s (cały indeks) | 263 s (cały indeks) | razem z `wildcard` |
| ES w czasie budowy | CPU śr. 1,3, maks. 3,2 rdzenia; pamięć do 5,6 GiB | CPU śr. 1,4, maks. 2,1 rdzenia; pamięć do 6,2 GiB | – |

Dla porównania: indeks publiczny ma 8,8 GB i 40 077 072 dokumenty, wliczając zagnieżdżone.

## Przypadki P2 (`es-shared-probe-*.txt`, `scripts/es-shared.py probe`)

- 82 przypadki produktów z P2, czyli 56 z frazą i 26 bez.
- Czas to `took` ES.
- Każdy przypadek: pierwszy przebieg po wyczyszczeniu cache indeksu, potem 19 powtórzeń; strona 2 przez `search_after`.

| | keyword | wildcard | n-gramy |
|---|---|---|---|
| fraza, zimny pierwszy przebieg: mediana / maks. | 292 / 490 ms | 13 / 140 ms | 6,5 / 78 ms |
| maks. ze wszystkich przebiegów, wszystkie przypadki | 530 ms (`ka`) | 641 ms (`ka`) | 86 ms |
| przypadki powyżej 500 ms / 2000 ms | 2 / 0 | 2 / 0 | 0 / 0 |

Szum poza stosem w czasie próby: mediana 13%, maks. 110% jednego rdzenia.

## Wpływ na sklep przy tempie nominalnym (`load/`)

Sklep: `load/panel.sh shop`, 15 zimnych listingów/s i 5 koszyków/s, adresy `baseline.py urls --seed 1131`, 8 przebiegów
po 180 s. Przebieg 1 to rozgrzewka.

Panel: w przebiegach 3, 5 i 7 `es-shared.py load` wprost do indeksu tymczasowego:
- 82 przypadki w tempie 5/s;
- 8 wątków najcięższych fraz (`ka`, `er`, `pro`, `nurkowania`, `rowerowa`, `termos`) bez przerwy.

| Przebieg | Listingi p50 / p95 / p99 | Koszyki p95 | Błędy | CPU ES (rdzenie) | Zapytania panelu (mieszanka + wątki) | Mieszanka p95 / maks. |
|---|---|---|---|---|---|---|
| 2, 4, 6, 8: sam sklep | 23,5–25,3 / 110–129 / 218–246 ms | 24,4–26,2 ms | 0 | 0,52–0,78 | – | – |
| 3: keyword | 45 / 193 / 380 ms | 46 ms | 0 | 7,08 | 1 034 + 18 055 | 317 / 687 ms |
| 5: wildcard | 38 / 152 / 277 ms | 40 ms | 0 | 6,14 | 1 028 + 88 453 | 57 / 201 ms |
| 7: n-gramy | 39 / 172 / 361 ms | 39 ms | 0 | 5,88 | 1 009 + 86 973 | 40 / 152 ms |

- **W1:** spełnione we wszystkich przebiegach.
- **D7:** próg przyrostu wobec mediany przebiegów bez panelu to 5 ms dla p50, 37 ms dla p95, 57 ms dla p99 i 10 ms dla
  koszyków. Nie spełnia go żaden wariant. Wildcard mieści się tylko w p95 (+28 ms) i p99 (+44 ms) listingów.
- **CPU:** 8 wątków bez przerwy zajmuje w ES 5,9–7,1 rdzenia przy każdym wariancie. Szybsze zapytanie zwiększa
  przepustowość wątków, a nie zmniejsza zajęcia CPU.
  - Koszt CPU na zapytanie: keyword ok. 63 ms, wildcard 11,7 ms, n-gramy 11,4 ms.
- **Pamięć:** brak OOM, sterta do 94%, cache plików ES 5,2 GiB.
- **Szum poza stosem** (mediana): 22% w przebiegu keyword, 40% wildcard, 41% n-gramy.

## Czego ten pomiar nie obejmuje

- Panel pytał ES wprost, bez API (PHP) i bez odczytu 26 wierszy strony z PostgreSQL (zimno 22–26 ms,
  `../shared-index-2026-11-29.md`).
- Wątki najcięższych fraz powtarzają 6 fraz. Cache zapytań ES pomaga przy nich najbardziej wariantowi keyword, a nowa
  fraza płaci koszt zimny z tabeli wyżej.
- Pola są w osobnych indeksach na tym samym węźle. CPU i pamięć są więc wspólne, ale wpływ dodatkowych pól w jednym
  wspólnym indeksie na czas i cache zapytań sklepu nie jest zmierzony. Wymagałby reindeksu indeksu publicznego.

## Wnioski

- Wszystkie trzy warianty są dokładne na całym katalogu.
- **N-gramy:**
  - najkrótszy czas: maks. 86 ms, także dla fraz 2-znakowych;
  - najszybsza budowa;
  - wielkość liter z analizatora, bez osobnego pola małymi literami w `_source`;
  - koszt: 822 MiB pola.
- **Wildcard:**
  - o 90 MiB mniejszy;
  - wolniejszy dla częstych fraz 2-znakowych (641 ms dla `ka`);
  - wymaga nazwy małymi literami, liczonej przy indeksowaniu.
- **Keyword:** ok. 5 razy więcej CPU na zapytanie. Każda nowa fraza kosztuje 0,3–0,5 s, bo zapytanie przechodzi cały
  słownik nazw.
- **P4/D7:** przy 8 wątkach najcięższych fraz w pętli bez przerwy nie spełnia go żaden wariant. Ten wynik zależy od
  liczby współbieżnych zapytań panelu na 8 vCPU, a nie od rodzaju pola.
