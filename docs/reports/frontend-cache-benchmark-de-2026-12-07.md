# Benchmark wariantów cache HTML sklepu D i E (2026-12-07)

> Surowe dane i skrypty pomiaru, których nic poza raportem nie cytuje, usunięto z repozytorium 2026-12-22; są w historii
> gita (commit `67f69761a`).

Pomiar wariantów D i E ze specyfikacji `docs/features/frontend-cache/spec.md` („Warianty D i E”, CC1–CC6) w
formacie i jednostkach raportu [A/B/C](frontend-cache-benchmark-2026-12-07.md), żeby dało się zestawić A–E. Stos
lokalny z danymi profilu `server` (10 mln produktów). Na worf.pl nic nie wdrażano i nie zmieniano kodu wariantów.

| | |
|---|---|
| D, Varnish i Cache Components | `fad9fa70` (gałąź `perf/frontend-cache-d`): HTML w Varnishu (256M); w każdej replice sklepu lokalny cache Next.js (strony ISR, HTML i RSC, w pamięci, oraz `use cache` w pamięci, `STORE_CACHE_MAX_MEMORY_MB=128` na każdy z nich); bez `redis-cache` (zatrzymany) |
| E | ten sam commit, `VARNISH_STORE_HTML_CACHE=off`: Varnish tylko rozkłada ruch na repliki (pass) i trzyma cache API |
| Repliki | 1 replika (porównanie z A/B/C, bez limitu CPU jak tam); 2 repliki (`--profile replicas2`, `VARNISH_STORE_BACKENDS=store-2`, `STORE_INTERNAL_URLS` z obiema) tylko do unieważniania i pamięci; 4 repliki nie były mierzone (wyniki 1 repliki nie są obiecujące) |
| Skrypty k6 | `load/` z `fad9fa70`: nagłówek `Next-Router-State-Tree` z maską `16` zamiast `true`. W D/E stary nagłówek dawał 500 na każdym RSC MISS; w A/B/C trasy były statyczne i Next go nie czytał, więc tamte wyniki są ważne |
| Ruch | `TRAFFIC=realistic`, ta sama pula 1 mln stron co A/B/C (`LOAD_SEED=1`), `RSC_NAVIGATION_SHARE=0.6`, k6 zawsze na `http://varnish`, `CHECKOUT_URL=http://store:3000`, `API_URL=http://api` |
| Dane i maszyna | jak w raporcie A/B/C: stos `perf-server`, Intel i9-9880H, VM Dockera 16 CPU / 31 GiB, brak limitów CPU w compose (limit wszystkich replik razem: brak, VM 16 CPU) |
| Materiał | `frontend-cache-benchmark-de-2026-12-07/`: `results/` (podsumowania przebiegów), `diag/` (koszt renderów, profile CPU, test tagów), `scripts/` |

Wszystkie przebiegi są porównawcze: k6 działał na tej samej maszynie co stos.

## Wnioski

1. **D i E na jednej replice są ok. 2× droższe w CPU sklepu od A/B/C i mają o połowę mniejszą przepustowość.**
   Przy 10 it/s sklep zużywa 90 ms (D) i 84 ms (E) CPU na odsłonę wobec 39–40 ms w A/B/C (pierwszy przebieg po
   rozgrzewce). Rampa nasyca się na kroku 30 it/s; maksimum utrzymane to 19,8 it/s wobec 39,8 it/s w A/B/C. Granicą
   jest sklep (pętla zdarzeń Node na 100%), nie Elasticsearch. Przy 25 it/s, czyli w punkcie pomiaru A/B/C, D się
   przeciąża: 40% odpowiedzi 503 albo timeout, p50 HTML 15 s, RSS sklepu do 4 GB, a sklep jeszcze kilka minut po
   końcu ruchu odrabia kolejkę porzuconych żądań.
2. **E ≈ D.** HTML w Varnishu w D trafia w ok. 17% odsłon HTML (pula 1 mln stron), więc jego wyłączenie w E prawie
   niczego nie zmienia (84 vs 90 ms/odsłonę, ta sama przepustowość).
3. **Przyczyną jest mało trafień lokalnego cache, a nie droższe chybienie** (szczegóły w „Dlaczego D jest wolniejsze”).
   Chybienie strony produktu kosztuje w D i C podobnie (67 i 58 ms CPU), ale w D lokalny cache 128 MB na proces trafia
   w ok. 12% żądań HTML i 13% RSC, a ISR w `redis-cache` w C ok. 45%. Do tego RSC listingów (kategoria, wyszukiwanie)
   w D nie trafia do cache nigdy i kosztuje ok. 2× pełnego renderu, a ok. 9% CPU sklepu D idzie na ścieżkę błędów
   przerwanego prerenderu.
4. **Unieważnianie na wszystkich replikach działa.** Na 2 replikach po zmianie ceny strona produktu pokazuje nową
   cenę na każdej replice osobno i w Varnishu po 1,4–2,8 s (12/12 prób). Świeżość indeksu jak w A/B/C (p95 cen
   5,9–6,8 s), indeks spójny, 0 nowych błędów workera, kolejki bez zaległości (`scheduled` wymagalne ≤ 6).
5. **Pamięć rośnie bez granicy z liczbą różnych rewalidowanych tagów.** Każdy milion różnych tagów `product-<id>`
   zostawia w procesie ok. 205 MiB sterty, której GC nie zwalnia (3 mln tagów: sterta 208 → 828 MiB, RSS 1,1 → 2,1 GB).
   Przy 10 mln produktów i stałych zmianach cen i stanów oznacza to wzrost do restartu repliki. Tego właśnie dotyczy
   zakaz `revalidateTag` w ESLint sklepu. W 15-minutowym przebiegu z 40 zapisami/s (tylko 40 wariantów, więc mało
   różnych tagów) RSS rósł o ok. 150–210 MiB na replikę.
6. **Kolejność A–E według obu raportów: B ≈ C > A > D ≈ E.** Wariantów D i E w tej postaci nie warto rozwijać dalej
   (2 i 4 repliki pominięte zgodnie ze zleceniem).

## Wyniki

CPU to przyrost `usage_usec` cgroup w oknie przebiegu podzielony przez liczbę odsłon (HTML + RSC); RSS i sterta z
metryk procesu (port 9464). „Lokalny cache Next” to nagłówek `x-nextjs-cache` odpowiedzi każdego pobrania Varnisha
z repliki (`varnishncsa -b`), czyli żądania, których Varnish nie obsłużył sam; „brak” = odpowiedź bez nagłówka
(render dynamiczny).

### Ruch ustalony, 1 replika

A/B/C mierzono przy 25 it/s, a D i E przy 25 it/s się przeciążają. Dlatego D i E są przy 10 it/s (ok. 9 odsłon/s),
a A/B/C podane z pierwszego przebiegu po rozgrzewce przy 25 it/s (tabela „zimny” raportu A/B/C). CPU na odsłonę
zależy od obciążenia w niewielkim stopniu, opóźnienia przy 10 it/s są lepsze niż przy 25 it/s.

| | D 10 it/s (`D1-steady10`) | E 10 it/s (`E1-steady10`) | D 25 it/s (`D1-steady`) | A / B / C 25 it/s (zimny) |
|---|---|---|---|---|
| sklep, ms CPU/odsłonę | 89,6 | 83,6 | przeciążony (1,38 rdzenia) | 40,2 / 39,8 / 39,0 |
| HTML p50 / p95 / p99 ms | 93 / 358 / 517 | 79 / 288 / 498 | 15 001 / 17 048 / 18 083 | p95: 330 / 292 / 378 |
| RSC p50 / p95 / p99 ms | 65 / 293 / 514 | 54 / 232 / 479 | 3 504 / 17 050 / 18 096 | p95: 327 / 298 / 373 |
| produkt p95 ms | 186 | 138 | — | — |
| kategoria p95 ms | 363 | 290 | — | — |
| błędy 5xx / sieć | 0 | 0 | 39% | 0 |
| Varnish hit / (hit + miss), HTML + API | 20% | 22% (samo API) | 16% | 49% / 52% / 44% |
| Varnish, odsłony HTML z cache | 18% | 0% (pass) | 11% | — / n/d / 17,9% |
| lokalny cache Next, HTML: MISS / STALE / HIT | 88% / 10% / 3% | 74% / 13% / 13% | — | — |
| lokalny cache Next, RSC: brak / HIT | 87% / 13% | 86% / 14% | — | — |
| sklep RSS / sterta użyta MiB (koniec) | 1025 / 313 | 1036 / 365 | 2995 / 1387 | — |

### Przepustowość (rampa, 1 replika)

`saturate.js`, start 10 it/s, +10 co 30 s, RSC 0.6.

| | D (`D1-ramp`) | E (`E1-ramp`) | A / B / C |
|---|---|---|---|
| krok nasycenia | 30 it/s | 30 it/s | 50 it/s |
| maksimum utrzymane | 19,8 it/s | 19,8 it/s | 39,8 it/s |
| p95 na kroku 20 it/s | 402 ms | 443 ms | — |
| p95 na kroku 30 it/s | 2 298 ms | 2 027 ms | — |
| granica | sklep (pętla zdarzeń 100%) | sklep | Elasticsearch |

### Unieważnianie i pamięć, D na 2 replikach

Ruch 15 it/s (ok. 13,5 odsłony/s; 25 it/s z zapisami byłoby blisko nasycenia), `writes.sh` 40 zapisów/s (ceny
i przyjęcia na stan): `D2-inval` 300 s z zapisami od 60 do 240 s, `D2-soak` 900 s z zapisami przez 810 s. Po
każdym przebiegu `replica-check.js`: 6 produktów, strona czytana 2× z każdej repliki, zmiana ceny o 1 grosz przez API
panelu, potem odpytywanie `http://store:3000`, `http://store-2:3000` i `http://varnish` co 250 ms aż do nowej ceny.

| | `D2-inval` | `D2-soak` |
|---|---|---|
| sklep razem, ms CPU/odsłonę (store / store-2) | 105 (59 / 47) | 103 (58 / 45) |
| HTML p95 / RSC p95 ms | 458 / 335 | 499 / 386 |
| zapisy | 40,6/s, 0 odrzuconych, 0 bez odpowiedzi | 40,6/s (32 882), 0 / 0 |
| świeżość ceny w indeksie p50 / p95 / p99 s | 5,0 / 5,9 / 7,8 | 5,0 / 6,8 / 7,6 |
| spójność indeksu | 0 rozbieżności | 0 rozbieżności |
| nowa cena na stronie: store / store-2 / Varnish | 2,5–2,7 / 2,5–2,8 / 2,5–2,8 s (6/6) | 1,4–1,7 / 1,4–1,7 / 1,4–1,8 s (6/6) |
| worker, rdzenie | 0,08 | n/d (licznik wyzerowany w trakcie) |
| kolejki: `outbox` maks., `scheduled` wymagalne maks., nowe `failed` | 30, 6, 0 | 30, 2, 0 |
| RSS store / store-2 MiB (początek → koniec) | 1260 → 1301 / 784 → 917 | 1272 → 1418 / 900 → 1114 |
| lokalny cache Next HTML (MISS / STALE / HIT), RSC (brak / HIT) | 87 / 10 / 2%, 89 / 11% | 86 / 11 / 2%, 89 / 11% |

Test tagów (`diag/tags-*.txt`): `tags.mjs` w kontenerze `store-2` wysyła do `/api/revalidate` tej repliki losowe,
różne tagi `product-<uuid>`, 100 na żądanie, 8 żądań naraz.

| tagi łącznie | 0 | 1 mln | 3 mln |
|---|---|---|---|
| sterta użyta po GC, MiB | 208 | 417 | 828 |
| RSS MiB | 1098 | 1379 | 2066 |

Przyrost jest liniowy (ok. 205 MiB, czyli ok. 215 B, na milion tagów) i nie maleje po 15 s bez ruchu.

## Dlaczego D jest wolniejsze

Diagnoza na prośbę właściciela: koszt pojedynczych żądań (D, B, C), profil CPU sklepu (D, C) i rozmiar wpisów.

### Koszt pojedynczego żądania

`render-cost.sh`: bezczynny sklep, serie po 20 żądań do adresów wcześniej nieodwiedzanych (produkty i strony 2–30
kategorii-liści z puli), bezpośrednio do `store:3000`. „fg” to CPU cgroup sklepu w czasie serii, „bg” w 3 s po niej
(praca w tle), w ms na żądanie. Wszystko na rozgrzanym procesie: D `SEED=21`, B i C `SEED=31`; pierwszy pomiar C tuż
po buildzie (`render-cost-C.txt`, `SEED=21`) jest zawyżony przez rozgrzewanie JIT (produkt HTML 104 ms).

| ms CPU na żądanie (fg / bg) | D | C | B (bez cache) |
|---|---|---|---|
| produkt HTML, pierwsze wejście | 67 / 7 (MISS) | 58 / 7 (MISS) | 62 / 4 |
| produkt HTML, ponownie | 6 / 5 (HIT) | 9 / 4 (HIT) | 55 / 4 |
| produkt RSC, pierwsze wejście | 63 / 8 (brak nagłówka) | 56 / 6 (MISS) | 45 / 4 |
| produkt RSC, ponownie | 9 / 4 (HIT) | 9 / 4 (HIT) | 36 / 4 |
| produkt RSC po wejściu HTML | 6 / 4 (HIT) | 8 / 6 (HIT) | 30 / 7 |
| kategoria HTML, pierwsze wejście | 85 / 4 (MISS) | 79 / 4 (MISS) | 52 / 4 |
| kategoria HTML, ponownie (po > 4 s) | 59 / 14 (STALE) | 52 / 7 (MISS / STALE) | 43 / 22 |
| kategoria RSC, pierwsze wejście | 108 / 5 (brak nagłówka) | 68 / 4 (MISS) | 61 / 4 |
| kategoria RSC, ponownie | 96 / 8 (brak nagłówka) | 52 / 7 (MISS / STALE) | 50 / 7 |
| rozmiar odpowiedzi: produkt HTML / RSC | 74 / 32 KiB (pierwsze RSC 19 KiB) | 72 / 32 KiB | 72 / 32 KiB |
| rozmiar odpowiedzi: kategoria HTML / RSC | 146 / 77 KiB | 179 / 76 KiB | 179 / 76 KiB |

### Profil CPU

`prof.sh`: inspektor (`SIGUSR1`) i `Profiler` CDP, próbkowanie 500 µs, 90 s pod ruchem k6 przez Varnisha. D: 2 repliki
przy 20 it/s (ok. 10 it/s na replikę), profil repliki `store`, CPU cgroup w oknie 1,1 rdzenia. C: 1 replika przy
10 it/s, 0,68 rdzenia. Kod Next i Reacta jest zminifikowany, więc czytelne są tylko nazwy zachowane w runtime.

| udział w zajętym CPU sklepu (włącznie z wywołaniami) | D | C |
|---|---|---|
| `onError` / `reject` runtime app-page (błąd renderu) | 8,8% / 9,0% | 0% |
| w tym `DetermineComponentFrameRoot` (stos komponentów Reacta dla błędu) | 7,8% | 0% |
| `prepareStackTraceCallback` (stosy wyjątków) | 1,7% | ok. 0% |
| `handleRevalidate` (odświeżanie wpisu w tle) | 4,6% | 0,8% |
| `fetch` do API (undici) | 1,1% | 2,1% |
| `structuredClone`, `TextEncoder.encode` / `decode` | 1,0%, 1,1% / 1,1% | 0,9%, 0,6% / 1,7% |
| GC (self) | 3,9% (całego profilu) | — |

Pełne zestawienia są w `diag/prof-*-modules.txt` i `diag/prof-*-functions.txt`, a surowe profile w katalogu
pomiaru (12 MB każdy, poza repozytorium).

### Hipotezy

- **(a) Podwójny render przy pierwszej wizycie RSC: niepotwierdzony dla produktu, prawdopodobny dla listingów.** Po
  pierwszym RSC produktu w tle nie ma pracy (bg 8 ms), a drugie żądanie jest już HIT. Render dla klienta i zapis
  wpisu dzieją się więc w jednym przebiegu, choć kosztuje on 63 ms wobec 45 ms pełnego renderu w B. RSC kategorii
  w D nigdy nie trafia do cache i kosztuje za każdym razem ok. 2× render w B (96–108 wobec 50–61 ms). Razem
  z ok. 9% CPU na ścieżce `onError` / `DetermineComponentFrameRoot`, której w C nie ma, wskazuje to na nieudaną
  próbę prerenderu (przerwaną przez dostęp do danych dynamicznych, np. parametrów zapytania) i dopiero potem render
  dynamiczny. Licznika renderów nie było; to wniosek z CPU i profilu.
- **(b) Koszt Flight encode/decode `use cache` przy chybieniu: nie jest istotny.** `structuredClone` i
  `TextEncoder.encode` / `decode` to łącznie ok. 3% zajętego CPU w D i podobnie w C.
- **(c) Mały LRU w procesie, prawie zero trafień: potwierdzona, to główna przyczyna.** Chybienie produktu kosztuje
  w D i C podobnie (67 i 58 ms), a trafienie 6–9 ms. Lokalny cache D trafia jednak w 12% żądań HTML i 13% RSC, a ISR
  w `redis-cache` w C w ok. 45%. Wpis strony produktu to ok. 106 KiB (HTML 74 + RSC 32 KiB, bez danych segmentów,
  których nie mierzono), wpis listingu ok. 220–250 KiB. 128 MB mieści więc ok. 1,2 tys. stron produktu albo ok. 550
  listingów, przy puli miliona stron. `redis-cache` w C ma 256 MB wspólne dla wszystkich replik, a D 128 MB osobno
  w każdej.
- **(d) Niskie hit ratio Varnisha to nie wada D: potwierdzona częściowo.** HTML z Varnisha trafia w D w ok. 17–18%
  odsłon HTML, tak jak w C (17,9%), i E bez tego cache wychodzi tak samo. Teza, że różnica bierze się z kosztu chybienia,
  a nie z liczby chybień, jest jednak obalona. Koszt chybienia strony produktu jest w D i C prawie równy, a różnica
  bierze się z liczby chybień za Varnishem (lokalny LRU zamiast wspólnego ISR) i z niecache'owanego, droższego RSC
  listingów. Szacunek: 0,4 × (0,88 × 67 + 0,12 × 6) + 0,6 × (0,87 × ok. 85 + 0,13 × 9) ≈ 70 ms przy obecnej
  mieszance, wobec zmierzonych 84–90 ms. Resztę daje odświeżanie listingów w tle (`handleRevalidate`, STALE po 4 s).

## Warunki i zastrzeżenia

- Stos był po przebiegach A/B/C (te same wolumeny, indeks z dodanym polem `published_at`). W kolejce `failed` było
  8321 starych wiadomości z A/B/C; w przebiegach D/E nie przybyło nowych.
- Pierwsze przełączenie na E (`VARNISH_STORE_HTML_CACHE=off docker compose up -d varnish`) odtworzyło też sklep bez
  `STORE_MODE=production`, czyli z `next dev`. Te przebiegi E odrzucono, a E zmierzono ponownie na `next start`. Skrypt
  `runs.sh` sprawdza teraz tryb przed pomiarem. Przebiegi D od początku działały na `next start`.
- `docker compose restart store` w tym stosie przebudowuje `.next` (polecenie kontenera robi `next build`), więc
  repliki uruchomione na tym samym `.next` (`store-2`) padają przy jednoczesnym restarcie i trzeba je uruchomić
  ponownie po zdrowym `store`.
- D na 2 replikach mierzono przy 15 it/s, a nie 25 it/s jak inwalidację A/B/C. Liczby CPU na odsłonę są porównywalne,
  opóźnienia nie.
- Scenariusz zapisów zmienia ceny ok. 40 wariantów, więc nie sprawdza wzrostu pamięci przy wielu tagach. Do tego
  służy osobny test tagów, który wysyła rewalidacje bezpośrednio do repliki, z pominięciem workera.
- Koszt pojedynczych żądań to średnie z 20 żądań. Wolniejsze pierwsze żądania po buildzie (JIT) odrzucono przez
  pomiar na rozgrzanym procesie, ale zestawy adresów D (`SEED=21`) i B/C (`SEED=31`) są różne.

## Czego nie zmierzono

- 4 replik, a 2 repliki tylko dla unieważniania i pamięci (zgodnie ze zleceniem, bo 1 replika nie jest obiecująca).
- Długiego przebiegu 30–60 min. Był 15 min z zapisami; trend pamięci rozstrzyga test tagów.
- Liczby renderów na żądanie (brak licznika w Next.js; wniosek z CPU i profilu) ani heap snapshotu z rozmiarem wpisów
  `use cache` i danych segmentów. Rozmiary wpisów są szacowane z odpowiedzi HTML i RSC.
- Udziału samego Reacta i serializacji Flight w profilu, bo runtime jest zminifikowany. Rozdzielone są tylko nazwane
  ścieżki (`onError`, `handleRevalidate`, `structuredClone`, `fetch`).
- Przyczyny błędów zgłaszanych na ścieżce `onError` (komunikaty w produkcji są ukryte).
