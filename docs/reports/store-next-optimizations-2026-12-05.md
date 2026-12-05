# Sklep po aktualizacji Next.js, P3, P4 i P5: pomiar przed i po (2026-12-05)

Pomiar porównuje kolejne kroki od `develop` ab60eefe (Next.js 16.4.6) do gałęzi `perf/store-next-optimizations`
773c1e02. Punkty P1–P8 opisuje raport `store-profiling-2026-12-05.md`.

| Obraz | Rewizja | Zawartość |
|---|---|---|
| `base` | ab60eefe (`develop`) | linia bazowa |
| `next` | d49236b8 | + aktualizacja pakietów sklepu (Next.js 16.5.0 z łatką `next+16.5.0.patch`, TypeScript 6.0.3) |
| `p3` | 4ae0587e | + P3: Node bez kompresji (`compress: false`) |
| `head` | 58ff292e | + P4 (Sentry bez tracera OpenTelemetry przy wyłączonym tracingu) + P5 (sesja konta w `/api/cart/summary`) |
| `pr` | 773c1e02 | aktualizacja + P4 + P5, bez P3: zawartość tej gałęzi |

Rewizja 773c1e02 wycofuje P3 z tej gałęzi, bo tę samą zmianę `next.config.ts` (`compress: false`, kompresja
w Cloudflare) wnosi PR #1135. Wynik obrazu `p3` przypada więc na #1135. Poprawka P5 w 773c1e02 (konto czytane
osobno z `/auth/session` po błędzie summary innym niż 401) dotyczy wyłącznie ścieżki błędu i nie ma jej w żadnej
mierzonej serii.

P1a: Redis cache zostaje przy 256 MB (decyzja właściciela). P6: odrzucone (decyzja właściciela, analiza niżej).

Pomiar był lokalny, 17:49–18:01 czasu polskiego, przebiegi obrazów na przemian (`base`, `next`, `p3`, `head`, trzy
razy), a `pr` na końcu. Host był obciążony innymi stosami (load average 5,7–11,1). Wyniki
CPU są więc porównawcze, a za wynik uznaję tylko różnicę, w której zakresy trzech przebiegów są rozłączne. Rozmiary
nie zależą od obciążenia.

## Metoda

- **Obrazy.** Obrazy `prod` (`docker build --target prod apps/store`) z rewizji z tabeli wyżej, wszystkie z Node
  v24.22.3. Każdy uruchomiony jako osobny kontener z `--cpus=1` w sieci stosu `sfopt`, na danych `make seed`.
- **Konfiguracja kontenera.** Zmienne usługi `store` z compose (`docker inspect`), w tym `REDIS_CACHE_PASSWORD`
  i `REDIS_PASSWORD`, oraz Sentry z fałszywym DSN i `SENTRY_TRACES_SAMPLE_RATE=0`, jak na worf.pl (bez DSN P4 niczego
  by nie zmieniało). `run.sh` czyta je z pliku `prof.env` spoza repo.
- **Serie.** CPU na żądanie to przyrost `usage_usec` cgroup kontenera w całej serii minus CPU kontenera w spoczynku,
  podzielony przez liczbę żądań. Licznik jest czytany raz przed serią i raz po niej, bo odczyt przez `docker exec`
  przy każdym żądaniu sam zużywa ok. 10 ms CPU w cgroup kontenera. Żądania z hosta, kolejno, z `accept-encoding: gzip`:
  - `hit-category`: 200 × `/c/bieganie/buty` z cache ISR (HIT);
  - `hit-product`: 200 × `/p/baton-energetyczny-lumora-daktylowy` (HIT);
  - `render-category`: 60 × `/c/bieganie/buty?utm_source=bN`, każdy adres inny, czyli render bez cache;
  - `bff-site`, `bff-session`, `bff-summary`: po 300 × `/api/site`, `/auth/session`, `/api/cart/summary` jako gość.
- **Przebieg.** Redis cache opróżniony, kontener uruchomiony, rozgrzewka, serie. Trzy przebiegi na obraz; wszystkie
  odpowiedzi 200, HIT tam, gdzie oczekiwany.
- **Rozmiar wpisu ISR.** Długość wartości (`GET`) i `MEMORY USAGE` w Redisie cache, ta sama strona w obrazach `base`
  i `head`.
- Skrypty: `store-next-optimizations-2026-12-05/tools/` (`run.sh <obraz> <przebieg>`, `batch.py`), wyniki surowe
  w `results/batch-<obraz>-<przebieg>.json`.

## Wyniki

### CPU na żądanie (ms; mediana trzech przebiegów, w nawiasie najmniejszy i największy)

| Seria | `base` | `next` | `p3` | `head` | `pr` |
|---|---|---|---|---|---|
| `hit-category` | 7,30 (6,16–7,62) | 6,22 (5,41–7,91) | 5,78 (4,58–5,80) | 4,93 (4,71–5,11) | 5,72 (5,27–5,80) |
| `hit-product` | 3,03 (2,98–3,80) | 3,24 (2,72–4,71) | 2,95 (2,33–3,24) | 2,21 (2,01–2,78) | 3,86 (2,84–4,16) |
| `render-category` | 22,06 (17,49–23,73) | 17,68 (17,67–21,81) | 17,55 (15,20–18,73) | 17,17 (13,87–20,78) | 22,28 (19,39–22,88) |
| `bff-site` | 1,74 (1,34–2,28) | 1,96 (1,51–2,36) | 1,49 (1,25–1,60) | 0,92 (0,89–1,81) | 1,70 (1,43–1,80) |
| `bff-session` | 1,66 (1,36–1,68) | 1,91 (1,56–2,06) | 1,62 (1,44–2,40) | 1,31 (1,13–1,69) | 1,22 (1,13–1,26) |
| `bff-summary` | 1,33 (1,18–1,36) | 1,21 (1,15–1,21) | 1,35 (1,24–1,40) | 1,06 (0,70–1,08) | 1,11 (1,07–1,43) |

Co jest wynikiem (zakresy rozłączne):

- **Ta gałąź (`pr`) wobec `base`:** strona kategorii z cache 5,72 zamiast 7,30 ms, czyli −22%.
- **Z P3 (`head` wobec `base`):** strona kategorii z cache −32%, strona produktu z cache 2,21 zamiast 3,03 ms, czyli
  −27%. Bez P3 (`pr`) strona produktu nie różni się od `base`, więc ten zysk daje brak kompresji w Node. Koszt
  kompresji przechodzi przy tym do Cloudflare, poza serwer.
- **P5, BFF gościa na odsłonę:** w `base` trzy żądania (`site` + `session` + `summary`), razem 4,73 ms. W `pr` dwa
  (`site` + `summary`), razem 2,81 ms, czyli −41%. Zysk to jedno żądanie mniej. Koszt `summary` z sesją mieści się
  w rozrzucie.

Czego pomiar nie rozstrzyga (zakresy nachodzą):

- **Pojedyncze kroki** `base` → `next` (aktualizacja), `next` → `p3` i `p3` → `head` (P4 razem z P5): każda różnica
  mieści się w rozrzucie przebiegów. Udziału P4 nie da się z tych danych wydzielić.
- **Render bez cache** (`render-category`): rozrzut 4–7 ms na tę samą stronę przykrywa każdą różnicę.
- **Klient zalogowany:** nie był mierzony. Summary czyta wtedy sesję z Redisa, tak jak dotąd `/auth/session`.

### Wpis cache ISR (ta sama strona)

| Strona | `base` | `head` | Zmiana |
|---|---|---|---|
| wyszukiwanie `/szukaj?q=plecak`, długość wartości | 359,9 KB | 269,6 KB | −25% |
| strona produktu, `MEMORY USAGE` | 164 KB | 131 KB | −20% |
| strona 404 produktu, `MEMORY USAGE` | 82 KB | 49 KB | −40% |

Zmianę daje Next.js 16.5.0, więc wynik `head` dotyczy też `pr`. Next.js 16.5.0 nie zapisuje już drugiej kopii
Flight (`segmentData./_full`, równej `rscData`), którą raport `store-profiling-2026-12-05.md` wskazał we wpisie
listingu. `html` i `rscData` mają prawie ten sam rozmiar: w wyszukiwaniu 172,9 KB zamiast 171,9 KB HTML, a `rscData`
się nie zmieniło. Te same 256 MB Redisa cache mieszczą więc o ok. jedną trzecią więcej stron (wyliczenie
z rozmiarów, nie pomiar trafień).

### HTML strony (bez kompresji)

| Strona | `base` | `head` |
|---|---|---|
| `/c/bieganie/buty` | 158 211 B | 158 986 B |
| `/szukaj?q=buty` | 221 854 B | 223 016 B |
| strona produktu | 66 250 B | 66 641 B |

Różnica mieści się w +0,5%. Z kompresją w Node (`base`, `pr`) kategoria to 14 KB gzip. Bez niej (`p3`, `head`)
Node odsyła 108 KB, a kompresję wykonuje warstwa przed sklepem.

### Żądania przeglądarki na stronę (P5)

Każda strona sklepu wysyła z przeglądarki dwa żądania zamiast trzech:

- zostają `GET /api/site` i `GET /api/cart/summary`, a ten drugi niesie teraz także sesję konta;
- znika osobne `GET /auth/session` komponentu konta. Kasa nadal czyta tę trasę, a nagłówek woła ją tylko po błędzie
  summary innym niż 401, żeby awaria koszyka nie zabierała logowania.

Liczbę żądań sprawdza `app/layout.switches.test.tsx`.

### Payload kafelka (P6, odrzucone)

Flight strony głównej ma 122 KB. Dane ofert kafelków (props `TileOffer`) zajmują z tego 32 KB, czyli 26%. Na
listingach kategorii i wyszukiwania udział wynosi 24–36%.

Na 24 kafelki przypada 240 wariantów, średnio 10 na kafelek. Wszystkie dane seeda są do kupienia i mają po kilka
wariantów. Klient potrzebuje każdego przesyłanego pola:

- `variantId` do dodania do koszyka;
- `label` i `purchasable` do listy wyboru;
- `gross`, `level` i `lowestPriorGross` do ceny i dostępności wybranego wariantu.

`tileOffer()` już odcina resztę oferty. Pozostała część Flight kafelka to 4–5 podpisanych adresów imgproxy na
zdjęcie (ok. 1 KB na kafelek, rozmiary pochodzą z API) i klasy CSS powtarzane w każdym kafelku. Zakładane w raporcie
profilowania −30–50% nie jest osiągalne bez zmiany UX ani bez własnego kodowania danych.

## Ograniczenia

- Host obciążony: CPU jest porównawcze, bez wniosku o wydajności serwera. Obraz `pr` mierzony kilka minut po
  pozostałych, nie na przemian z nimi, przy podobnym obciążeniu (load average 7,9–9,2).
- Trzy przebiegi na obraz; jedna strona na serię HIT.
- Dane `make seed` (setki produktów), a nie 10 mln. Rozmiar wpisu zależy od strony, nie od wielkości katalogu.
- Koszt kompresji poza Node (Cloudflare przy #1135), Sentry z tracingiem i klient zalogowany nie były mierzone.
