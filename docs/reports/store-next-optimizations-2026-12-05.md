# Sklep po aktualizacji Next.js i P3–P5: pomiar przed i po (2026-12-05)

Porównanie `develop` ab60eefe (linia bazowa: Next.js 16.4.6) z gałęzią `perf/store-next-optimizations` 58ff292e.
Gałąź zawiera:

- aktualizację pakietów sklepu: Next.js 16.5.0 z łatką `next+16.5.0.patch`, TypeScript 6.0.3;
- P3: kompresję w Traefiku zamiast w Node;
- P4: Sentry bez tracera OpenTelemetry przy wyłączonym tracingu;
- P5: sesję konta w odpowiedzi `/api/cart/summary`.

Punkty P1–P8 opisuje raport `store-profiling-2026-12-05.md`.

Pomiar był lokalny, 17:05–17:15 czasu polskiego. Host był obciążony innymi stosami (load average 11–16). Czasy i CPU
są więc wyłącznie porównawcze. Rozmiary nie zależą od obciążenia.

## Metoda

- **Obrazy.** Dwa obrazy `prod` (`docker build --target prod apps/store`): jeden z linii bazowej, drugi z gałęzi.
  Oba mają Node v24.22.3. Każdy obraz uruchamiano jako osobny kontener z `--cpus=1` w sieci stosu `sfopt`, na danych
  `make seed`.
- **Konfiguracja kontenera.** Zmienne środowiska jak w sklepie compose. Do tego Sentry z fałszywym DSN
  i `SENTRY_TRACES_SAMPLE_RATE=0`, jak na worf.pl. Bez DSN P4 niczego by nie zmieniało.
- **Odsłony.** Kolejne odsłony z hosta do kontenera, z `accept-encoding: gzip`. CPU odsłony to przyrost `usage_usec`
  cgroup kontenera od wysłania żądania do 300 ms po ostatnim bajcie, minus CPU kontenera w spoczynku.
- **Plan.** 10 kategorii, 10 fraz wyszukiwania, 10 listingów z filtrem `o=Kolor:czarne&cena-od=…` i 10 produktów.
  Każdy adres najpierw jako MISS, zaraz potem jako HIT.
- **Przygotowanie.** Varnish rozgrzany wcześniej tym samym planem. Redis cache opróżniany przed każdym przebiegiem.
  Kolejność przebiegów: baza, gałąź, baza, gałąź.
- Skrypty: `store-next-optimizations-2026-12-05/tools/` (`run.sh` uruchamia przebieg, `measure.py` mierzy, `summ.py` podsumowuje), wyniki surowe w `results/`.
  `run.sh` czyta zmienne kontenera z pliku `prof.env` spoza repo: zmienne usługi `store` z compose (`docker inspect`),
  w tym `REDIS_CACHE_PASSWORD` i `REDIS_PASSWORD` (bez nich każda odsłona to MISS), oraz `SENTRY_DSN` z fałszywym
  adresem i `SENTRY_TRACES_SAMPLE_RATE=0`.
- **Rozmiar wpisu ISR.** Długość wartości (`GET`) i `MEMORY USAGE` w Redisie cache, ta sama strona w obu obrazach.

## Wyniki

### CPU jednej odsłony (bez strony głównej, n=40 na przebieg, średnia / mediana w ms)

| | Baza, przebieg 1 | Baza, przebieg 2 | Gałąź, przebieg 1 | Gałąź, przebieg 2 |
|---|---|---|---|---|
| MISS | 43,3 / 32,0 | 48,9 / 37,2 | 38,4 / 31,2 | 47,3 / 34,4 |
| HIT | 15,4 / 13,5 | 15,9 / 13,9 | 17,1 / 11,4 | 15,2 / 13,3 |

Różnice między bazą a gałęzią są mniejsze niż rozrzut między powtórzeniami tego samego obrazu. Ten pomiar nie
potwierdza więc zmiany CPU na odsłonę z P3 ani z P4.

Kompresja (P3) nie znika: zamiast Node wykonuje ją Traefik, którego koszt ten pomiar pomija. Node gałęzi odsyła
odpowiedź bez kompresji, na przykład kategorię: 108 KB zamiast 14 KB gzip.

Zysk z P3 i P4 może potwierdzić tylko pomiar na serwerze, w którym liczy się CPU poda sklepu i Traefika. Tego pomiaru
nie wykonano, bo zadanie nie obejmuje wdrożenia na worf.pl.

### Wpis cache ISR (ta sama strona)

| Strona | Baza | Gałąź | Zmiana |
|---|---|---|---|
| wyszukiwanie `/szukaj?q=plecak`, długość wartości | 359,9 KB | 269,6 KB | −25% |
| strona produktu, `MEMORY USAGE` | 164 KB | 131 KB | −20% |
| strona 404 produktu, `MEMORY USAGE` | 82 KB | 49 KB | −40% |

Next.js 16.5.0 nie zapisuje już drugiej kopii Flight (`segmentData./_full`, równej `rscData`), którą raport
`store-profiling-2026-12-05.md` wskazał we wpisie listingu.

`html` i `rscData` mają prawie ten sam rozmiar: w wyszukiwaniu 172,9 KB zamiast 171,9 KB HTML, a `rscData` się nie
zmieniło. Te same 256 MB Redisa cache mieszczą więc o ok. jedną trzecią więcej stron.

### HTML strony (bez kompresji)

| Strona | Baza | Gałąź |
|---|---|---|
| `/c/bieganie/buty` | 158 211 B | 158 986 B |
| `/szukaj?q=buty` | 221 854 B | 223 016 B |
| strona produktu | 66 250 B | 66 641 B |

Różnica mieści się w +0,5%.

### Żądania przeglądarki na stronę (P5)

Każda strona sklepu wysyła z przeglądarki dwa żądania zamiast trzech:

- zostają `GET /api/site` i `GET /api/cart/summary`, a ten drugi niesie teraz także sesję konta;
- znika osobne `GET /auth/session` komponentu konta. Kasa nadal czyta tę trasę.

Liczbę żądań sprawdza `app/layout.switches.test.tsx`. Przy ruchu z `load/` to jedno żądanie BFF mniej na odsłonę.

### Payload kafelka (P6)

Flight strony głównej ma 122 KB. Dane ofert kafelków (props `TileOffer`) zajmują z tego 32 KB, czyli 26%. Na
listingach kategorii i wyszukiwania udział wynosi 24–36%.

Na 24 kafelki przypada 240 wariantów, w średnio 10 wariantów na kafelek. Wszystkie dane seeda są do kupienia i mają
po kilka wariantów. Klient potrzebuje każdego przesyłanego pola:

- `variantId` do dodania do koszyka;
- `label` i `purchasable` do listy wyboru;
- `gross`, `level` i `lowestPriorGross` do ceny i dostępności wybranego wariantu.

`tileOffer()` już odcina resztę oferty. Pozostała część Flight kafelka to:

- 4–5 podpisanych adresów imgproxy na zdjęcie, ok. 1 KB na kafelek: rozmiary pochodzą z API;
- klasy CSS powtarzane w każdym kafelku.

Zakładane w raporcie profilowania −30–50% nie jest osiągalne bez zmiany UX ani bez własnego kodowania danych.
Przykłady: warianty ładowane dopiero po „Wybierz wariant” albo skrócone klucze. Odrzucenie pól, których klient nie
używa (dane niekupowalnego wariantu, etykieta jedynego wariantu), na danych `make seed` daje 0 B.

## Ograniczenia

- Host obciążony: CPU i czasy są porównawcze, bez wniosku o wydajności.
- Na każdy obraz przypadają dwa przebiegi. Strona główna ma w każdym przebiegu tylko jeden MISS, więc nie weszła do
  tabeli CPU.
- Dane `make seed` (setki produktów), a nie 10 mln. Rozmiar wpisu zależy od strony, nie od wielkości katalogu.
- Koszt kompresji w Traefiku i Sentry z tracingiem nie były mierzone.
