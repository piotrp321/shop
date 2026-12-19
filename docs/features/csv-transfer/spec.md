# CSV-TRANSFER: asynchroniczny eksport i import CSV w panelu

Issues: #772 (PRODUCT-DATA: import i eksport CSV produktów, cen i stanów), #586 (ADMIN-TOOLS, punkt 4: eksport CSV).
Wymagania właściciela z 2026-12-07 zastępują synchroniczny eksport z limitem 10 000 wierszy i propozycję importu
D1–D5 z 2026-12-06. Eksport wszystkich gridów panelu (produkty, ceny, stany, zamówienia, klienci, zwroty płatności,
zgłoszenia zwrotów i reklamacji, promocje, kody rabatowe i magazyny) oraz import produktów, cen i stanów działają według tej
specyfikacji. Metody dostawy (najwyżej 20 aktywnych, wszystkie na jednym ekranie) nie mają eksportu.

Zakres:
- `apps/api` (Shared, Backoffice i porty modułów z gridami);
- `apps/admin`;
- `infra` (compose, chart, Garage, host `files.<domena>`);
- Catalog (`product_code`, `ImportProduct`);
- `e2e`, `load`.

Plan prac: `plan.md`.

## Cel

**Eksport.**
- Pracownik eksportuje do CSV każdy biznesowy grid panelu.
- Eksport bierze filtry i wyszukiwanie grida i obejmuje wszystkie pasujące rekordy, także przy milionach wierszy.
- Plik powstaje w tle. Pracownik pobiera go z zakładki „Eksporty”.

**Import.**
- Pracownik wczytuje CSV produktów (zakładanie i zmiana), cen albo stanów.
- Najpierw widzi wynik walidacji i podsumowanie, potem zatwierdza.
- Import wykonuje się w tle. Błędne wiersze nie zatrzymują pozostałych, a raport błędów można pobrać.

**Poza zakresem:**
- cofanie wykonanego importu;
- kreator mapowania kolumn;
- XLSX;
- eksporty i importy cykliczne;
- import z adresu URL;
- import zdjęć;
- usuwanie produktów i wariantów importem;
- import innych danych niż produkty, ceny i stany.

## Kontekst (sprawdzony w kodzie)

- **Format pliku.** UTF-8 z BOM, `;`, CRLF i ochrona przed formułami są w `CsvFormat`, a strumieniowy odczyt
  z numerami wierszy w `CsvFile`: jeden mechanizm formatu (reguły F1–F4 niżej).
- **Transport `jobs`.** Ma go tylko krok skanu reindeksacji kategorii (`ReindexCategoryBatch`: do 5000 produktów na krok,
  zapis paczek idzie na `indexing`; zdarzenie rzadkie).
  - Konsumuje go `worker-jobs` (W1: osobny Deployment, prod 2 repliki, lokalnie 1), osobno od `worker-payments`
    (`payment_simulator`) i `worker-scheduled` (`scheduled`, `promotions`).
  - `docs/features/async-indexing/spec.md` celowo nie dał minutowej finalizacji przebudowy na `jobs`, bo wstrzymałaby
    webhooki, wygaszanie zamówień i granice promocji. Z tego samego powodu długie partie CSV nie mogą dzielić procesu
    z tymi kolejkami (decyzja W).
- **Garage.**
  - API używa `app.s3_client` (AsyncAws) i Flysystem (`product_images.storage`, `sitemap.storage`).
  - Buckety zakłada `garage-init`, w compose przez `infra/garage/init.sh`, w chartcie przez `files/garage-init.sh`
    (warianty `-test`).
  - Pliki eksportów leżą w buckecie `exports` i wychodzą tylko adresem podpisanym (`app.s3_public_presigner`, host
    `files.<domena>`, S1–S5). Obraz to `dxflrs/garage:v2.4.0`.
- **Uprawnienia.**
  - Uprawnienia są kluczami `PermissionCatalog` (`#[IsGranted]`, `PermissionVoter`); pracownik dostaje je z ról i uprawnień
    indywidualnych (`docs/features/staff-rbac/spec.md`). Panel ma ręczną kopię reguł w
    `apps/admin/src/auth/permissions.ts`, opartą na rolach z `GET /api/v1/admin/me`.
  - Eksport ma klucze `catalog.products.export`, `pricing.prices.export`, `inventory.stock.export`, `orders.export`,
    `customers.export`, `returns.export`, `finance.refunds.export`, `marketing.promotions.export` i
    `marketing.discount_codes.export` (U1, U2); eksport opinii wymaga `catalog.reviews.moderate`.
- **Komendy do ponownego użycia.**
  - `CreateProduct` i `EditProduct` (Catalog). `EditProduct` jest zapisem całości i podnosi wersję oraz publikuje
    `ProductChanged` także bez zmiany danych.
  - `SetVariantPrice::byStaff` (Pricing): ta sama cena brutto nic nie zmienia.
  - `CorrectStock::byStaff` z powodem `inventory_count` (Inventory): ten sam stan nic nie zmienia.
  - `CreateProduct` odmawia w czasie przebudowy indeksu (`SearchIndexRebuildRunning`).
- **Katalog.**
  - SKU wariantu jest opcjonalne, unikalne w całym katalogu, zapisane wielkimi literami (`Sku`, do 40 znaków).
  - Produkt ma najwyżej 2 osie i 100 wariantów. Slug produktu nie jest zapisany (liczy go API z nazwy,
    `docs/features/storefront-urls/spec.md`), więc nie ma go w plikach.
  - Slug kategorii jest unikalny wśród rodzeństwa, więc kategorię jednoznacznie wskazuje ścieżka slugów
    (`CategorySlugPath`).
  - Klasa podatkowa to kod `TaxClassCode`, a status to `draft` albo `published`. Cena brutto to co najmniej 1 grosz.
- **Gridy panelu.** Wszystkie listy stronicują kursorem z `id` jako ostatnim kluczem.
  - Produkty, ceny i stany czytają Elasticsearch z `search_after`, z awaryjną ścieżką w bazie.
  - Pozostałe listy czytają PostgreSQL.
  - PIT (`point_in_time`) nie jest dziś nigdzie używany.

## Wymagania: wspólny format pliku

Jeden mechanizm zapisu i odczytu, wspólny dla każdego eksportu, importu, szablonu i raportu błędów: `CsvFormat`
(`App\Shared\Infrastructure\Csv`, zapis wiersza) i `CsvFile` (odczyt pliku). Natywne `fputcsv`/`fgetcsv` PHP, bez
biblioteki. To jedyny kod zapisu i odczytu CSV.

| # | Wymaganie | Sprawdza |
|---|---|---|
| F1 | UTF-8 z BOM (Excel rozpoznaje kodowanie), separator `;` (polski Excel), cudzysłów `"` podwajany wewnątrz pola, bez znaku ucieczki, koniec wiersza CRLF. Pole z separatorem, cudzysłowem, spacją albo końcem wiersza jest w cudzysłowie, więc opis wielowierszowy zostaje jedną komórką. | `CsvFormatTest`, `ProductExportSourceTest` |
| F2 | Ochrona przed wstrzyknięciem formuły: tekst zaczynający się od `=`, `+`, `-`, `@`, tabulatora, CR albo ich odpowiedników pełnej szerokości dostaje na początku apostrof. Liczby (cena, stan) są zapisywane jako liczby, bez apostrofu. Odczyt (`CsvFile`) zdejmuje ten apostrof, więc plik z eksportu wraca bez zmian. | `CsvFormatTest`, `CsvFileTest` |
| F3 | Odczyt bierze kolumny po nazwie (bez względu na wielkość liter i spacje na brzegach, w dowolnej kolejności). Brak wymaganej kolumny, kolumna dwa razy w nagłówku, wiersz o innej liczbie komórek niż nagłówek, tekst spoza UTF-8 i pusty plik odrzucają plik z polskim komunikatem; plik z przecinkami zamiast średników dostaje podpowiedź separatora. Nieznane kolumny: F5. | `CsvFileTest` |
| F4 | Wiersz ma numer jak w arkuszu: nagłówek to wiersz 1, pusty wiersz też ma numer (i jest pomijany), komórka z końcem wiersza nie zmienia numeracji. Ten numer podają błędy odczytu. | `CsvFileTest` |
| F5 | Dla importu nieznana kolumna w nagłówku to błąd pliku z nazwą kolumny. Wyjątkiem są kolumny opisowe szablonu danego typu (lista w W8), które import pomija. Dzięki temu plik z eksportu wraca bez zmian, a literówka w nazwie kolumny nie znika po cichu. | `CsvFileTest`, testy nagłówków importu |
| F6 | Zapis i odczyt idą strumieniem: zapis pliku w Garage częściami (multipart upload), odczyt zakresami bajtów (`Range`) od zapisanego przesunięcia. Pamięć procesu zależy od partii, nie od pliku. | test partii z plikiem większym niż limit pamięci workera |

## Wymagania: eksport

| # | Wymaganie | Sprawdza |
|---|---|---|
| E1 | Każdy grid z tabeli „Gridy i kolumny” ma „Eksportuj CSV”. `POST /api/v1/admin/exports` z `{type, filters}` przyjmuje filtry i wyszukiwanie grida z jego regułami i komunikatami (zły filtr to 400 albo 422 przed założeniem zadania, nieznana kategoria 404). Odpowiedź 202 zwraca zadanie. Nowy grid bez definicji eksportu nie przechodzi testu kompletności (lista tras list panelu wobec rejestru definicji).<br>**Eksport ma każdy filtr i wyszukiwanie listy, z której się go uruchamia** (eksport cen: lista produktów), i stosuje je do wierszy tym samym zapytaniem co lista; sort, stronicowanie i rozmiar miniatur siatki (`imageSize`) nie są filtrami. Nowy filtr listy wchodzi w tym samym PR do jej eksportu (klasa filtrów, źródło, opis filtrów po polsku) i do filtrów przycisku eksportu w panelu; eksportu nie wyłącza się ani nie opisuje komunikatem, że pomija filtr. Test kompletności porównuje parametry listy z filtrami eksportu. | `ExportsEndpointTest`, `InputContractTest`, `ExportDefinitionsCompletenessTest` |
| E2 | Plik obejmuje wszystkie rekordy pasujące do filtrów, bez limitu wierszy. Limity techniczne (rozmiar partii, czas zapytania partii, miejsce na pliki) są parametrami konfiguracji z wartościami z sekcji „Pomiar” (wyprowadzenie, bez pomiaru na `medium`). | test integracyjny eksportu większego niż jedna partia, pomiar |
| E3 | Kolumny każdego grida są jawną definicją w kodzie modułu (nagłówek, kolejność, format wartości) i są opisane w tej specyfikacji. Eksport nie zależy od tego, które kolumny widać na ekranie. | `Export*DefinitionTest` |
| E4 | **Spójność, PostgreSQL.** Partie czyta keyset po stabilnym, niezmiennym kluczu: sort grida, jeśli jego klucze są niezmienne (np. `placed_at, id` zamówień), w przeciwnym razie `id`. Każda partia ma granicę czasu `created_at <= started_at`, gdzie `started_at` to `now()` bazy przy pierwszej partii. Rekord utworzony po rozpoczęciu nie trafia do pliku, z dokładnością do sekundy: kolumny czasu są `timestamp(0)`, które PostgreSQL zaokrągla, więc rekord utworzony do pół sekundy po starcie może się w pliku znaleźć. Zmiana istniejącego rekordu może się pojawić, jeśli partia czyta go później. Nie ma długiej transakcji, blokady tabeli ani kopii danych. | `Export*SourceTest` (rekord dodany między partiami nie trafia do pliku, zmieniony trafia raz) |
| E5 | **Spójność, Elasticsearch** (produkty, ceny, stany). Point in Time otwarty przy pierwszej partii, `search_after` po kluczach sortu z dołączonym `_shard_doc`, `keep_alive` przedłużany każdą partią, PIT zamykany na końcu, przy anulowaniu i przy błędzie. Wygasły PIT albo indeks usunięty przebudową (`deletePrevious`) kończy zadanie jako nieudane z komunikatem „Eksport przerwany: migawka indeksu wygasła albo indeks został przebudowany. Uruchom eksport ponownie.”. Ceny i stany wariantów z migawki czyta partia z bazy (mogą być nowsze niż migawka). Niedostępny indeks: ponowienia transportu, potem „nieudany” (bez ścieżki awaryjnej w bazie). | `ProductExportSourceTest`, `PriceExportSourceTest`, `StockExportSourceTest` na indeksie testowym |
| E6 | Kolejność wierszy: kolejność klucza z E4 i E5. Sort po zmiennym polu nie jest gwarantowany, co właściciel zaakceptował. | test źródeł |
| E7 | **Partia eksportu z lease** (wzór `DbalNotificationLedger`, bez blokady na czas pracy): (1) krótka transakcja blokuje wiersz zadania, sprawdza status i `next_batch`, a gdy lease innej kopii jeszcze trwa albo partia jest nieaktualna, kończy bez skutku; inaczej zapisuje `claim_token` i `claimed_until` = teraz + 240 s (mniej niż `redeliver_timeout` 300 s) i zatwierdza; (2) poza transakcją czyta rekordy stronami po 500 do rozmiaru części 8 MiB (poza ostatnią; „Pomiar”), po każdej stronie przedłuża lease warunkowym `UPDATE` przy zgodnym `claim_token` (utracony lease albo anulowanie kończy partię bez wysłania części) i wysyła część multipart pod numerem partii; (3) krótka transakcja zapisuje ETag, kursor, liczbę wierszy i `next_batch + 1` tylko przy zgodnym `claim_token` i wysyła następną partię. Część 1 zawsze zawiera BOM i nagłówek, więc eksport bez trafień daje plik z samym nagłówkiem. Ostatnia partia (źródło skończyło się przed rozmiarem części) kończy upload (`CompleteMultipartUpload`) i ustawia „zakończony”. Partia, która nie przeczytała żadnego rekordu (poprzednia część skończyła się równo z danymi), nie wysyła części, bo Garage odrzuca część 0 B, tylko kończy upload dotychczasowymi częściami. Anulowanie i usunięcie czekają najwyżej na krótką transakcję (1) albo (3), nie na partię. | `ExportBatchHandlerTest` (druga kopia partii pod żywym lease, kopia po wygaśnięciu lease, anulowanie w trakcie partii i między stronami) |
| E8 | Zadanie eksportu ma pola: typ, autor (id i nazwa z tokena), utworzono, rozpoczęto, zakończono, filtry (zapisane i pokazywane po polsku), status, liczbę wierszy, rozmiar pliku, komunikat błędu i wygaśnięcie (utworzono + 1 rok). Postęp to liczba zapisanych wierszy. Liczba wszystkich pasujących rekordów nie jest liczona, bo `COUNT` przy 10 mln jest kosztowny, a liczniki list liczą najwyżej do 10 000. | `ExportJsonTest` |
| E9 | Statusy: oczekujący, w trakcie, zakończony, nieudany, anulowany. Anulować można zadanie oczekujące i w trakcie (`POST …/exports/{id}/cancel`, autor albo pracownik z `system.transfers.manage_all`). Następna partia widzi status, przerywa multipart upload (`AbortMultipartUpload`) i zamyka PIT. Wiadomość, która wyczerpała ponowienia, ustawia „nieudany” z polskim komunikatem (listener `WorkerMessageFailedEvent` bez ponowienia), przerywa upload i zamyka PIT. „Ponów” zakłada nowe zadanie z tymi samymi filtrami. | `ExportLifecycleTest`, test z wymuszonym błędem partii |
| E10 | **Pobranie adresem podpisanym** (decyzja D5, wymagania S1–S6): `POST /api/v1/admin/exports/{id}/download` (autor albo administrator, z uprawnieniem eksportu tego typu sprawdzanym w chwili żądania) zapisuje wpis audytu i zwraca adres GET obiektu w buckecie `exports` ważny 60 s, bez parametrów `response-*` (Garage v2.4.0 je pomija, „Pomiar”). Nazwę pliku (`attachment; filename="produkty-2026-12-07-1530.csv"`, czas polski), `Content-Type: text/csv; charset=utf-8` i `Cache-Control: no-store` obiekt dostaje jako metadane przy `CreateMultipartUpload`, a Garage oddaje je w odpowiedzi GET. Plik nie przechodzi przez PHP. | `DownloadExportEndpointTest`, `AdminRouteAccessTest` |

### Gridy i kolumny

Kolumny istniejących eksportów zostają, z wyjątkiem produktów. Eksport produktów ma format importu produktów (I5), więc
plik z eksportu, poprawiony w arkuszu, wraca importem.

| Grid (`type`) | Źródło i klucz partii | Kolumny |
|---|---|---|
| Produkty (`products`) | ES, PIT, `id`; wszystkie filtry listy, także dostępność, cena od–do i marki (wartość filtra to tekst, więc marki idą w jednym, po jednej w linii); pola produktów i wariantów z bazy partią | `kod_produktu;nazwa;marka;krotki_opis;opis;status;klasa_podatkowa;kategoria_glowna;kategorie_dodatkowe;parametr_1_nazwa;parametr_1_wartosc;…;parametr_30_nazwa;parametr_30_wartosc;os_1;wartosc_1;os_2;wartosc_2;sku;ean;id_produktu;id_wariantu` (I5), wiersz na wariant; produkt bez wariantów to jeden wiersz z pustymi kolumnami wariantu |
| Ceny (`prices`) | ES, PIT, `id` produktu, warianty w kolejności produktu; filtry listy produktów: `q`, `category`, `status`, `images`, `availability`, `priceMin`, `priceMax`, `brand` (marki po jednej w linii) | `sku;produkt;wariant;cena_brutto;id_wariantu` |
| Stany (`stock`) | ES, PIT; z filtrem `level` PostgreSQL po `id` produktu, bez granicy czasu (rekordy stanów nie mają chwili utworzenia) | `sku;produkt;wariant;magazyn;stan_fizyczny;id_wariantu`: wiersz na SKU i magazyn (każdy magazyn albo, z filtrem `warehouseId` listy, tylko ten; `0` bez stanu w nim), format importu stanów (I8), więc plik wraca do importu; wariant bez SKU nie ma wiersza. Strona eksportu czyta limit partii podzielony przez liczbę magazynów, więc liczba wierszy partii nie rośnie z magazynami. Lista w panelu pokazuje sumy (`warehouses/spec.md`, D5). |
| Zamówienia (`orders`) | PG, `placed_at, id` (kierunek sortu grida, jeśli to `placedAt`; inaczej `-placedAt`); z filtrem zwrotów też `placed_at, id` malejąco (indeks częściowy oczekujących płatności; najbliższy termin zmienia się po wykonaniu jednej z płatności zamówienia); granica czasu `placed_at` ≤ start zadania, „po terminie” względem startu | `numer;zlozone;status;email;klient;wartosc_brutto;waluta;sztuk;zwrot_kwota;zwrot_termin;id_zamowienia` (`zwrot_*`: suma oczekujących płatności do zwrotu i najbliższy termin) |
| Klienci (`customers`) | PG, `id` klienta (każdy sort listy zmienia nowe zamówienie), granica czasu `first_order_at` (tabela nie ma `created_at`); filtr: wyszukiwanie listy | `email;klient;zamowienia;wplacono;waluta;ostatnie_zamowienie;id_klienta` |
| Wpłaty do zwrotu (`payment_refunds`) | PG, klucz sortu listy stanu: do wykonania `refund_required_at, id`, wykonane `refund_completed_at, id` malejąco (obie chwile ustawiane raz); granica czasu `refund_required_at` (zwrot nie ma osobnego wiersza ani `created_at`) | `zamowienie;dostawca;kwota;waluta;powod;do_zwrotu_od;wykonany;id_zwrotu` (`id_zwrotu` to id płatności) |
| Zgłoszenia (`return_requests`) | PG, klucz sortu listy: kolejka oczekujących `submitted_at, id` rosnąco, inaczej malejąco (chwila ustawiana raz; rozpatrzenie zmienia tylko status), indeksy `(status, submitted_at, id)` i `(submitted_at, id)`; granica czasu `submitted_at` ≤ start zadania; filtry: status, rodzaj, numer i klient (`customerId`) listy | `zamowienie;numer;rodzaj;powod;sztuk;status;zgloszone;rozpatrzone;id_zgloszenia` (`numer`: `{numer zamówienia}/{kolejny}` jak w panelu; `rodzaj`, `powod`, `status`: polskie nazwy z panelu) |
| Opinie (`reviews`) | PG, `id` malejąco (UUIDv7 nadany przy pierwszym zapisie opinii i niezmienny; chwila ostatniego zapisu, klucz sortu listy, zmienia się z każdą edycją klienta), klucz główny; granica czasu: chwila z `id` ≤ start zadania; filtry: status i produkt (`productId`) listy; eksportuje, kto ma `catalog.reviews.moderate` | `produkt;ocena;tresc;autor;status;napisana;id_produktu;id_opinii` (`status`: polska nazwa z panelu, `napisana`: ostatni zapis klienta) |
| Promocje (`promotions`) | PG, `id`, granica czasu `created_at`; status liczony na chwilę startu | `nazwa;rodzaj;obnizka;kategoria;minimum_zamowienia;poczatek;koniec;status;warianty;id_promocji` (`rodzaj`: `Katalogowa` albo `Koszykowa`; `obnizka`: `10%`, kwota z `zł` albo `Darmowa dostawa`; `kategoria`: nazwa kategorii promocji kategorii; `minimum_zamowienia`: tylko koszykowa) |
| Kody rabatowe (`discount_codes`) | PG, `id`, granica czasu `created_at`; status liczony na chwilę startu | `kod;rabat;minimum;poczatek;koniec;uzycia;limit_uzyc;status;id_kodu` (`rabat`: `10%` albo kwota bez waluty) |
| Magazyny (`warehouses`) | PG, `id`; bez granicy czasu (magazyn nie ma `created_at` i nigdy nie jest usuwany); bez filtrów | `kod;nazwa;priorytet;ulica;kod_pocztowy;miejscowosc;osoba_kontaktowa;email;telefon;id_magazynu` |

Eksport cen nie ma osobnego ekranu: w panelu to drugi przycisk „Eksportuj ceny” na liście produktów (`/products`), który
przekazuje te same filtry co „Eksportuj CSV” tej listy.

Sort grida produktów, cen i stanów jest przyjmowany i nie zmienia kolejności (klucz `id`). Brak ceny albo stanu wariantu
to puste komórki.

Drzewo kategorii i pulpit nie są gridami i nie mają eksportu.

## Wymagania: import

| # | Wymaganie | Sprawdza |
|---|---|---|
| I1 | **Wysyłanie z przeglądarki prosto do Garage** (decyzja D7, wymagania S1–S6):<br>1. `POST /api/v1/admin/imports` z `{type, fileName, size}` (`products`, `prices`, `stock`) sprawdza uprawnienie, limit rozmiaru i liczbę zadań, zakłada zadanie „oczekujący”, inicjuje multipart upload w buckecie `imports` i zwraca rozmiar części i ich liczbę.<br>2. `POST …/imports/{id}/parts` z numerami części (od 1 do ich liczby z kroku 1) i ich SHA-256 (base64) zwraca adresy `PUT` ważne 60 s, podpisane z nagłówkiem `x-amz-checksum-sha256`, więc Garage odrzuca część o innej treści. Panel wysyła 3 części równolegle, pokazuje postęp i ponawia część, której wysłanie zawiodło albo której adres wygasł, prosząc o nowy adres (najwyżej 3 próby części; potem anuluje zadanie i pokazuje błąd).<br>3. `POST …/imports/{id}/complete` z listą `{numer, ETag}` kończy upload (`CompleteMultipartUpload`), porównuje rozmiar obiektu z zadeklarowanym i synchronicznie czyta pierwsze bajty (`Range`): kodowanie, separator i nagłówek (brak wymaganej kolumny, nieznana kolumna (F5), powtórzona, kolumna zależna bez pary). Błąd to 422 z polskim komunikatem, a plik jest usuwany. Bez błędu startuje walidacja.<br>Anulowanie w trakcie wysyłania (`POST …/cancel`) przerywa upload (`AbortMultipartUpload`). Zadanie bez `complete` przez 24 h dostaje „anulowany”, a jego upload sprząta purge (R2). Rozmiar części i limity pliku są w „Pomiar” (część najwyżej 100 MB przez limit żądania Cloudflare). | `ImportsEndpointTest`, `GarageImportFilesTest`, `TransfersPurgeCommandTest`, `ImportForm.test.ts`, `InputContractTest` (`BackofficeTextRows`), E2E `csv-transfer.spec.ts` |
| I2 | Statusy: oczekujący, walidacja, oczekujący na zatwierdzenie, w trakcie, zakończony, zakończony z błędami, nieudany, anulowany. Walidacja i wykonanie to dwa przebiegi łańcucha partii na `jobs`, każdy czyta plik z Garage zakresami od zapisanego przesunięcia bajtów i numeru wiersza (F6). | `ImportsEndpointTest`, `ImportBatchHandlerTest` |
| I3 | Walidacja sprawdza każdy wiersz tymi samymi regułami co komendy (value objecty domeny i odczyty: istnienie SKU, kodu produktu, kategorii, magazynu, klasy podatkowej) i zapisuje błędy (wiersz, kolumna, przyczyna po polsku). Podsumowanie przed zatwierdzeniem zawiera:<br>- liczbę wszystkich, poprawnych i błędnych wierszy;<br>- dla produktów: nowe, zmienione, bez zmian;<br>- dla cen i stanów: zmienione, bez zmian.<br>Liczniki nowe, zmienione i bez zmian są jednostkami (wiersz albo wiersze jednego produktu). Zatwierdzenie je zeruje, a wykonanie dolicza w nich wynik faktycznego zapisu każdej jednostki (I11), więc po zakończeniu mówią, co import zrobił, a nie co przewidziała walidacja. | `ImportsEndpointTest`, `ImportBatchHandlerTest` |
| I4 | Zatwierdza autor albo pracownik z `system.transfers.manage_all`, obaj z uprawnieniem importu tego typu (`POST …/imports/{id}/approve`). Zadanie niezatwierdzone przez 7 dni dostaje status „anulowany”. Wykonanie sprawdza każdy wiersz ponownie (dane mogły się zmienić od walidacji). Błąd wiersza trafia do raportu i nie zatrzymuje innych. Koniec to „zakończony” albo „zakończony z błędami”. Plik z samymi błędnymi wierszami można zatwierdzić i nic nie zmieni (podsumowanie to pokazuje). | `ImportsEndpointTest`, `TransfersPurgeCommandTest`, `ImportsView.test.ts`, `AdminRouteAccessTest` |
| I5 | **Format produktów: wiersz na wariant**, wzorem Shopify (research niżej).<br>Pola produktu powtarzają się w każdym wierszu wariantu. Wiersze jednego produktu idą kolejno, a różnica pola produktu między nimi to błąd wszystkich wierszy produktu.<br>Kolumny:<br>- `kod_produktu`: `product_code`, klucz produktu, wymagany (K1–K4);<br>- `nazwa`, `marka`, `krotki_opis`, `opis`;<br>- `status`: `szkic` albo `opublikowany`;<br>- `klasa_podatkowa`: kod `TaxClassCode`;<br>- `kategoria_glowna`: ścieżka slugów, np. `odziez/koszulki`;<br>- `kategorie_dodatkowe`: ścieżki rozdzielone `\|`;<br>- `parametr_N_nazwa` i `parametr_N_wartosc`, N = 1…30;<br>- `os_1`, `wartosc_1`, `os_2`, `wartosc_2`;<br>- `sku`: wymagane, klucz wariantu;<br>- `ean`.<br><br>Kolumny opisowe eksportu pomijane przy imporcie: `id_produktu`, `id_wariantu`. | `ProductImportRowTest`, test powrotu eksport → import bez zmian |
| I6 | **Tożsamość produktów:** istniejący `kod_produktu` zmienia ten produkt, nieznany zakłada nowy z tym kodem; wariant to SKU (porównanie po normalizacji `Sku`): SKU tego produktu zmienia wariant, nieznane SKU dodaje wariant, SKU innego produktu to błąd wiersza; wariantów nieobecnych w pliku import nie rusza. Zmiana osi istniejącego produktu albo wariantu bez SKU nie jest możliwa (błąd z podpowiedzią formularza). **Jedna komenda na produkt** (decyzja D6): nowa komenda Catalog `ImportProduct` w jednej transakcji zakłada albo zmienia produkt razem ze statusem (reguły `publish()`, w tym wymóg zdjęcia przy `opublikowany`), przyjmuje identyfikatory produktu i nowych wariantów od wołającego (UUIDv5 z id importu, kodu produktu i SKU) i nie sprawdza w storage zdjęć, których nie zmienia. Reguły są w agregacie `Product` (`create`, `edit`, `publish`, `unpublish`), a handlery `CreateProduct`, `EditProduct` i `ImportProduct` dzielą budowanie wejścia (`ProductInput`) i sprawdzenia kategorii i SKU: bez kopii logiki domeny. Błąd dowolnego wiersza produktu to błąd wszystkich jego wierszy i produkt zostaje bez zmian; wynik to najwyżej jedno zdarzenie zmiany na produkt. | `ImportProductHandlerTest`, `ProductImportApplierTest` |
| I7 | **Ceny.** Kolumny `sku;cena_brutto`. Kolumny opisowe `produkt`, `wariant`, `id_wariantu` są pomijane. `SetVariantPrice::byStaff` z wersją odczytaną tuż przed zapisem i autorem importu (historia zmian ceny). Ostatni zapis wygrywa. Cena w aktywnej promocji (`PriceLockedByPromotion`) to błąd wiersza. | `ImportsEndpointTest` |
| I8 | **Stany (po #684).** Kolumny `sku;magazyn;stan_fizyczny`, gdzie `magazyn` to kod magazynu. Kolumny opisowe `produkt`, `wariant`, `id_wariantu` są pomijane. `CorrectStock::byStaff` z powodem `inventory_count`, magazynem i notatką „Import CSV <id>”. Stan poniżej zarezerwowanych (`CorrectionBelowReserved`) to błąd wiersza. | `StockImportApplierTest` |
| I9 | **Import częściowy.**<br>- Brak kolumny: pole zostaje bez zmian.<br>- Komórka z wartością: aktualizacja.<br>- Pusta komórka czyści pole opcjonalne (`marka`, `krotki_opis`, `opis`, `ean`, `kategorie_dodatkowe`).<br>- Pusta komórka pola wymaganego (`produkt`, `sku`, `nazwa`, `status`, `klasa_podatkowa`, `kategoria_glowna`, `cena_brutto`, `magazyn`, `stan_fizyczny`) to błąd. Wyjątek: pusty `sku` w wierszu istniejącego produktu to wariant bez SKU, którego import nie zmienia (D2). Przy nowym produkcie brak kolumny wymaganej do założenia to błąd wiersza.<br>- Parametry są grupą: jeśli plik ma kolumny `parametr_*`, lista parametrów produktu to niepuste pary z pliku w kolejności N (puste pary pomija). Bez tych kolumn lista zostaje.<br>- Kolumna zależna bez pary (`wartosc_1` bez `os_1`, `parametr_3_nazwa` bez `parametr_3_wartosc`) to błąd pliku (I1).<br>- `0` jest wartością, nie pustym polem: stan 0 jest poprawny, a cena 0 to błąd zakresu ceny.<br>- Spacje na brzegach i reguły tekstów są jak w API (T1–T3). | `PartialImportTest` (tabela przypadków) |
| I10 | **Bez zbędnych zapisów.** Komenda importu porównuje w swojej transakcji stan docelowy z bieżącym i nic nie zapisuje, gdy nic się nie zmienia: brak zapisu, zdarzenia i reindeksacji. Zmiana pól i publikacja jednego produktu dają jedno zdarzenie zmiany. Komenda dostaje wersję odczytaną tuż przed zapisem; konflikt wersji jest ponawiany raz po ponownym odczycie, potem jest błędem wiersza. | `ProductImportApplierTest` (plik bez zmian nie zmienia wersji ani nie publikuje zdarzeń) |
| I11 | **Partia wykonania.** Najpierw odczyt zadania: partia nieaktualna albo zadanie anulowane kończy bez skutku. Potem dla każdej jednostki (produkt, czyli kolejne wiersze jednego kodu produktu; wiersz ceny; wiersz stanu) jedna transakcja: blokada wiersza zadania, sprawdzenie statusu i `row_number`, komenda modułu zagnieżdżonym dispatchem (wzór `PlaceOrder`), przesunięcie `byte_offset`, `row_number` i liczników. Błąd domeny wycofuje tę transakcję, a druga zapisuje błąd jednostki i przesunięcie. Postęp i skutek są więc zapisane razem: ponowienie i stara kopia wiadomości zaczynają od pierwszej niezastosowanej jednostki, bez drugiego wpisu historii ceny ani ruchu stanu, także gdy dane zmieniły się w międzyczasie. Anulowanie zatrzymuje partię przed następną jednostką. Blokada wiersza zadania trwa jedną jednostkę (kolejność blokad: zadanie, potem dane modułu; inne zapisy nie blokują zadania). Gdy kolejki zdarzeń przekraczają budżet (W3), partia odsyła się z opóźnieniem 60 s bez postępu; gdy trwa przebudowa indeksu (`SearchIndexRebuildRunning` przy zakładaniu produktu), odsyła się tak samo od jednostki, której nie mogła zastosować (`ImportUnitPostponed`). | `ImportBatchHandlerTest` (stara kopia, kopia po wygaśnięciu lease, anulowanie w trakcie, ponowienie po błędzie) |
| I12 | **Duplikaty w pliku.** Ten sam `kod_produktu` w niekolejnych wierszach i to samo SKU (albo SKU i magazyn) w dwóch wierszach to błąd obu wystąpień. Sprawdza go tabela kluczy importu (`backoffice_import_key`, klucz główny `(import_id, key)`, `INSERT … ON CONFLICT DO NOTHING` partiami), usuwana po zakończeniu importu. To indeks unikalności, nie kopia danych. | `ImportBatchHandlerTest` |
| I13 | **Raport błędów:** `wiersz;kolumna;przyczyna`, po wierszu na komórkę z błędem, w kolejności wierszy; kilka przyczyn tej samej komórki (np. nieznane SKU, które się powtarza) stoi w jednej linii. Zapisują się błędy walidacji i wykonania. Powstaje w Garage po zakończeniu przebiegu z tabeli błędów (`backoffice_import_error`), która potem jest czyszczona. Pobranie: `POST …/imports/{id}/errors/download` jak E10. | `ImportsEndpointTest`, `GarageImportFilesTest` |
| I14 | **Szablony:** `GET /api/v1/admin/imports/templates/{type}` zwraca plik z nagłówkiem i przykładem: jeden wiersz, a dla produktów dwa wiersze (dwa warianty jednego produktu z dwiema parami parametrów, w kategorii z `make seed`), więc szablon importuje się bez zmian. Szablony są w kodzie, wspólnym formatem. | `ImportsEndpointTest` (szablon przechodzi walidację nagłówka), `ProductImportApplierTest` (szablon produktów przechodzi walidację) |
| I15 | **Anulowanie:** zadanie przed zakończeniem (`POST …/imports/{id}/cancel`, autor albo pracownik z `system.transfers.manage_all`) przerywa się na następnej partii. Zastosowane wiersze zostają, a podsumowanie podaje ich liczbę. | `ImportsEndpointTest`, `ImportBatchHandlerTest` |

## Wymagania: panel

| # | Wymaganie | Sprawdza |
|---|---|---|
| P1 | „Eksportuj CSV” na gridzie (z uprawnieniem eksportu tego typu) zakłada zadanie z bieżącymi filtrami i wyszukiwaniem z adresu listy. Komunikat „Eksport dodany do kolejki” w `aria-live` zawiera link do zakładki „Eksporty”. Przycisk ma `aria-disabled` na czas żądania. | `CsvExportButton.test.ts`, widoki gridów |
| P2 | Zakładka „Eksporty” to grid wzorcem list panelu (kursor, stany loading, empty i error, 375 px). Kolumny: typ, autor, data, filtry, status, postęp (wiersze), liczba rekordów, akcje: pobierz, anuluj, ponów, usuń, a u administratora także „Historia pobrań” (okno z audytem S5). Zadania w toku odświeżają się co kilka sekund, aż wszystkie widoczne będą zakończone. Pracownik widzi własne zadania, a administrator wszystkie (filtr „Autor”). Filtry „Typ” (typy, które pracownik może widzieć) i „Status” to parametry `type` i `status` tego samego zapytania listy, bez nowego indeksu: historia zadań jest mała (retencja S4). Te same filtry ma P3. Pod typem jest nazwa pliku, a data idzie w kolumnie `DateTimeCell`. | `ExportsView.test.ts`, `e2e/tests/csv-transfer.spec.ts` |
| P3 | Zakładka „Importy”: grid jak P2 (typ, autor, data, status, postęp, wszystkie, poprawne i błędne wiersze, akcje: zatwierdź, anuluj, raport błędów, usuń, a u administratora także „Historia operacji”: okno z audytem S5) oraz „Nowy import”: wybór typu, pobranie szablonu, wybór pliku, błędy nagłówka przy polu pliku (fokus na błędzie). Plik wybiera się w strefie upuszczania wzorca (Paces „File Uploads”): przeciągnięcie albo „Wybierz plik” prowadzą do tego samego pola. Pod statusem zakończonego importu jest wynik wykonania („Zapisano N · błędne M”), osobny od wyniku walidacji, oraz „zatwierdził X · zakończono GG:MM”. Widok zadania pokazuje podsumowanie walidacji przed zatwierdzeniem (`ConfirmDialog`). | `ImportsView.test.ts`, `ImportForm.test.ts`, E2E |
| P4 | Menu „Eksporty” i „Importy” widzą pracownicy z co najmniej jednym uprawnieniem eksportu albo importu. Akcje są ukryte bez uprawnienia, a API i tak sprawdza je samo (U1). | `permissions.test.ts`, `AdminRouteAccessTest` |

## Wymagania: uprawnienia

| # | Wymaganie | Sprawdza |
|---|---|---|
| U1 | Klucze uprawnień typów zadań w `PermissionCatalog`: `catalog.products.export`, `pricing.prices.export`, `inventory.stock.export`, `orders.export`, `customers.export`, `returns.export`, `finance.refunds.export`, `marketing.promotions.export`, `marketing.discount_codes.export` oraz `catalog.products.import`, `pricing.prices.import`, `inventory.stock.import`. Panel dostaje te same reguły w `permissions.ts` (jedna kopia, jak dziś). | `AdminRouteAccessTest` |
| U2 | Uprawnienia typów zadań. Eksport: produkty `catalog.products.export`, ceny `pricing.prices.export`, stany i magazyny `inventory.stock.export`, zamówienia `orders.export`, klienci `customers.export`, zgłoszenia zwrotów `returns.export`, zwroty płatności `finance.refunds.export`, promocje `marketing.promotions.export`, kody rabatowe `marketing.discount_codes.export`, opinie `catalog.reviews.moderate` (kto moderuje).<br><br>Import wymaga uprawnienia, które zmienia te dane: produkty `catalog.products.import`, ceny `pricing.prices.import`, stany `inventory.stock.import`.<br><br>Nowy eksport i import sprawdzają uprawnienie typu z treści przed jej walidacją (`TransferTypeVoter`): typ bez uprawnienia to 403 niezależnie od reszty treści; brak typu, typ nieznany albo treść, która się nie parsuje, to 403 dla pracownika bez uprawnienia żadnego typu, a dla pozostałych odpowiedź walidacji (400, 415, 422). | `AdminRouteAccessTest`, `ExportsEndpointTest`, `ImportsEndpointTest` |
| U3 | Każdy endpoint zadań (lista, szczegóły, plik, raport, anulowanie, zatwierdzenie, usunięcie) sprawdza uprawnienie typu zadania w chwili żądania oraz własność (autor albo pracownik z `system.transfers.view_all` w typach, do których ma uprawnienie). Cudze zadanie `view_all` pozwala tylko czytać (lista, szczegóły, plik, raport, audyt); dosłanie i zakończenie pliku, zatwierdzenie, anulowanie i usunięcie cudzego zadania wymagają `system.transfers.manage_all` (403 bez niego), a odpowiedź zadania ma flagę `canManage`, według której panel pokazuje te akcje. Pracownik, który stracił uprawnienie, nie pobierze swojego starego eksportu. Lista zadań zwraca tylko typy, do których pracownik ma uprawnienie. Obce i nieznane zadanie to 404 (bez ujawniania istnienia). | `ExportsEndpointTest`, `ImportsEndpointTest` |

## Wymagania: dostęp przeglądarki do Garage (D5, D7)

| # | Wymaganie | Sprawdza |
|---|---|---|
| S1 | **Host plików:** S3 API Garage (port 3900) jest dostępne z przeglądarki pod `files.<domena>` (ingress Traefika z listą adresów Cloudflare jak inne hosty, certyfikat `*.<domena>`, rekord DNS z proxy Cloudflare zakłada użytkownik według runbooka). Lokalnie i w CI port S3 jest wystawiony na hosta (`GARAGE_S3_PUBLIC_URL` w `.env` worktree). API podpisuje adresy dla tego publicznego adresu osobnym klientem (`app.s3_public_presigner`, AsyncAws `S3Client::presign`), a z Garage rozmawia nadal adresem wewnętrznym. Port administracyjny Garage nie jest wystawiony. | test chartu, `make -C infra/k8s check`, E2E |
| S2 | **Tylko podpisane żądania:** buckety są prywatne, bez website i bez publicznego odczytu. Adres podpisany jest ważny 60 s i obejmuje jeden obiekt i jedną operację (GET obiektu albo PUT jednej części jednego uploadu). Rozpoczęte pobieranie trwa po wygaśnięciu adresu („Pomiar”), a nowe żądanie (także `Range`) z wygasłym adresem dostaje błąd 4xx (Garage v2.4.0: 400). Panel wtedy prosi API o nowy adres. | eksperyment (założenie 4), `ExportsEndpointTest`, `ImportsEndpointTest` na Garage |
| S3 | **CORS bucketów:** tylko origin panelu (`ADMIN_ORIGIN`), metody `GET` i `PUT`, nagłówki `content-type`, `x-amz-checksum-sha256` i `range`, ujawniony `ETag`. Inne originy nie dostają nagłówków CORS. | eksperyment, E2E |
| S4 | **Bez cache:** odpowiedzi GET mają `Cache-Control: no-store`: API ustawia go razem z `Content-Disposition` i `Content-Type` jako metadane każdego obiektu, który wydaje adresem pobrania (eksport E10, plik źródłowy importu I1, raport błędów I13), przy `CreateMultipartUpload` albo `PutObject`, a reguła Cloudflare omija cache dla `files.<domena>` (krok runbooka). Odpowiedź z innym podpisem nie trafia do pamięci podręcznej. | eksperyment na serwerze w etapie 3 (za zgodą), test nagłówka |
| S5 | **Audyt:** każde wydanie adresu pobrania (eksport, raport błędów, plik źródłowy importu) zapisuje wpis `backoffice_transfer_audit` (zadanie, rodzaj pliku, pracownik, chwila, adres IP klienta z `CF-Connecting-IP`), widoczny w szczegółach zadania dla administratora i usuwany razem z zadaniem (R2). Inicjacja, zakończenie i anulowanie uploadu też mają wpis. | `ExportsEndpointTest`, `ImportsEndpointTest` |
| S6 | **Integralność uploadu:** SHA-256 każdej części liczy przeglądarka (WebCrypto) i podpis wymusza go nagłówkiem `x-amz-checksum-sha256`. `complete` porównuje listę części i rozmiar obiektu z zadeklarowanym. Garage v2.4.0 sprawdza tę sumę: inna treść części z tym samym nagłówkiem to 400, inny nagłówek niż podpisany 403, brak nagłówka 400 („Pomiar”). | eksperyment 3, `GarageImportFilesTest` |

## Wymagania: kod produktu (D2)

| # | Wymaganie | Sprawdza |
|---|---|---|
| K1 | Produkt ma `product_code`, czyli unikalny, niezmienny klucz biznesowy (value object `ProductCode`, reguła jak `Sku`: tekst T1–T3, wielkie litery ASCII, 1–40 znaków `A-Z 0-9 - _ . /`, zaczyna się od litery albo cyfry, unikalny w katalogu; indeks unikalny decyduje przy wyścigu). Dziś produkt nie ma takiego klucza: „Kod produktu” na karcie to SKU wariantu (`product-data/spec.md`, D7), które identyfikuje wariant, a nie produkt. | `ProductCodeTest`, `WriteProductEndpointsTest` |
| K2 | `POST /api/v1/admin/products` i formularz przyjmują opcjonalny `code`. Pusty daje kod z identyfikatora produktu (32 znaki szesnastkowe UUID, wielkimi literami). Kod zajęty to 409 z polskim komunikatem przy polu. `EditProduct` nie zmienia kodu (formularz pokazuje go tylko do odczytu). | `WriteProductEndpointsTest`, `ProductFormView.test.ts` |
| K3 | Kolumna `code` jest nullable, a migracja dodaje ją bez wypełnienia (skill `persistence`: kolumna, indeks unikalny `CONCURRENTLY`, potem `NOT NULL` przez `CHECK … NOT VALID` i `VALIDATE` po odtworzeniu danych generatorem, plan: etap 6b). Do tego czasu odczyt produktu bez zapisanego kodu daje kod z identyfikatora, wyszukiwanie listy znajduje go po tym kodzie, a nowy produkt z takim kodem dostaje 409 `product-code-taken`. Generator danych demo nadaje kody czytelne (`P` + numer, `P00000001`). | `VariantCodesTest`, `CatalogStepsTest`, `WriteProductEndpointsTest`, `BackofficeProductsEndpointTest` |
| K4 | Kod jest w odpowiedzi szczegółów produktu panelu, w liście produktów panelu (kolumna i wyszukiwanie dokładne po kodzie) i w eksporcie produktów (`kod_produktu`, format I5). Wyszukiwanie po kodzie nie zmienia indeksu: termin, który jest kodem produktu (unikalny indeks w bazie), dokłada ten produkt po identyfikatorze. Sklep go nie pokazuje. | `BackofficeProductsEndpointTest`, `ProductsView.test.ts`, test eksportu I5 |

## Wymagania: przechowywanie i retencja

| # | Wymaganie | Sprawdza |
|---|---|---|
| R1 | Dwa prywatne buckety w istniejącym Garage: `exports` (gotowe eksporty) i `imports` (pliki źródłowe i raporty błędów), z wariantami `-test`. Zakłada je `garage-init` w compose i w chartcie razem z regułą CORS (S3). Klucz obiektu to id zadania, bez nazw z danych. | `make check` (test workloadów), test integracyjny na Garage |
| R2 | Zadanie i jego pliki wygasają po okresie typu od utworzenia: domyślnie rok (decyzja właściciela 2026-12-07, także dla plików z danymi osobowymi), eksport dziennika zmian (`audit`) po 7 dniach (`docs/features/audit-log/spec.md`, D6). Okres zapisuje się w `expires_at` przy założeniu zadania. Codzienny CronJob (`backoffice:transfers:purge`, wzorem `cart-purge-expired`) usuwa partiami wygasłe zadania i ich obiekty (najpierw obiekt, potem wiersz). Ten sam przebieg przerywa niekompletne uploady multipart, których `upload_id` nie należy do zadania oczekującego ani w toku (`ListMultipartUploads` w obu bucketach), i usuwa obiekty starsze niż godzina bez zadania, a w buckecie eksportów także obiekty zadania nieudanego albo anulowanego (zostawione, gdy partia nie zdążyła ich usunąć, R5); obiekt zadania oczekującego, w toku i gotowego zostaje, a wiersz zadania z historią do wygaśnięcia. | `TransfersPurgeCommandTest` |
| R3 | Ręczne usunięcie (`DELETE …/exports/{id}`, `…/imports/{id}`, autor albo pracownik z `system.transfers.manage_all`) usuwa plik i wpis. Zadanie w toku najpierw trzeba anulować (409). | `ExportsEndpointTest`, `ImportsEndpointTest` |
| R4 | Dane osobowe:<br>- Pliki eksportów zamówień, klientów i zwrotów leżą w prywatnym buckecie i wychodzą tylko przez API z U3.<br>- Logi, Sentry i komunikaty błędów nie zawierają treści wierszy ani filtrów z frazą wyszukiwania (filtry są w bazie, nie w logach).<br>- Retencja zamówień (`docs/features/privacy/spec.md`, P1: anonimizacja po 30 dniach) nie obejmuje plików eksportu: plik z rekordem sprzed anonimizacji zostaje do wygaśnięcia albo ręcznego usunięcia. Właściciel przyjął to świadomie (`privacy/spec.md`, „Poza zakresem i dane poza bazą”). | przegląd `security`, test logów partii |
| R5 | Miejsce: suma rozmiarów plików eksportów (zadania oczekujące, w toku i gotowe) ma limit konfiguracji (`EXPORTS_STORAGE_LIMIT`, wartość i uzasadnienie w „Pomiar”; decyzja D4). Nowy eksport przy przekroczonym limicie to 409 z komunikatem o usunięciu starych plików. Partia zapisuje rozmiar pliku (po części albo przy ukończeniu) tylko wtedy, gdy suma z rozmiarami pozostałych zadań mieści się w limicie; zapisy rozmiaru wszystkich zadań idą pod jedną blokadą doradczą transakcji, więc równoległe eksporty liczą swoje zapisane części nawzajem. Plik, który przekroczyłby limit, kończy zadanie statusem „Błąd” z komunikatem o braku miejsca, a partia przerywa upload albo usuwa ukończony obiekt. Ponad limit mogą chwilowo leżeć tylko wysłane, a jeszcze niezapisane części (najwyżej jedna na trwającą partię) oraz części zadania anulowanego albo zakończonego błędem, które przestaje się liczyć od razu, a jego upload przerywa najbliższa partia (przy błędzie ta sama, a gdy Garage odmówi, `transfers-purge`, R2). | `ExportsEndpointTest`, `ExportBatchHandlerTest` |

## Wymagania: wykonanie, równoległość i workery

| # | Wymaganie | Sprawdza |
|---|---|---|
| W1 | `worker-commands` dzieli się na trzy workery, każdy z własnym parametrem replik, zasobami w chartcie i wpisem w compose (ten sam obraz i transporty, bez nowego transportu):<br>- `worker-payments`: `payment_simulator`;<br>- `worker-scheduled`: `scheduled promotions` (oba to wiadomości opóźnione do chwili z harmonogramu, a osobna kolejka `promotions` istnieje tylko dlatego, że seed czyści `scheduled`);<br>- `worker-jobs`: `jobs`, 2 repliki w `prod`, po jednej lokalnie i w CI.<br><br>Test workloadów (każdy transport poza `failed` ma jednego konsumenta, compose równy chartowi) zmienia przypiętą kolejność. Budżet węzła (`budget.py`) obejmuje nowe workery. | `infra/k8s/tests/test_workloads.py`, `make -C infra/k8s check` |
| W2 | Równoległość: zadanie to jeden łańcuch, więc zajmuje najwyżej jeden proces `worker-jobs` naraz. Wiadomości kolejnych partii różnych zadań przeplatają się w kolejce, więc duże zadanie nie blokuje małego. Pracownik ma najwyżej 3 zadania eksportu i 2 importu w statusie oczekujący, walidacja albo w trakcie (kolejne: 429 z polskim komunikatem). Zapytanie strony partii ma `statement_timeout` profilu workera (60 s, `app.database_timeouts.worker`), a lease jest przedłużany po każdej stronie (E7), więc długa partia nie daje drugiej kopii przed `redeliver_timeout` 300 s. | `ExportsEndpointTest`, pomiar |
| W3 | **Budżet wpływu na sklep.** Zdarzenia importu idą zwykłą drogą (outbox, `events`; `ProductChanged` bez wsadu: indeks, PURGE Varnisha, rewalidacja sklepu). Partia importu przed każdą jednostką sprawdza głębokość kolejek `outbox` i `events` (odczyt jak `MessagingStatistics`) i przy przekroczeniu progu odsyła się z opóźnieniem (I11). Progi i wynikający z nich budżet opóźnienia świeżości sklepu (czas od zmiany w panelu do sklepu w czasie importu) są w „Pomiar”. | `ImportBatchHandlerTest`, pierwszy duży import na serwerze |
| W4 | Pamięć: proces workera mieści się w `--memory-limit=192M` przy partii z E7 (bufor części eksportu w `php://temp`, odczyt zakresu pliku). | test partii z F6 |

## Dane demo

`bin/generate-demo` kończy się komendą `backoffice:transfers:seed-demo`, więc w obu zakładkach są reprezentatywne zadania,
w tej samej liczbie w każdym profilu. Komenda zakłada je zwykłymi komendami panelu, a wykonuje je działający
`worker-jobs`. Autorzy to konta demo realmu `backoffice`: `admin`, `warehouse` i `marketing`; w realmie klastra, który ich nie ma,
komenda bierze konta testowe tych samych ról (`test-admin`, `test-warehouse`, `test-marketing`), także wyłączone.

- Eksporty gotowe: ceny i stany z filtrem `q` równym kodowi pierwszego wariantu cennika, magazyny, raport sprzedaży
  z ostatnich 7 dni i promocje. Eksport wszystkich produktów jest anulowany od razu.
- Importy: pliki eksportów cen i stanów wracają z jedną zmianą, cena wyższa o 1 zł i jedna sztuka więcej. Wyniki to
  zakończony; zakończony z błędami (dopisany wiersz z nieznanym kodem); nieudany (zły nagłówek); anulowany po
  walidacji; czekający na zatwierdzenie.
- Zadania mają stałe identyfikatory. Kolejne uruchomienie anuluje i usuwa poprzednie zwykłymi komendami (z plikami).
  Komenda czeka na workera najwyżej 300 s (`--wait`) i kończy się błędem, gdy go nie ma.

## Model danych (moduł Backoffice)

Zadania należą do Backoffice, który już jest modułem przekrojowym panelu (pulpit). Moduły gridów dostarczają przez
port w `Shared_Infrastructure` (`ExportSource`, `ImportApplier`, tam gdzie `DocumentIndexer`) to, co znają: definicję
kolumn, odczyt partii, walidację i zastosowanie jednostki. Handlery partii są w `Backoffice_Infrastructure`
(`Backoffice_Application` nie widzi `Shared_Infrastructure`). Backoffice nie zna tabel modułów (Deptrac bez nowych
wyjątków).

Wyjątki od persystencji przez rekordy ORM (`apps/api/CLAUDE.md`, lista wyjątków, dopisywane w etapach 3 i 5): blokada
wiersza zadania (`SELECT … FOR UPDATE`, jak przebiegi reindeksacji kategorii) z warunkowym zapisem lease oraz
`INSERT … ON CONFLICT DO NOTHING` w tabeli kluczy importu.

- `backoffice_export`: zadanie eksportu z polami z E8. Do tego `cursor` (jsonb), `next_batch`, `claim_token`,
  `claimed_until`, `upload_id`, `parts` (jsonb: numer → ETag; identyfikator PIT jest w `cursor` źródła) i `started_at` z bazy. Indeks `(staff_id, created_at desc, id)` obsługuje zakładkę,
  `(expires_at)` purge.
- `backoffice_import`: zadanie importu z polami z I2–I3. Do tego `phase` (walidacja albo wykonanie), `byte_offset`,
  `row_number`, `next_batch`, liczniki i podsumowanie (jsonb).
- `backoffice_import_key`: tylko na czas importu (I12).
- `backoffice_import_error`: `(import_id, row, column, reason)`, klucz `(import_id, row, column)`, tylko do zapisu raportu (I13).
- `backoffice_transfer_audit`: wpisy S5.

Wiadomości `ExportBatch {exportId, batch}` i `ImportBatch {importId, phase, batch}` mają routing na `jobs`, wpisy
w `MessageVersionCompatibilityTest` i fixtury serializacji. Wzorzec łańcucha jest ten sam co przy reindeksacji
kategorii (skill `messaging`). Nowe jest tylko to, że plik części powstaje w Garage.

## Decyzje właściciela (przyjęte 2026-12-07)

- **D1. Workery:** trzy workery zamiast `worker-commands`: płatności (`payment_simulator`), harmonogram (`scheduled`
  i `promotions`) i `jobs` (2 repliki w `prod`). Osobny worker `promotions` odrzucony: kilka wiadomości na promocję.
- **D2. Format produktów:** wiersz na wariant. Produkt identyfikuje `product_code` (K1–K4: nowy unikalny, niezmienny
  klucz biznesowy, bo produkt dziś takiego nie ma), wariant SKU. Kategorie jako ścieżki
  slugów, parametry w parach kolumn (kodowanie wielu par w jednej komórce ma znane błędy z ucieczką separatora).
  Wariant bez SKU nie jest zmieniany importem.
- **D3. Tabele robocze importu:** klucze (duplikaty) i błędy (raport).
- **D4. Limit łącznego miejsca na eksporty** z szacunku rozmiaru pełnego eksportu i z dysku serwera („Pomiar”).
- **D5. Pobieranie adresem podpisanym prosto z Garage** (E10, S1–S6): prywatne buckety, uprawnienia przy wydaniu
  adresu, ważność 60 s, audyt, bez cache. Odrzucone: strumień przez PHP (wątek API na czas pobierania).
- **D6. Komenda `ImportProduct`** w Catalog na produkt, bez kopii logiki domeny (I6).
- **D7. Wysyłanie z przeglądarki prosto do Garage** przez S3 multipart i adresy podpisane (I1, S1–S6). API:
  autoryzacja, limity, inicjacja, podpisy, zakończenie. Odrzucone: części przez API (limit treści Caddy, wątki API).

## Założenia (pomiar i eksperymenty; wyniki w „Pomiar”)

Skill `perf`, lokalnie, profil `medium` generatora (1 mln produktów i zamówień). Wyniki dla `server` i `full` to
ekstrapolacja. Pomiar idzie po sprawdzeniu `docker ps` i uzgodnieniu okna z innymi sesjami. Przebieg spod obciążenia
jest porównawczy.

1. **Rozmiar partii i części dla każdego źródła.** Czas partii p95, pamięć workera i wiersze na sekundę. Daje rozmiar
   partii, `statement_timeout` partii i czas pełnego eksportu. Przypadek trudny: zamówienia z wyszukiwaniem fragmentu,
   bo każda partia przeszukuje wszystkie trafienia.
2. **PIT w Elasticsearch.** Koszt utrzymania PIT (segmenty, dysk) przez czas pełnego eksportu i `keep_alive` przy
   kolejce kilku zadań.
3. **Garage v2.4.0.** Multipart upload z częściami wysyłanymi przez różne procesy, ponowne wysłanie części pod tym
   samym numerem, sprawdzanie `x-amz-checksum-sha256`, `ListMultipartUploads`, `AbortMultipartUpload`, `PutBucketCors`
   i odczyt `Range`. Eksperyment na samym Garage przed kodem.
4. **Adresy podpisane** (S1–S6) na Garage v2.4.0 i przez Traefika: `presign` AsyncAws dla GET z `response-*`
   i dla `UploadPart` z `x-amz-checksum-sha256`; `Range` na podpisanym GET; wygaśnięcie adresu w trakcie pobierania
   i przy wznowieniu; CORS bucketu (preflight, `ETag` w `Expose-Headers`); limit treści i czas żądania części przez
   Traefika (lokalnie k3d) i Cloudflare (100 MB, na serwerze tylko za zgodą).
5. **Import.** Rozmiar części i równoległość wysyłania z przeglądarki, przepustowość walidacji i wykonania (jednostki
   na sekundę). Daje rozmiar części, limit pliku i wierszy importu.
6. **Wpływ importu na sklep** (W3): zaległość `outbox` i `events` oraz opóźnienie świeżości sklepu przy imporcie cen,
   stanów i produktów; daje próg hamowania.
7. **Garage bez części:** zachowanie `CompleteMultipartUpload` (E7 nie wysyła pustego uploadu, część 1 ma nagłówek).

## Pomiar

Eksperymenty 3, 4 i 7 przeszły 2026-12-07 na lokalnym Garage v2.4.0 (obraz stosu), skryptem na AsyncAws z kontenera
`api` i `curl`. Pomiaru 1 i 2 na profilu `medium` nie było: właściciel zdecydował „bez dodatkowych benchmarków”,
a host obciążały wtedy inne stosy. Limity eksportu wynikają z istniejących raportów (niżej), są parametrami
konfiguracji i dostają weryfikację pierwszym pełnym eksportem na serwerze. Pomiarów 5 i 6 też nie było (ta sama decyzja): limity importu niżej są szacunkiem.

**Garage v2.4.0 (eksperymenty 3, 4, 7):**

| Sprawdzenie | Wynik | Skutek w specyfikacji |
|---|---|---|
| Części jednego uploadu wysyłane przez różne procesy | działa | E7 bez zmian |
| Ponowne wysłanie części pod tym samym numerem | wygrywa ostatnie; `Complete` z ETagiem wcześniejszej kopii to błąd | E7 zapisuje ETag z kroku (3), więc kopia po wygaśnięciu lease nie psuje pliku |
| `CompleteMultipartUpload` bez części | 400 | E7: część 1 zawsze ma BOM i nagłówek |
| `ListMultipartUploads`, `AbortMultipartUpload` | działają | E9, I1, R2 |
| GET z `Range`, także adresem podpisanym | 206 | F6 |
| Adres podpisany po wygaśnięciu | 400 (nie 403) | S2 |
| Pobieranie rozpoczęte przed wygaśnięciem (adres na 3 s, 5 MiB z ograniczeniem do 700 KB/s) | trwa do końca (200, 7,2 s); następny `Range` tym adresem 400 | S2 |
| Część 0 B (`UploadPart` z pustą treścią) | 400 | E7: partia bez rekordów kończy upload bez części |
| Parametry `response-content-disposition`, `response-cache-control`, `response-content-type` | pominięte | E10 i S4: metadane obiektu |
| `Content-Disposition`, `Cache-Control`, `Content-Type` przy `CreateMultipartUpload` i `PutObject` | oddane w GET | E10 |
| `UploadPart` podpisany z `x-amz-checksum-sha256` | zgodna treść 200, inna treść 400, inny nagłówek 403, brak nagłówka 400 | S6 bez MD5 w przeglądarce |
| `PutBucketCors` (origin panelu, `GET` i `PUT`, nagłówki `content-type`, `x-amz-checksum-sha256`, `range`, `ETag` ujawniony) | preflight z originu panelu 200 z nagłówkami CORS; z innego originu 403; GET z innego originu bez `Access-Control-Allow-Origin` | S3 |

Odpowiedź 403 na preflight z innego originu ma `Access-Control-Allow-Origin: *`, ale przeglądarka odrzuca preflight
po statusie, a właściwe żądanie z innego originu nie dostaje nagłówków CORS, więc S3 jest spełnione.

**Limity eksportu (pomiar 1 i 2 zastąpione szacunkiem):**

Wartości są parametrami konfiguracji i nie są zmierzone na stronie eksportu. Zapas liczy się wobec miar panelu,
które dotyczą innych zapytań: listy panelu na `server` mają p95 mieszanki 162 ms przy stronach do 50 wierszy
(`docs/reports/admin-queries-final-2026-11-29.md`), a paczka przebudowy indeksu (500 produktów, odczyt z PostgreSQL
i zapis do Elasticsearch) trwa ok. 1,4 s, ok. 360 dok./s na proces (`docs/reports/async-indexing-server-2026-11-29.md`).

| Parametr | Wartość | Uzasadnienie |
|---|---|---|
| Strona odczytu partii | 500 rekordów keysetem albo `search_after` | jak paczka przebudowy indeksu |
| `statement_timeout` zapytania strony | 60 s, profil workera (`app.database_timeouts.worker`) | wspólny limit workera, bez osobnego profilu partii; przypadek trudny (zamówienia z fragmentem, każda strona przeszukuje wszystkie trafienia) sprawdza test planu zapytania źródła w etapie 3 |
| Lease partii | 240 s, przedłużany po każdej stronie (E7) | strona trwa najwyżej 60 s, więc lease nie wygasa w trakcie pracy, a martwa partia wraca po `redeliver_timeout` 300 s |
| Część multipart | 8 MiB (minimum S3 to 5 MiB, Garage odrzuca część 0 B) | szacunek wiersza CSV 300–600 B (produkty I5 z parametrami więcej; do sprawdzenia pierwszym eksportem), czyli kilkadziesiąt stron na część |
| `keep_alive` PIT | 5 min, przedłużany każdą stroną | odstęp między stronami to najwyżej `statement_timeout` i kolejka `jobs` |
| Bufor części | `php://temp` (na dysk powyżej 2 MiB) | W4: pamięć workera nie rośnie z częścią |
| Łączne miejsce na pliki eksportów (`EXPORTS_STORAGE_LIMIT`, D4, R5) | 20 GiB (decyzja właściciela 2026-12-15) | chroni dysk serwera, na którym leżą też baza, Elasticsearch i Garage. Pełny eksport produktów profilu `server` (ok. 30 mln wierszy wariantów) ma szacunkowo 25–32 GB: plik powtarza w każdym wierszu wariantu tekst produktu, średnio 876 B (próbka 0,1% produktów profilu `server`, 2026-12-15). Taki eksport kończy się błędem braku miejsca; pracownik zawęża filtry. Pełny eksport w jednym pliku nie jest wymaganiem demo; wartość limitu ustala się według dysku serwera |

Czas pełnego eksportu produktów profilu `server` to szacunkowo od kilku do kilkunastu godzin (30 mln wierszy, jedna
partia naraz), niezmierzony. PIT jest wtedy otwarty przez cały ten czas, a jego koszt (segmenty trzymane przed
scaleniem, pomiar 2) nie jest zmierzony. Ogranicza to W2 (najwyżej 3 zadania eksportu na pracownika), a przebudowa
indeksu kończy taki eksport błędem (E5). Pierwszy pełny eksport na serwerze sprawdza rozmiar, czas i dysk
Elasticsearch.

**Limity importu (pomiar 5 i 6 zastąpione szacunkiem):**

Wartości są parametrami konfiguracji (`app.imports.*` w `apps/api/config/services.yaml`), niezmierzone na danych
serwera. Weryfikuje je pierwszy duży import na serwerze: czas partii, zaległość kolejek i świeżość sklepu.

| Parametr | Wartość | Uzasadnienie |
|---|---|---|
| Część uploadu | 16 MiB | minimum S3 to 5 MiB, limit żądania Cloudflare 100 MB; plik 2 GiB to 128 części |
| Równoległość części w panelu | 3, najwyżej 3 próby części | przeglądarka trzyma kilka połączeń na host; więcej części naraz nie skraca wysyłania przy jednym łączu pracownika |
| Największy plik | 2 GiB | wiersz ceny i stanu ma kilkadziesiąt bajtów, wiersz produktu (I5) do ok. 1 KB, więc 1 mln wierszy mieści się z zapasem |
| Wiersze danych w pliku | 1 000 000 | więcej to błąd zadania z prośbą o podział pliku; ogranicza czas zadania i rozmiar tabel kluczy i błędów |
| Nagłówek czytany przy `complete` | 64 KiB | nagłówek z kolumnami parametrów (I5) i pierwszy wiersz |
| Odczyt zakresu pliku | 4 MiB | pamięć workera w `--memory-limit=192M` (W4) |
| Jednostki w partii walidacji / wykonania | 1000 / 200 | partia trwa sekundy, daleko poniżej lease 240 s i `redeliver_timeout` 300 s; wykonanie to transakcja i komenda modułu na jednostkę |
| Lease partii | 240 s | jak eksport (E7) |
| Progi hamowania wykonania (W3) | `outbox` ≥ 1000 albo `events` ≥ 5000 wiadomości: partia czeka 60 s | zdarzenia cen i stanów odświeżają indeks wsadami (do 100 zdarzeń); przy ok. 360 dokumentach na sekundę na proces (`docs/reports/async-indexing-server-2026-11-29.md`) 5000 zdarzeń to kilkanaście sekund zaległości, więc zmiana z panelu w czasie importu dochodzi do sklepu najwyżej z takim opóźnieniem ponad zwykłe |
| Aktywne importy pracownika | 2 (W2) | zadanie to jeden łańcuch na `worker-jobs`, więc dwa importy jednej osoby nie zajmują wszystkich procesów |

Do sprawdzenia na serwerze, za zgodą właściciela: limit treści i czas żądania części przez Traefika i Cloudflare
(eksperyment 4). Lokalny k3d nie startuje, bo host nie ma wolnych sieci Dockera. Na serwerze sprawdza się też reguła
cache Cloudflare (S4).

## Research formatów (2026-12-07)

| Platforma | Model wiersza | Klucz | Kategorie | Atrybuty | Puste i brak kolumny |
|---|---|---|---|---|---|
| Shopify | wiersz na wariant, `Handle` łączy | Handle | ścieżka taksonomii | metafieldy w kolumnach | brak kolumny: bez zmian; pusta: czyści |
| WooCommerce | rodzic i wiersze `variation` z `Parent` | ID albo SKU | `A, A > B` w jednej komórce | `Attribute N name/value(s)` | reguły per kolumna |
| Magento 2 | `configurable` i `simple` łączone kolumną `configurable_variations` | SKU | ścieżki rozdzielone `\|` | `additional_attributes` `kod=wartość,…` (znane błędy z przecinkiem) | pusta czyści; stała `_EMPTY_VALUE_`; „Check Data” przed importem, historia z plikiem błędów |
| PrestaShop | osobne pliki produktów i kombinacji | ID albo referencja | ID | `nazwa:wartość:pozycja` w jednej komórce | brak opisu |

Źródła:
- help.shopify.com/en/manual/products/import-export/using-csv;
- github.com/woocommerce/woocommerce/wiki/Product-CSV-Import-Schema;
- experienceleague.adobe.com/en/docs/commerce-admin/systems/data-transfer/import/data-import;
- docs.prestashop-project.org (v8, Import).

Wnioski dla tej specyfikacji:
- klucze biznesowe;
- powtarzalne kolumny zamiast kodowania wielu par w jednej komórce;
- rozróżnienie „brak kolumny” i „pusta komórka” jak w Shopify;
- walidacja przed zatwierdzeniem i plik błędów jak w Magento;
- bez trybów „zastąp” i „usuń”.
