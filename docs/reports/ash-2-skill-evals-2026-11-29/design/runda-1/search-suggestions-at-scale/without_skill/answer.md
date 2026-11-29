# Podpowiedzi w wyszukiwarce nagłówka: projekt

Nic nie zaimplementowałem i nie zapisałem żadnego pliku w repo. Projekt opiera się na `docs/vision.md`, `docs/features/search/spec.md` (podpowiedzi są tam wprost wymienione jako „Poza zakresem”), `docs/features/performance-program/plan.md` (W1–W20, zasady cache), `docs/features/overload-protection/spec.md` (PERF-3), `apps/store/CLAUDE.md` i `apps/store/src/catalog/SearchBox.tsx`.

## 1. Co widzi użytkownik

- Po wpisaniu co najmniej 2 znaków (liczonych po przycięciu, tak jak w S8) pod polem otwiera się lista. Ma dwie grupy: „Kategorie” (do 3 pozycji: nazwa i ścieżka, np. „Namioty · Turystyka › Biwak”, link `/c/<ścieżka>`) oraz „Produkty” (do 8 pozycji: miniatura i nazwa, link `/p/<slug>`). Na końcu jest pozycja „Pokaż wszystkie wyniki dla „…”” prowadząca do `/szukaj?q=`.
- Każdy kolejny znak odświeża listę. Poniżej 2 znaków lista się zamyka.
- Enter bez zaznaczonej pozycji wysyła formularz do `/szukaj`, jak dziś. Enter na zaznaczonej pozycji otwiera jej link.
- Bez JavaScriptu nic się nie zmienia: zostaje zwykły formularz `GET /szukaj`. Podpowiedzi to wyłącznie warstwa w przeglądarce i nie trafiają do HTML stron ISR ani SSR.

## 2. Przepływ i kontrakt

```
przeglądarka (SearchBox, Client Component)
  → BFF sklepu GET /api/search/suggestions?q=…   (route handler; wywołanie tylko z src/api/client.ts)
  → Varnish (API_CATALOG_URL)
  → API GET /api/v1/search/suggestions?q=…       (Catalog, openapi.json)
      ├─ produkty: Elasticsearch, jedno lekkie zapytanie
      └─ kategorie: drzewo kategorii (małe, ograniczone)
```

- Przeglądarka nie może wołać API bezpośrednio, bo sklep nie ma CORS, a z API rozmawia tylko serwer sklepu. Dlatego potrzebny jest BFF, tak jak przy koszyku. BFF niczego nie liczy, tylko przekazuje zapytanie. Normalizuje jedynie klucz: przycina frazę, zamienia ciągi białych znaków na jedną spację, obcina do 100 znaków i zamienia na małe litery. Dzięki temu Varnish ma więcej trafień. Obcięcie i zmiana wielkości liter nie zmieniają wyniku, bo pola są `lowercase`.
- Odpowiedź API (DTO w OpenAPI, potem `make -C apps/api openapi` i `make api-client`):
  `{ products: [{ id, slug, name, image: { url, … } | null }], categories: [{ id, name, path, breadcrumb: [nazwy przodków] }] }`.
  Bez `total` i bez faset.
- Walidacja `q` korzysta z tej samej reguły tekstów co `listProducts` (T1–T4): 2–100 znaków, znaki sterujące dają 400 z `violations` po polsku. BFF przy 400 zwraca pustą listę, bez komunikatu.
- Cache: `Cache-Control: public, max-age=60` i tagi xkey identyfikatorów produktów z odpowiedzi plus `catalog`, tak jak listy (S11). Wycofany produkt znika więc po purge'u, a nie dopiero po TTL. Do VCL dopisujemy ścieżkę do wyrażenia z dozwolonymi trasami, w `infra/varnish/default.vcl` i w chartcie (`configmaps.yaml`), z testem `.vtc`.
- Miniatura korzysta z istniejącego rozmiaru `ImageSize::Thumbnail`. Nie dodajemy nowego rozmiaru, a adres podpisuje API.

## 3. Wyszukiwanie produktów (najważniejsza decyzja)

Nie da się użyć `GET /api/v1/products` z `perPage=8`. Ten endpoint liczy fasety w `_msearch`, a każde słowo musi pasować w całości, więc „nami” nie znajdzie „namiotu”.

| Wariant | Indeks | Plusy | Minusy |
|---|---|---|---|
| **A (rekomendowany na start)**: `multi_match` typu `bool_prefix` na `name.folded`, `name` i `category_names.folded`, `operator: and`, filtr `status: published`, `size: 8`, `track_total_hits: false`, `_source` tylko z polami listy, bez agregacji, z `timeout` | bez zmian | nie wymaga przebudowy indeksu (zasada 14; przebudowa na worf trwa dziś ponad 7 h), polskie znaki dzięki `folded`, ta sama logika co dziś | koszt rozwinięcia prefiksu ostatniego słowa przy 2 znakach na 10 mln produktów jest nieznany; jakość rankingu przy krótkim prefiksie trzeba sprawdzić |
| B: podpole `name.prefix` z `edge_ngram` (2–15) | nowa definicja, więc przebudowa (M7, okno serwisowe) | przewidywalny, tani odczyt | większy indeks, przebudowa na `server` |
| C: `completion` suggester | nowe pole i przebudowa | najszybszy | dopasowuje tylko początek całego tekstu, kontekst statusu trzeba utrzymywać osobno, słabo pasuje do polskich nazw z marką na początku |

Rekomenduję A z bramką pomiarową: jeśli A nie zmieści się w budżecie z punktu 6 na profilu `server`, przechodzimy na B. To ta sama zasada co w programie wydajności: najpierw pomiar, zatrzymanie na najprostszym wariancie, który działa. Celowo pomijam literówki (`fuzziness`) przy prefiksie, bo przy 2–3 znakach dają szum i koszt.

## 4. Kategorie

- Dopasowanie po nazwie kategorii: każde słowo frazy jest prefiksem słowa nazwy, bez polskich znaków i bez rozróżniania wielkości liter. Kolejność: najpierw dopasowanie początku nazwy, potem płytszy poziom, potem kolejność z drzewa. Do 3 wyników, tylko kategorie widoczne w sklepie, czyli te z `GET /api/v1/categories`.
- Źródło: drzewo kategorii jest małe (dziś około 100 kategorii końcowych w danych demo). Dopasowanie w API po odczycie drzewa nie ładuje katalogu produktów do pamięci. Odpowiedź i tak trzyma Varnish. Jeśli kategorii miałoby być rzędu dziesiątek tysięcy, dopasowanie przenosimy do zapytania w Postgresie albo do małego indeksu ES. Na dziś to przedwczesne.
- Odrzucam „kategorie z trafionych produktów” (agregacja `category_ids` po wynikach). Przy prefiksie 2 znaków agregacja obejmuje miliony dokumentów, czyli dokładnie ten koszt, z którym walczy PERF-2.

## 5. Front (`SearchBox`)

- Wzorzec WAI-ARIA combobox: pole dostaje `role="combobox"`, `aria-expanded`, `aria-controls` i `aria-activedescendant`, lista dostaje `role="listbox"` z grupami. Strzałki zmieniają zaznaczenie, Enter działa jak w punkcie 1. Pierwsze Escape zamyka listę, drugie zamyka panel 1024–1279 px, jak dziś. Fokus zostaje w polu. Wybór pozycji używa `mousedown` z `preventDefault`, bo inaczej obecne `closeOnLeave` zamknęłoby listę przed kliknięciem.
- Status w `aria-live="polite"`: „3 kategorie, 8 produktów” albo „Brak podpowiedzi”. Stany: ładowanie (poprzednia lista zostaje, przy pierwszym zapytaniu jest wskaźnik), pusto (komunikat i pozycja „Pokaż wszystkie wyniki”), błąd i przekroczenie czasu (lista znika po cichu, formularz działa).
- Debounce około 150 ms i `AbortController` dla poprzedniego żądania. Odpowiedź, która przyszła po nowszym wpisie, jest ignorowana (licznik żądań). Test wstrzymuje starą odpowiedź, wpisuje kolejny znak i dopiero wtedy ją zwalnia.
- Na 375 px lista ma pełną szerokość pod polem i wysokość ograniczoną do ekranu. Bez poziomego przewijania (`site-header.spec.ts`).

## 6. Skala i ochrona reszty sklepu

- Podpowiedzi wysyłają kilka żądań na jedno wyszukiwanie, więc ruch może być wielokrotnie większy niż ruch `/szukaj`. Varnish pomaga tylko przy popularnych prefiksach. Długi ogon unikalnych fraz trafia do ES.
- Proponowany budżet, wymagający zgody właściciela jako nowe wymaganie W: API na zimno, profil `server`, p50 50 ms, p95 150 ms, p99 300 ms, bez wpływu na W1, W5 i W6 przy tym samym tle.
- Izolacja: podpowiedzi dostają w Varnishu osobny limit połączeń i krótki `first_byte_timeout` (na przykład 1 s), a BFF własny limit czasu. Przy przeciążeniu odpadają same podpowiedzi, a nie listingi ani koszyk. To ten sam mechanizm co R1 i R5 w PERF-3, który jest przygotowany, ale niezaimplementowany. Trzeba zdecydować, czy to zadanie czeka na PERF-3, czy dodaje własny backend w VCL.
- Limit na adres klienta: ten sam problem co SA-30 (abuse-limits). Za Varnishem nie ma adresu klienta. Na start bez limitu, ryzyko jak dla `/szukaj`.

## 7. Testy i weryfikacja

- TDD: walidacja `q` i handler zapytania z adapterami in-memory (dobór i kolejność kategorii, limity 8 i 3).
- Integracyjne: zapytanie ES z prefiksem, z wersją bez polskich znaków („zolt” → „Żółty…”), ze szkicem wykluczonym i z limitem; VCL `.vtc` z cache i purge'em po tagu.
- Testy jednostkowe sklepu: debounce, przerwanie żądania, wyścig odpowiedzi, klawiatura i ARIA.
- E2E Playwright w nagłówku: 375, 1024–1279 i 1280 px, oraz ścieżka bez JavaScriptu.
- k6: nowy scenariusz w `load/` z frazami generowanymi z nazw produktów (prefiksy 2–6 znaków) plus `load-smoke`. Pomiar wariantu A na profilu `server` lokalnie, w uzgodnionym oknie, bo host jest współdzielony.
- `make check` i testy api oraz store.

## 8. Otwarte decyzje (do właściciela)

1. **Spójność z `/szukaj`:** podpowiedź dopasowuje prefiks („nami” → namioty), a `/szukaj?q=nami` szuka pełnych słów i może zwrócić zero wyników. Do wyboru: akceptujemy rozbieżność, „Pokaż wszystkie” przenosi frazę bez zmian; albo dodajemy prefiks ostatniego słowa także w `/szukaj`, co zmienia S8 i W1 i jest osobnym zadaniem.
2. **Wariant wyszukiwania:** A z bramką pomiarową, z przejściem na B dopiero po pomiarze (rekomendacja), czy od razu B z przebudową indeksu.
3. **Cena w podpowiedzi:** bez ceny (rekomendacja). Podpowiedź dzięki temu jest lekka, a cena „od” z indeksu nie rozjeżdża się z kafelkiem (W16). Z ceną potrzebny byłby `from_gross` z indeksu albo dodatkowy odczyt ofert.
4. **Nowe wymaganie W** dla podpowiedzi (wartości z punktu 6) i to, czy wchodzi do PERF-9.
5. **Kolejność względem PERF-3:** czekamy na izolację w Varnishu czy robimy własny backend w tym zadaniu.
6. **Analityka fraz** (co ludzie wpisują): poza zakresem, chyba że właściciel zdecyduje inaczej.

Proponowana kolejność prac po akceptacji: specyfikacja `docs/features/search-suggestions/spec.md` i plan. Zadanie 1: API (endpoint, ES wariant A, kategorie, VCL i chart). Zadanie 2: pomiar A na `server` (bramka). Zadanie 3: BFF i `SearchBox`. Zadanie 4: E2E i k6. Zadania 1 i 3 mogą iść równolegle po ustaleniu kontraktu OpenAPI.
