# PERF-7: jeden wspólny indeks sklepu i panelu, pomiary 2026-11-29 (profil `server`)

Stos `perf-server` (kod 6ca4880d, `APP_ENV=prod`, 10 000 191 produktów, w tym 200 061 szkiców i 200 003 bez zdjęć).
Elasticsearch 9.4: jeden indeks `products_20261128165752423_beb8bc` (alias `products`), 1 shard, sterta 2 GiB, limit
kontenera 4 GiB. Bez reindeksu i bez zmiany indeksu: nowe pola zastępują istniejące (niżej). Godziny w czasie polskim.

## 1. Kolejność po nazwie zgodna z PostgreSQL

PostgreSQL sortuje `name` w kolacji `en_US.utf8` (glibc 2.41). Kandydat do dokumentu: klucz ICU w PHP (intl, ICU 76.1)
`und-u-ka-shifted`, zapisany szesnastkowo, z dopisanymi szesnastkowo bajtami UTF-8 nazwy jako rozstrzygnięciem remisu
(`scripts/sort-key-check.php`). Dalej rozstrzyga `id`, jak dziś.

| Sprawdzenie | Wynik |
|---|---|
| sąsiednie pary w kolejności `ORDER BY name, id` z 10 000 191 produktów, odwrócone przez klucz PHP | 0 z 10 000 190 |
| 65 trudnych napisów (spacje, myślnik, kropka, podkreślenie, wielkość liter, cyfry, `ą`, `ł`, `ż`, `ß`, ligatury, emoji, CJK) | 0 odwróceń |
| średnia długość klucza | 161,6 bajta |
| porównanie w PostgreSQL: ICU `und` bez `shifted` | 0 odwróceń na danych, 43 z 62 trudnych napisów inaczej |
| ICU `pl` (alfabet polski) | 25 807 par na danych inaczej |
| ICU `und-u-ka-shifted` w PostgreSQL | 0 na danych, 0 z 62 trudnych napisów |

Wniosek: dzisiejsza kolejność to porządek glibc, a nie alfabet polski (`ą` po `a` na drugim poziomie). Klucz
`und-u-ka-shifted` odtwarza go na całym katalogu i na zestawie trudnych napisów.

## 2. Wielkość liter

Filtr `lowercase` Elasticsearcha daje to samo co `lower()` PostgreSQL dla 71 znaków występujących w nazwach i 33 znaków
testowych (`ĄĆĘÓŃŚŹ`, `İ`, `Σσς`, `ẞß`, `Ǆǅǆ`, `Ⅷ`, `Ω`, `K` i inne). Pole `keyword` z normalizatorem
`lowercase` (bez `asciifolding`) i wzorzec `*fraza*` mają więc semantykę `name ILIKE '%fraza%'`.

## 3. Pola do filtrów

- `status`, `category_ancestor_ids` (kategoria główna i dodatkowe z przodkami, czyli to samo co dzisiejszy warunek
  ścieżki) i `id` są w dokumencie.
- Brakuje daty modyfikacji i znacznika zdjęć. `main_image` ma `enabled: false`, więc nie da się po nim filtrować.
- **Poprawka do `summary-2026-11-29.md`:** wiersze „no-image+phrase” w `es-probe.txt` i `es-accuracy.txt` są błędne.
  Warunek `must_not exists main_image` na polu wyłączonym pasuje do wszystkich dokumentów, stąd licznik `10001+` przy
  każdej frazie.

## 4. Przypadki P2 na istniejącym indeksie (`scripts/es-shared.py probe`, `es-shared-probe.log`)

Te same 82 przypadki produktów co P2. Zastępniki pól:

| Nowe pole | Zastępnik w pomiarze |
|---|---|
| `name.lc` | `name.sort` (keyword z `asciifolding`, ta sama liczba różnych termów) |
| klucz sortowania | `name.sort` |
| data zmiany | `version` (long) |
| bez zdjęć | `status=draft` (ta sama selektywność: 200 061 wobec 200 003) |

Czas to `took` Elasticsearcha. Pierwszy przebieg idzie po wyczyszczeniu cache indeksu, potem 19 powtórzeń; strona 2
przez `search_after`.

| Grupa | Zimny pierwszy przebieg | Powtórzenia (mediana) |
|---|---|---|
| bez frazy: listy, kategorie, szkice, bez zdjęć, dział + szkice, dział + bez zdjęć (obie strony) | 0–201 ms | 0–106 ms |
| fraza, sama albo z filtrem | 421–1517 ms (`er`, `-updatedAt`) | 20–107 ms |

- Wszystkie 82 przypadki mieszczą się w maksimum W7 (2000 ms).
- Fraza kosztuje ok. 0,45 s także wtedy, gdy nic nie znajduje (`qx`, `#!#`), bo `*fraza*` przechodzi cały słownik
  termów (10 mln nazw).
- Szybkie powtórzenia wynikają z cache zapytań. Nowa fraza zawsze płaci koszt zimny.

Dane strony z PostgreSQL (`summaries` dla 26 losowych produktów, zimno): 22–26 ms.

## 5. Wpływ zapytań panelu na sklep (`shared-index-p4/`)

Tło to `load/panel.sh shop`: zimne listingi i wyszukiwania sklepu przez API oraz 5 koszyków/s (W5), adresy
z `load/baseline.py urls --seed 1129`. Panel to `scripts/es-shared.py load`: 82 przypadki w tempie 5/s (model otwarty)
i 8 wątków najcięższych fraz bez przerwy, jak w P4, wprost do Elasticsearcha.

**Tempo nominalne W1 (15 listingów/s, sam sklep):**
- pierwszy przebieg: 42% błędów listingów, p50 2,08 s;
- 09:34 sterta na 2 GiB z ciągłym GC;
- 09:37:52 kontener Elasticsearcha zabity przez limit pamięci (OOM, kod 137).

W pomiarze z 09:27–09:30 (sekcja 4) nie było presji na stertę. Elasticsearch uruchomiony ponownie bez zmian
(`docker compose start`), indeks i alias bez zmian. Sklep przy 15 listingach/s na tym stosie nie działa więc już bez
panelu. To samo pokazała linia bazowa PERF-0 na worf.pl.

**5 listingów/s** (sam sklep: 0 błędów, pamięć ES do 3,97 z 4 GiB), przebiegi po 180 s, na przemian:

| Przebieg | Panel | Listingi p50 / p95 / p99 / maks. | Błędy listingów | Koszyki p95 | CPU ES średnio / maks. | Panel mieszanka p50 / p95 / maks. |
|---|---|---|---|---|---|---|
| 1 | nie | 80 / 324 / 612 / 1224 ms | 0 | 141 ms | 0,38 / 1,21 rdzenia | – |
| 2 | tak | 168 / 579 / 948 / 2148 ms | 0,11% | 184 ms | 5,7 / 9,4 rdzenia | 71 / 815 / 3240 ms |
| 3 | nie | 102 / 318 / 537 / 1021 ms | 0 | 150 ms | 0,45 / 1,05 rdzenia | – |
| 4 | tak | 281 / 1092 / 1609 / 2352 ms | 0,33% | 352 ms | 4,1 / 9,2 rdzenia | 105 / 1000 / 3634 ms |
| 5 | nie | 255 / 1019 / 1630 / 2359 ms | 0,22% | 455 ms | 0,58 / 1,36 rdzenia | – |
| 6 | tak | 663 / 2389 / 2649 / 2930 ms | 12,1% | 635 ms | 2,9 / 5,1 rdzenia | 320 / 3251 / 10961 ms |

- Z panelem p95 listingów rośnie z 318–324 ms do 579–2389 ms, a sklep ma błędy. To dużo powyżej progu D7 i normy W1.
- Przebieg 5 (bez panelu) jest już gorszy niż 1 i 3. Wyniki pogarszały się z każdym przebiegiem, więc na czysto
  porównywalne są tylko pary 1–2 i 3–4.
- Przyczyną jest CPU Elasticsearcha: 8 wątków `*fraza*` zajmuje 4–9 rdzeni, bo każde zapytanie przechodzi słownik
  10 mln termów.
- To ograniczenie zapytania podciągu na polu `keyword`, a nie liczby indeksów. Osobny indeks na tym samym węźle
  dzieliłby te same rdzenie i pamięć.

## 6. Co jest niezmierzone

- Rozmiar nowych pól i koszt zapytań na prawdziwych polach (`name.lc`, klucz sortowania, data zmiany, znacznik zdjęć).
- Podciąg przez n-gramy, czyli koszt zależny od trafień, a nie od słownika.
- Oba wymagają indeksu z nowym mapowaniem, więc wymagają reindeksu.
