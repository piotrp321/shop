# DEMO-DATA: generator danych w skali docelowej i pomiar wydajności

Deterministyczny generator, który wypełnia sklep danymi w skali docelowej z `docs/vision.md` (10 mln produktów)
i realistycznymi danymi operacyjnymi (klienci, pracownicy, zamówienia), oraz pomiar obciążenia na tych danych na
klastrze k3d. Raport z pomiaru pokazuje, jak sklep działa przy tej skali, i wskazuje wąskie gardła do poprawy. Dane w skali trafiają
także na serwer demo (worf.pl): `docs/features/demo-scale/spec.md`.

Epik ma dwie części z osobnymi końcowymi PR, mergowane po kolei (P11): część 1 (#482) to generator i jego testy,
zaimplementowane, część 2 (#486, DEMO-LOAD) to integracja z k3d i k6 oraz przebieg `medium`: zaimplementowana, a przebieg
`medium` wykonany 2026-11-19 (raport `docs/reports/demo-load-medium-2026-11-19.md`, kalibracja w sekcji „Wyniki przebiegu `medium`”). Pomiar `full` (W3) jest odłożony (DEMO-SCALE, U1): nie odbył się.
Ta specyfikacja opisuje obie; sekcje i kryteria części 2 są oznaczone „część 2”.

Issues: #486
Zakres: `apps/api/src/DemoData`, `apps/api/tests/Unit/DemoData`, `apps/api/tests/Integration/DemoData`, `apps/api/tests/Functional/DemoData`, `apps/api/fixtures/demo-data`, `apps/api/bin/generate-demo`, `apps/api/bin/upload-demo-photos`, `apps/api/config/packages/flysystem.yaml`, `apps/api/.env`, `apps/api/phpunit.dist.xml`, `apps/api/tests/Unit/Bin`, `make/demo-data.mk`, `apps/api/deptrac.yaml`, `apps/api/config/services.yaml`, `apps/api/CLAUDE.md`, `apps/api/src/Catalog/Application/Search`, `apps/api/src/Catalog/Infrastructure/Search`, `apps/api/tests/Unit/Catalog`, `apps/api/tests/Integration/Catalog`, `docs/vision.md`, `docs/features/search/spec.md`, `infra/k8s`, `load`, `docs/features/hardening/spec.md`

## Cel i zakres

- Generator danych w skali: 500 pracowników, 1 mln klientów, 10 mln produktów i 10 mln zamówień (profil `server`,
  docelowo dla serwera demo) albo 50 mln zamówień (profil `full`); mała skala w testach i CI.
- Dane wyglądają realnie: słowniki po polsku, realistyczne rozkłady, prawdziwe zdjęcia, spójność między modułami
  (zamówienie ↔ płatność ↔ rezerwacja i stany ↔ kod rabatowy ↔ konto klienta), a panel i sklep obsługują wygenerowane
  dane tak samo jak dane z działania sklepu (wysyłka, anulowanie, zwrot, historia).
- Generator jest szybki: ładowanie hurtowe (`COPY`), bez API i bez agregatów.
- Te same opcje (ziarno, profil, chwila odniesienia) dają te same dane, więc przywrócenie danych i porównanie pomiarów
  są możliwe.
- Pomiar obciążenia (k6) na k3d na danych `server` i `full`; skrypty k6 losują produkty z całego katalogu (część 2).
- Przebudowa indeksu wyszukiwarki odporna na przejściowe błędy Elasticsearcha (warunek załadowania 10 mln produktów).

## Decyzje użytkownika

Ustalone z użytkownikiem 2026-11-13 przed przygotowaniem epiku:

- **U1. Skala.** Serwer demo: 500 pracowników, 1 mln klientów, 10 mln produktów, 10 mln zamówień. k3d na komputerze
  użytkownika: te same dane i 50 mln zamówień. Liczba zamówień jest jedynym parametrem, który różni oba profile.
- **U2. Pomiar w dwóch miejscach.** k3d (architektura, 50 mln zamówień) i serwer demo (k6 jako Job w klastrze,
  z pominięciem Cloudflare, w nocy, na żądanie). Kolejność prac: P2.
- **U3. Sposób generowania.** Bez API i bez agregatów: ładowanie hurtowe (`COPY`) z deterministycznym ziarnem
  i identyfikatorami wyliczanymi, sprawdzenie spójności po załadowaniu.
- **U4. Realizm.** Obecny katalog z `apps/api/fixtures/catalog.yaml` zostaje (seed jak dziś), a generator dokłada
  długi ogon ze słowników w repo (wygenerowanych raz, po polsku), z realistycznymi rozkładami. Dane osób z otwartych
  danych GUS, e-maile wyłącznie w domenach zarezerwowanych (`example.com`, `example.net`, `example.org`).
- **U5. Zdjęcia.** Większa pula prawdziwych zdjęć z Wikimedia Commons (CC0 1.0 i domena publiczna) poza gitem
  (w repo lista plików z autorami, licencjami i sumami kontrolnymi), obiekty w Garage współdzielone między produktami (oryginały nigdy nie są usuwane, decyzja K7
  w `docs/features/catalog-admin/spec.md`).
- **U6. Bez nocnego resetu.** Dane demo nie są resetowane co noc; przywrócenie danych to świadome uruchomienie generatora.

Decyzje użytkownika z 2026-12-05 (wariant D generatora):

- **D1.** Produkty, ceny i przypisania zdjęć powstają w jednym przejściu (jeden krok, bez osobnego kroku cen), z niezależnym
  deterministycznym ziarnem dla każdego produktu i wspólną logiką (czyste funkcje indeksu produktu) dla produktów, cen
  i zamówień. Zamówienia nie czytają katalogu z PostgreSQL; warstwa `DbalOrderCatalog` jest usunięta.
- **D2.** Konkretne wartości danych demo mogą się zmienić; zostają determinizm, spójność (`demo-data:verify`) i realizm.
  Zostaje pełny zakres danych, wszystkie indeksy PostgreSQL i historia magazynowa; bez nowych warstw, pamięci podręcznych
  i mechanizmów.
- **D3.** Zamówienia biegną równolegle z produktami i cenami tylko wtedy, gdy pomiar lokalny potwierdza korzyść.
- **D4.** Profil `server` ma 10 mln zamówień (było 5 mln); `diskPeakGb` 171 GB (z dokumentami zamówień i magazynami),
  próg miejsca 1,25 × `diskPeakGb` to 213,75 GB.

Przyjęte przez użytkownika 2026-11-13 (rekomendacje z przygotowania epiku):

- **P1. Generator jako płaski moduł.** `DemoData` poza contextami (jak `PaymentSimulator`), z jedną warstwą Deptrac
  z dostępem do `Native`, `Vendor`, `Shared_Infrastructure` i warstw Domain `Catalog`, `Pricing` i `Ordering` (P1a). Pisze tabele wszystkich modułów przez `COPY`
  i SQL, bez agregatów i repozytoriów contextów; reguły, które powtarza, pilnują testy kontraktu porównujące wynik generatora
  z kodem modułów (testy nie podlegają Deptrac). Teksty pod regułą tekstu (`Text`) generator pisze
  z pominięciem domeny, więc testy kontraktu wymagają, żeby teksty słowników i wygenerowane (nazwy, opisy, osie,
  wartości wariantów, tekst alternatywny, kategorie, imię, ulica, miejscowość) były w postaci, którą reguła zachowuje.
- **P1a. Reguły z warstw Domain zamiast kopii.** Warstwa `DemoData` może dodatkowo zależeć od `Catalog_Domain`,
  `Pricing_Domain` i `Ordering_Domain` (czysty PHP bez infrastruktury; `DemoData` jest ujściem, od którego nic nie
  zależy). Generator woła istniejące reguły i value objecty dla wartości (`PriceBreakdown`, `PromotionalPrice`,
  `LineAmounts`, `OrderNumber`), nigdy agregatów ani repozytoriów. Testy kontraktu zostają tylko dla reguł
  spoza Domain (klucz zdjęcia, `values_key`, ścieżka kategorii).
- **P2. Kolejność prac** (decyzja użytkownika z 2026-11-19, DEMO-SCALE U1).
  1. Ten epik (części 1 i 2, P11): generator, pomiar `medium` na k3d i przebudowa indeksu odporna na błędy.
  2. Dane w skali na serwerze demo: `medium`, po analizie jego wyników i osobnej zgodzie `server`
     (`docs/features/demo-scale/spec.md`, #786). Wynik jest pomiarem tego serwera i tego profilu.
  3. Epiki poprawek wąskich gardeł na podstawie raportów (ryzyka H1–H4 niżej to hipotezy do sprawdzenia) oraz
     reszta wdrożenia danych na serwerze (pomiar k6 na serwerze): #484.
  4. Pomiar `full` na k3d jest odłożony (W3).
  Ten epik nie zmienia profilu `prod` chartu; CronJob `demo-data` w `prod` opisuje DEMO-SCALE.
- **P3. Warianty na produkt.** Średnio około 3 warianty na produkt w ogonie (około 40% produktów z jednym wariantem:
  mapy, książki, żywność, akcesoria; pozostałe 2–8).
- **P4. Historia stanów magazynowych.** Ruchy stanów i rekordy rezerwacji zakończonych tylko dla zamówień
  z ostatnich 90 dni przed chwilą odniesienia; wariant z ruchami zaczyna okno ruchem bilansu otwarcia, starsze
  zamówienia nie mają ruchów (jak po archiwizacji). Aktywne rezerwacje zawsze. Stan leży w 100 magazynach
  (`MAG-001`…`MAG-100`), każdy wariant ze stanem w 1, 2 albo 3 z nich, z osobnym bilansem otwarcia w każdym
  (`docs/features/warehouses/spec.md`, X2). Po ruchach zamówień ten sam krok dodaje 1000 przesunięć między magazynami
  z ich ruchami (`docs/features/stock-transfers/spec.md`, „Dane demo”).
- **Eksporty i importy CSV.** Na końcu przebiegu kilka zadań obu zakładek panelu, niezależnie od profilu
  (`docs/features/csv-transfer/spec.md`, „Dane demo”).
- **P5. Konta wyłączone.** Wygenerowani klienci i pracownicy są w Keycloaku wyłączeni (`enabled: false`) i bez
  poświadczeń: nie da się na nie zalogować ani zamówić dla nich resetu hasła (realm `shop` ma
  `resetPasswordAllowed`, a poczta Keycloaka w `prod` idzie przez Brevo). Istnieją jako tożsamości, na które wskazują
  zamówienia i historia działań.
- **P6. Pula zdjęć.** 4317 plików JPEG z Wikimedia Commons (tylko CC0 1.0 i domena publiczna: licencje bez wymogu
  podania autora i bez zakazu zmian), w tonacji obecnych zdjęć, przypisanych do 20 grup zdjęć typów produktów (120–258 na
  grupę, około 216 średnio). To 1142 prawdziwe zdjęcia i ich warianty (odbicie lustrzane, kadry 80%), przeskalowane
  do 1600 px; każdy wariant to osobny plik, więc osobny oryginał dla imgproxy i Varnisha. Commons zamiast Unsplash i Pexels: Pexels wstrzymał nowe klucze API, a regulamin API Unsplash wymaga
  hotlinkingu, więc ich zdjęć nie wolno pobrać do własnej puli. Pula ma tyle plików, żeby na stronie listy jednego typu (24 produkty)
  zdjęcia rzadko się powtarzały, a pomiar obejmował realną liczbę różnych oryginałów w imgproxy i Varnishu; archiwum w prywatnym magazynie
  (P10), w repo manifest z autorami, licencjami i sumami kontrolnymi. Testy (opcja `--local-photos` kroków produktów i zdjęć) używają 37 obecnych zdjęć
  z `apps/api/fixtures/images`, bez puli i bez sieci; każdy profil, także `small`, bierze zdjęcia z puli.
- **P7. Okres historii zamówień.** 3 lata przed chwilą odniesienia, z rosnącym ruchem i sezonowością.
- **P8. Bez danych „w toku”.** Generator nie tworzy zamówień nieopłaconych (`new`) ani aktywnych promocji: zamówienie
  `new` wygasa przez zaplanowaną wiadomość `ExpireUnpaidOrder` (bez niej dopiero przez siatkę bezpieczeństwa
  `ordering:expire-overdue`, CronJob `order-expiry` w klastrze, `docs/features/async-reliability/spec.md`, W5), a koniec
  promocji przez wiadomość granicy (`docs/features/promotions/spec.md`), a generator wiadomości nie planuje. W danych
  są zamówienia opłacone i dalej oraz anulowane, promocje zakończone; aktywne promocje i kody z seeda działają jak dziś.
  Wyjątek: ostatni kod rabatowy generatora trwa jeszcze 2–4 tygodnie po chwili odniesienia (kod nie ma wiadomości
  granicy). Dane „w toku” po chwili odniesienia (zamówienia `new`, płatności, wysyłki, zgłoszenia) dokłada symulator
  ruchu demo (`docs/features/demo-traffic/spec.md`).
- **Zgłoszenie sekretu.** Rozdzielenie sekretu administratora Keycloaka od sekretu aplikacji: #485.
- **P9. Konta w Keycloak są osobną operacją.** Kont nic nie czyta (API bierze tożsamość z tokenu, zamówienia mają kopię
  danych klienta, k6 się nie loguje), więc generowanie danych sklepu nie dotyka Keycloaka; konta uzgadnia osobne
  polecenie (`demo-data:accounts`), bo skala Keycloaka (1 mln klientów, 500 pracowników) jest częścią demo (U1), a W1
  wymaga ich spójności z danymi.
- **P10. Prywatny magazyn zdjęć.** Pula nie jest publikowana jako ogólnodostępne archiwum (bez wydania GitHub), żeby
  nie redystrybuować kolekcji zdjęć z Commons. Archiwum leży w prywatnym buckecie Cloudflare R2 (konto użytkownika), w niezmiennych wersjach, z weryfikacją SHA-256 (sekcja „Zdjęcia”). W repo zostaje manifest.
- **P11. Dwa końcowe PR.** Jeden epik w specyfikacji, z kryteriami i kolejnością zależności,
  dostarczany w dwóch częściach mergowanych po kolei, każda z własnym końcowym PR i własnymi kontrolami CI: część 1
  (#482) generator i jego testy, część 2 (#486, DEMO-LOAD) integracja z k3d, k6 i przebieg
  `medium`. AO prowadzi epik jako jedną gałąź i jeden końcowy PR, więc część 2 ma własne issue
  i plan, przygotowany po merge'u części 1.

Wymagania dodatkowe użytkownika (2026-11-13):

- **W1. Konta przy zmianie zbioru kont.** Generowanie danych sklepu nie zmienia Keycloaka. Konta uzgadnia osobna
  operacja (`demo-data:accounts`; `make seed-accounts`, na klastrze `make -C infra/k8s accounts`), którą uruchamia się,
  gdy zmienia się zbiór kont: inna liczba kont profilu, inne ziarno, wersja generatora zmieniająca losowanie osób,
  nowy albo odtworzony Keycloak. Operacja nie zostawia
  niespójnych danych ani starych kont: aktualizuje albo usuwa w kontrolowany sposób wyłącznie konta, które sama
  utworzyła; prawdziwych kont nie zmienia ani nie usuwa. Własność konta jest oznaczona trwale
  i niezależnie od ziarna, także po częściowo nieudanym imporcie; generator nie usuwa konta, którego własności nie
  potwierdzi (sekcja „Konta w Keycloak”).
- **W2. Zapas miejsca (część 2).** Przed generowaniem w profilach `medium`, `server` i `full` na k3d cel wymaga wolnego miejsca
  co najmniej 25% ponad przewidywane szczytowe zużycie i odmawia startu bez niego; w trakcie przerywa pracę, zanim
  dysk się zapełni (sekcja „k3d”).
- **W3. Pełna skala jest niezweryfikowana.** Przebieg `medium`, przebieg na serwerze i ekstrapolacja nie zastępują
  pomiaru `full` (10 mln produktów, 50 mln zamówień na k3d), który jest odłożony (DEMO-SCALE, U1). Ani dokumentacja,
  ani PR, ani raport nie przedstawiają pełnej skali jako zweryfikowanej: wyniki `medium` są opisane jako `medium`,
  przebieg `server` na worf.pl jako pomiar tego serwera, a rozmiary i czasy `server` na innym sprzęcie i `full`
  jako ekstrapolacja niezweryfikowana.

## Poza zakresem

- Dostęp do panelu demo: osoby zaproszone przez Cloudflare Access, bez publicznych kont, roli tylko do odczytu
  i resetu danych (`docs/vision.md`, „Poza zakresem”); anonimizacja danych osobowych zamówień z `demo = false`: #119
  (sekcja „Flaga `demo`”).
- Poprawki wąskich gardeł wykrytych pomiarami (P2, krok 3): osobne epiki z raportów.
- Generowanie danych w skali na serwerze demo i sekret odczytu puli zdjęć w klastrze serwera: DEMO-SCALE
  (`docs/features/demo-scale/spec.md`). Pomiar k6 na serwerze: #484.
- Pomiar `full` na k3d: odłożony (P2, W3).
- Profil `prod` chartu poza CronJobem `demo-data` z DEMO-SCALE: bez zmian w tym epiku.
- Obciążenie 60 tys. jednocześnie aktywnych użytkowników.
- Koszyki (dane przejściowe), kolejki Messengera i powiadomienia e-mail zamówień: generator ich nie tworzy.
- Ochrona przed dwoma równoległymi przebiegami generatora (lokalnie uruchamia go jedna osoba, na k3d cel tworzy
  jeden Job w jednorazowym klastrze).
- Rozdzielenie sekretu administratora Keycloaka od sekretu aplikacji: #485 (stan obecny w „Modelu zagrożeń”).

## Dane

### Flaga `demo`

Decyzja właściciela z 2026-12-06: dane wygenerowane odróżnia od danych rzeczywistych odwiedzających wyłącznie jawna
flaga, nie numer zamówienia ani domena adresu e-mail. Retencja 30 dni (`docs/features/privacy/spec.md`) obejmuje
tylko dane z `demo = false`.

- Zamówienie (`ordering_order`) ma kolumnę `demo BOOLEAN NOT NULL DEFAULT false`.
- Poza migracją z ostatniego punktu wartość `true` ustawia wyłącznie generator przy ładowaniu `COPY` (`OrdersLoader`)
  i symulator ruchu demo zaraz po złożeniu zamówienia i zgłoszenia przez komendy (port Ordering `DemoOrderFlag`,
  `docs/features/demo-traffic/spec.md`, D3). Każda inna droga zapisu, czyli
  kasa gościa i klienta, seed `bin/seed-demo` i testy obciążeniowe przez kasę, zapisuje `false`.
- Żadne API HTTP, ani publiczne, ani panelu, nie ustawia ani nie zmienia flagi. Nie ma jej w żadnym schemacie żądania
  w `openapi.json` ani `openapi-admin.json`, domena zamówienia jej nie zna (nowy rekord ma `false`, zapis
  istniejącego jej nie zmienia), a pole `demo` wysłane w żądaniu nie
  zmienia wyniku. Test kontraktu sprawdza brak pola w schematach żądań, a test kasy zamówienie z `"demo": true`
  w treści żądania. Odpowiedzi API flagi nie pokazują.
- Modele odczytu z kopiami danych osobowych zamówień (`ordering_customer`) podlegają retencji według flagi zamówień,
  z których powstały. Własnej flagi nie mają.
- Jedna migracja, w jednej transakcji, wprowadza flagę i oznacza istniejące dane (decyzja właściciela z 2026-12-06):
  1. `ALTER TABLE ordering_order ADD COLUMN demo BOOLEAN NOT NULL DEFAULT true`: stała wartość domyślna zmienia tylko
     katalog PostgreSQL, bez przepisywania tabeli, więc wszystkie istniejące zamówienia mają `true` bez masowego
     `UPDATE`.
  2. `ALTER TABLE ordering_order ALTER COLUMN demo SET DEFAULT false`: każde nowe zamówienie ma `false`.
  3. `UPDATE ordering_order SET demo = false` dla zamówień spoza zweryfikowanego zakresu generatora. Zakres ma tę samą
     definicję co `demo-data:verify` (`OrdersVerifier`): indeks numeru (numer minus `OrderNumber::FIRST`) od 0 do
     liczby zamówień profilu. Profil to największy profil z `profiles.yaml`, którego cały zakres istnieje (tyle
     zamówień w zakresie, ile zamówień profilu, czyli warunek kompletności z `demo-data:verify`). Gdy żaden profil nie
     ma pełnego zakresu (brak wygenerowanych danych: seed, testy, puste środowisko), wszystkie istniejące zamówienia
     dostają `false`. Zamówienie odwiedzającego nigdy nie ma numeru z zakresu, bo generator przesuwa sekwencję za zakres
     (krok 7). Tabela powiadomień nie jest kryterium, bo nie gwarantuje kompletności.

  Zakres numerów służy wyłącznie tej migracji. Po niej jedynym kryterium, także w retencji i w każdym kolejnym kodzie,
  jest flaga. Bez osobnej komendy i blokady retencji; przestój na czas migracji jest na etapie
  demo dopuszczalny.

### Profile

Profil to zestaw liczb w `apps/api/fixtures/demo-data/profiles.yaml`; ziarno (UUID przestrzeni nazw) i stały
rozmiar części są w tym pliku wspólne dla wszystkich profili, więc profile z tymi samymi liczbami (np. konta i katalog
`server` i `full`) dają te same dane. Liczby i ziarno można nadpisać opcjami komendy.

| Profil | Pracownicy | Klienci | Produkty (ogon) | Zamówienia | Gdzie |
|---|---|---|---|---|---|
| `small` | 20 | 1 000 | 2 000 | 5 000 | testy API, test dymny k3d |
| `medium` | 50 | 100 000 | 1 000 000 | 1 000 000 | zadanie epiku (k3d), lokalnie |
| `server` | 500 | 1 000 000 | 10 000 000 | 10 000 000 | k3d (później serwer demo) |
| `full` | 500 | 1 000 000 | 10 000 000 | 50 000 000 | k3d |

Rozmiary `medium` są zmierzone (raport `docs/reports/demo-load-medium-2026-11-19.md`) dla generatora bez pól treści produktów
(marki, opisu, parametrów, SKU i EAN): produkt z wariantami, cenami, historią cen i stanem zajmuje około 5,4 KB (tabele
produktowe 5,42 GB na 1 mln produktów), a pola treści i indeks SKU dodają do tabel katalogu około 1,0 KB na produkt
z wariantami (pomiar w „Rozmiar i czas pól treści produktów”, niżej), zamówienie ze wszystkimi tabelami
zamówieniowymi około 3,4 KB (3,44 GB na 1 mln zamówień), indeks Elasticsearcha około 1,06 GB na 1 mln produktów.
Rozmiary `server` i `full` to ekstrapolacja liniowa z tych liczb (bez pól treści; z nimi tabele katalogu rosną o około
10 GB, szacunek niżej), niezweryfikowana pomiarem:

| Profil | Postgres (ekstrapolacja) | Elasticsearch (ekstrapolacja) | Keycloak (ekstrapolacja) |
|---|---|---|---|
| `server` | około 90 GB | około 10,6 GB | około 1,5 GB |
| `full` | około 227 GB | około 10,6 GB | około 1,5 GB |

Rzeczywiste rozmiary `server` na serwerze demo poda raport z jego przebiegu (DEMO-SCALE); `full` nie ma pomiaru.

### Realizm

- **Katalog.** Obecne ~200 produktów z seeda zostają bez zmian (E2E, `catalog.yaml`). Ogon powstaje ze słowników
  w `apps/api/fixtures/demo-data/`: drzewo kategorii rozszerzone do około 100 kategorii końcowych w tych samych
  działach, około 120 typów produktów (osie wariantów, klasa podatkowa, przedział cen, grupa zdjęć), około 300
  fikcyjnych marek, nazwy modeli i fragmenty opisów po polsku. Nazwa jak dziś: „<typ> <marka> <model>”, produkt
  nie ma zapisanego sluga (adres liczy API z nazwy), a jego id (`product:<i>`) jest unikalne z konstrukcji, niezależnie
  od części i liczby procesów, i rozłączne z id produktów `catalog.yaml` (`verify` odróżnia nimi produkty wygenerowane
  od seedowych); `public_id` nadaje PostgreSQL. Krótkie opisy z fragmentów cech typu, bez tekstu zastępczego; marka, długi opis, parametry i kody wariantów: „Treść produktów i kody wariantów”. Kolor (oś „Kolor”) ma w słownikach i w `catalog.yaml` jedną formę, zgodną z nazwą osi („czarny”, nie „czarne” ani „czarna”), więc faseta koloru ma jedną wartość na kolor. Około
  2% produktów to szkice, co 50. produkt bez zdjęcia (jak dziś), pozostałe 1–3 zdjęcia z grupy typu.
- **Ceny.** Przedział brutto per typ, z drabinki cen detalicznych (końcówki ,99 i ,00), warianty jednego produktu
  w tej samej cenie albo z dopłatą za rozmiar; netto i VAT według reguły Pricing (`PriceBreakdown`), stawka z klasy
  podatkowej. Historia: wpis początkowy (źródło `seed`) przed pierwszym zamówieniem wariantu, u około 30% wariantów
  zmiana w ostatnich 90 dniach (źródło `staff`, aktor z wygenerowanych pracowników `admin`). Kilkadziesiąt
  zakończonych promocji katalogowych różnych rodzajów (procentowe i kwotowe, na warianty albo na kategorię; P8; rodzaje
  i zasięg: `docs/features/promotions/spec.md`); promocje mogą się nakładać na wariancie. Cena wariantu
  w chwili `t` (cena skuteczna) wynika z historii i promocji: ostatni wpis historii przed `t`, obniżony o najkorzystniejszą
  promocję trwającą w `t` (reguły `PromotionalPrice` i `EffectivePrice`).
- **Stany.** Stan fizyczny per wariant z rozkładu typu; około 8% wariantów bez stanu (poza wariantami z aktywnymi
  rezerwacjami).
- **Klienci.** Imiona i nazwiska z list częstości GUS (dane.gov.pl, rejestr PESEL), z wagami; miasta z poprawnymi
  kodami pocztowymi i nazwy ulic ze słownika; telefon w formacie polskim; e-mail klienta
  `<imię>.<nazwisko>.<n>@example.(com|net|org)` bez polskich znaków (`n` to numer konta), gościa
  `<imię>.<nazwisko>.g<n>@example.(com|net|org)` (`n` to numer zamówienia). Klient w Keycloak (realm `shop`, e-mail
  jest nazwą użytkownika) i jego zamówienia mają te same dane. Około 35% klientów ma 2–3 adresy (pierwszy to adres osoby), a zamówienie idzie na jeden z nich, więc około 15% książek adresów ma więcej niż jeden adres; punkt odbioru i dane do faktury osoby są w adresie zamówienia, firma w mieście osoby. Książka adresów klienta (`demo-data:addresses`) ma każdy adres jego zamówień raz, adres ostatniego jako domyślny. Adresy losują osobne strumienie `Prng`, więc osoby i konta są takie jak bez nich (`GENERATOR_VERSION` osób zostaje, konta w Keycloak nie wymagają ponownego importu). Źródła i licencje słowników w `apps/api/fixtures/demo-data/CREDITS.md`.
- **Pracownicy.** 500 kont w realmie `backoffice`, z planem działów (`StaffPlan`): dział tylko wybiera role sklepu
  (`backoffice_role`), nie jest grupą. Na każde 500 numerów: administratorzy 5 (Administrator), zarząd 5 (Zarząd),
  finanse 15 (Finanse; 20% także Zarząd), obsługa 135 (Obsługa klienta), magazyny 270 (Magazyn; 10% także Obsługa
  klienta), katalog 40 (Redaktor katalogu; 15% także Marketing), marketing 30 (Marketing; 10% także Redaktor katalogu).
  Część osób ma uprawnienia indywidualne (zbiory domknięte o `requires`, np. finanse 10% `customers.view` +
  `customers.export`, obsługa 6% i marketing 20% `reports.sales.view`), około 4% kont (magazyny 12%) jest nieaktywnych.
  Dział, role, uprawnienia indywidualne i aktywność są funkcją ziarna i numeru (strumień `Prng` `staff-plan`), nie
  liczby kont. Nikt z wygenerowanych nie jest superadministratorem (rola realmu `admin`) ani nie ma innej roli realmu.
  Nazwa użytkownika to `<pierwsza litera imienia>.<nazwisko>` bez polskich znaków, od drugiego wystąpienia z numerem
  wystąpienia (`a.kowalski2`); konto ma imię i nazwisko, `enabled` według planu, bez poświadczeń i bez adresu e-mail.
  Aktorzy historii mają uprawnienie czynności (nieaktywne konto też może być aktorem przeszłości): zmiana ceny
  `pricing.prices.change`, wysyłka i dostarczenie `orders.fulfil`, przyjęcie zwrotu na stan `orders.restock`, anulowanie
  `orders.cancel`, zwrot `orders.return`, rozliczenie zwrotu pieniędzy `finance.refunds.manage`, moderacja opinii
  `catalog.reviews.moderate`. Generator nie zna klas Backoffice, więc te uprawnienia ról domyślnych są powtórzone
  w `StaffPlan` i porównane z `DefaultStaffRoles` testem.
- **Dostęp pracowników (`demo-data:staff-access`).** Krok skryptu generatora po opiniach zapisuje `COPY`
  `backoffice_staff_role` (wiersz na rolę planu) i `backoffice_staff_access` (wiersz tylko przy uprawnieniach
  indywidualnych, wersja 1) dla identyfikatorów kont (`DemoUuid`, jak w `demo-data:accounts`). Id ról wyszukuje po
  nazwie w `backoffice_role` (role domyślne zakłada seed `backoffice:seed-demo`, który działa przed generatorem);
  brak roli kończy krok błędem z jej nazwą i niczego nie zapisuje. Każdy przebieg zastępuje wiersze wygenerowanych
  pracowników (po wersji 5 UUID: identyfikatory generatora to UUID v5, kont Keycloaka i seeda v4), więc inne ziarno,
  liczba albo odcisk niczego nie zostawia; wiersze kont testowych i demo z seeda zostają. Każdy pracownik z dostępem
  dostaje też wpis dziennika zmian `staff`/`access_changed` (aktor `system` o nazwie kroku, chwila kotwicy, role
  i uprawnienia w `after`; `docs/features/audit-log/spec.md`), który przebieg zastępuje tak samo.
- **E-mail kont pracowników: brak.** Sprawdzone bez wysyłki (odczyt konfiguracji, bez żadnego żądania do Keycloaka
  ani SMTP): realm `backoffice` ma `resetPasswordAllowed: true` i flow `reset-credentials` z krokiem wysyłki
  (`reset-credential-email`), a na stronie logowania jest link „Nie pamiętasz hasła” (motyw `worf-panel`); wystarczy
  podać nazwę użytkownika albo adres aktywnego konta, więc anonimowa osoba, znając wzór loginu `a.kowalski`, wywołuje
  wysyłkę pod adres konta. SMTP realmu to lokalnie Mailpit, na serwerze Brevo z prawdziwym kluczem
  (`shop.keycloak.smtp` w chartcie: `starttls`, login i klucz z sekretu), więc adres `…@sklep.example` oznaczałby próbę
  doręczenia przez Brevo, której wynik (odrzucenie, odbicie, wpływ na reputację nadawcy) nie jest gwarancją
  bezpieczeństwa i nie jest częścią zasad projektu. Pozostałe ścieżki poczty (`execute-actions-email` tylko
  w `create-admin-keycloak.sh` i w przyszłych zaproszeniach STAFF-ADMIN, `verifyEmail: false`, brak wysyłki przy
  tworzeniu i zmianie konta przez `partialImport`) wymagają działania osoby. Decyzja: konta generatora **bez adresu
  e-mail**; „zapomniałem hasła” nie ma wtedy dokąd wysłać, a aktywne konta bez haseł i bez TOTP nie pozwalają się
  zalogować (MFA bez zmian). Adresy `.example` można dodać dopiero po wyłączeniu resetu hasła w realmie.
- **Zamówienia.** Okres 3 lat przed chwilą odniesienia (P7), ruch rosnący z miesiąca na miesiąc, sezonowość według
  działów (narty zimą, kajaki latem, szczyt w listopadzie i grudniu), pora dnia. Tylko produkty z ogona. Około 60%
  zamówień klientów, 40% gości; liczba zamówień klienta z rozkładu o długim ogonie (większość 1–3, nieliczni ponad
  50), część klientów bez zamówień. 1–4 linie, ilości 1–3, tylko warianty produktów opublikowanych przed złożeniem
  (szkice nigdy). Popularność wariantów z rozkładu Pareto (20% produktów to około 80% sprzedaży). Cena jednostkowa
  linii to cena skuteczna wariantu w chwili złożenia; linia w okresie promocji katalogowej ma kopię promocji
  (`promotion_*`, `regular_unit_gross`); rabat kodu dzielony na linie przez `BasketQuote::allocate`. Statusy według wieku (P8): starsze niż 30 dni głównie `delivered`, około 9% `returned`
  (zwroty: punkt „Zwroty, zgłoszenia i wpłaty do zwrotu”), około 6% `cancelled` (nieopłacone po terminie, z historią
  `system` i zwolnionym użyciem kodu, albo anulowane przez pracownika; anulowanie po opłaceniu ma zwrot należny po
  14 dniach, rozliczony przez pracownika od godziny do 24 dni po anulowaniu, jeśli to przed chwilą odniesienia); ostatnie dni: `paid`, `shipped`, `delivered`. Token dostępu zamówienia gościa i klucze idempotencji
  zamówień i płatności są losowe (bezpieczny generator, nie z ziarna), bo ziarno jest publiczne, a złożenie zamówienia
  z tym samym kluczem idempotencji zwraca istniejące zamówienie.
  Około 10% zamówień z kodem rabatowym: kilkanaście historycznych kodów tworzy generator (zakończone poza ostatnim, P8; okresy
  zgodne z datami zamówień), kody z seeda nie są używane. Kwoty linii, rabatów i sum spełniają reguły Ordering
  (`LineAmounts`, `CHECK` w tabeli). Opłacone zamówienie ma płatność (`demo-transfer` albo `demo-card`, `succeeded`,
  ta sama kwota); zamówienie anulowane przez pracownika po opłaceniu ma zwrot zgodny z `refund_check`.
  Zwrot po anulowaniu zostaje w zamówieniu, zwroty towaru są wierszami `ordering_order_return`; podsumowanie
  oczekujących zwrotów (`pending_refund_*`) to suma nierozliczonych i najwcześniejszy ich termin.
  Stan płatności zamówienia (`payment_state`) to ten, który wyprowadza `Order::paymentState()`: `refund_pending`, gdy
  jakikolwiek zwrot (anulowania albo zwrotu towaru) nie jest rozliczony; inaczej `awaiting` dla `new` (generator nie
  tworzy takich), `unpaid` dla niezapłaconego, `paid` bez zwrotu, `refunded` dla anulowanego albo zwróconego w całości,
  `partially_refunded` dla zamówienia ze zwrotem części sztuk. Generator liczy go z tych samych danych co wiersze zamówienia (`OrderGenerator::paymentStateOf`),
  a test sprawdza zgodność z agregatem. Linia zamówienia ma `sku` wariantu z katalogu generatora (kopia przy
  złożeniu, jak w `PlaceOrder`).
- **Dostawa zamówień.** Każde zamówienie ma metodę dostawy skopiowaną jak w `PlaceOrder` (`delivery_method_id`,
  `delivery_method_name`, `delivery_tracking_url_template`, `delivery_net/vat/gross`, wiersze
  `ordering_order_delivery_vat`) z metod `apps/api/fixtures/delivery-methods.yaml` według ich udziału `orderShare` w tym pliku (względny; obecnie
  65 „Kurier standardowy”, 15 „Kurier ekspresowy”, 8 „Kurier ekspresowy – dostawa w dniu zamówienia”, 12 „Odbiór
  w punkcie”; nieaktywna metoda ma udział 0, inaczej generator odrzuca plik). Identyfikator metody to identyfikator, który sklep ma dla tej nazwy w `delivery_method` (panel filtruje
  po nim zamówienia; `delivery:seed-demo` biegnie przed krokiem zamówień), a bez metod w bazie UUID v5 z ziarna
  i pozycji w pliku. Koszt to cena metody, a 0 od progu `freeFromGross` liczonego od towarów po promocjach katalogowych,
  przed kodem (jak wycena Pricing; darmowa dostawa nie ma udziałów), podzielony na stawki VAT towarów po rabatach
  przez `DeliveryCostSplit`; wchodzi do sum zamówienia, kwoty płatności, zwrotu po anulowaniu i zwrotu towaru (dostawa wraca
  ze zwrotem, który zamyka wszystkie sztuki) oraz do faktury. Zamówienie do punktu odbioru nie ma adresu
  dostawy (`street`, `postal_code`, `city` puste, `ordering_order_destination_check`), ma kopię punktu w `pickup_point`
  (`code`, `name`, `street`, `postalCode`, `city`, `openingHours`: wygenerowany punkt w mieście i z kodem pocztowym
  kontaktu, kod z trzech liter miasta i numeru) oraz dane do faktury (`billing_details`: osoba z imieniem i adresem
  kontaktu, albo firma, patrz niżej), jak wymaga kasa (D12 w `docs/features/checkout-delivery/spec.md`). Około 10% kont
  to firmy (każde ich zamówienie, także kurierskie, ma tę samą firmę w `billing_details`: nazwa ze słownika w kodzie,
  NIP z poprawną sumą kontrolną i kodem urzędu, który przyjmuje KSeF, adres w mieście kontaktu), a około 10% zamówień gości ma własną firmę (założenie demo,
  nie dane rynkowe; zasady: D14 w `docs/features/invoicing/spec.md`). Firmę losują osobne strumienie `Prng`
  (`account-company`, `guest-company`, `CompanyBuyers`), więc osoby, konta, zamówienia i dostawy są takie, jak bez nich. Wysłane, dostarczone i zwrócone
  zamówienie metody z szablonem śledzenia ma numer przesyłki (`PL` i 12 cyfr, zgodny z `TrackingNumber`), pozostałe
  nie. Losowania dostawy mają osobny strumień `Prng` (`order-delivery`), więc nie przesuwają żadnego innego losowania
  zamówienia; wartości zależne od sumy zamówienia (sumy, kwota płatności i zwrotu, odcisk żądania) zmieniają się
  o koszt dostawy. Zmiana nie dotyczy losowania osób ani kont, więc `GENERATOR_VERSION` osób zostaje, a konta
  w Keycloak nie wymagają ponownego importu.
- **Zwroty, zgłoszenia i wpłaty do zwrotu** (`docs/features/post-sale/spec.md`, „Generator danych demo”): osobny
  strumień `Prng` (`return-request`) ze stałą liczbą losowań na zamówienie, więc zamówienia są takie same jak bez nich.
  Każdy zwrot ma przyjęte zgłoszenie tych samych sztuk, zgłoszone od godziny do 5 dni przed zwrotem (nie wcześniej niż
  godzinę po dostarczeniu), a zwrot wskazuje je w `request_id`; zgłoszenie, którego paczka jeszcze nie wróciła przed
  chwilą odniesienia, jest otwarte. Zamówienie zwrócone wraca w całości jednym zwrotem albo (około 30%) najpierw
  częścią sztuk, a w połowie z nich resztą 2–40 dni później; ostatni zwrot zamyka zamówienie (`returned`, historia
  `staff`). Około 4% pozostałych dostarczonych w oknie samoobsługi ma zgłoszenie jednej sztuki: decyzja od godziny do
  4 dni po zgłoszeniu (około 20% od 5 do 60 dni, więc część reklamacji przekracza termin odpowiedzi, a przy chwili
  odniesienia część czeka po terminie), około 40%
  odrzuconych, reszta przyjęta ze zwrotem tej sztuki (zamówienie zostaje `delivered`); decyzja po chwili odniesienia
  zostawia zgłoszenie otwarte. Około 30% to reklamacje (z powodem i opisem), poza oknem 14 dni zawsze reklamacja.
  Zgłoszenie ma `demo = true` (retencja pomija opis), stały klucz idempotencji z `DemoUuid` i odcisk z identyfikatora,
  bo nikt go nie powtórzy. Zwrot ma kwotę reguły `Order::refundOf()` (wartość sztuk zwróconych po nim mniej przed nim,
  z dostawą w zwrocie zamykającym), termin 14 dni, rozliczenie przez pracownika od godziny do 24 dni po zwrocie
  (późniejsze od chwili odniesienia zostaje do wykonania, więc część czeka po terminie) i w około 95% przyjęcie na stan przez magazyniera od 2 godzin
  do 4 dni po zwrocie (sztuki zwrotu, reklamacja bez sztuk), jeśli to przed chwilą odniesienia. Płatności do zwrotu
  (`payment_payment.refund_required_reason`): około 25% zamówień wygasłych bez płatności ma wpłatę po terminie
  (`paid_after_deadline`), około 1% opłaconych drugą wpłatę drugim dostawcą (`duplicate`), oznaczone do zwrotu przy
  wpłacie i rozliczone od godziny do 30 dni później, jeśli to przed chwilą odniesienia (późniejsze czekają na zwrot).
- **Historia działań.** Zmiany statusów z aktorem (`customer` przy złożeniu, `system` przy opłaceniu i wygaśnięciu, `staff`
  przy wysyłce, dostarczeniu, anulowaniu i zwrocie), w kolejności i czasie zgodnym z kolumnami zamówienia.

## Generator

### Moduł i komendy (P1)

- Płaski moduł `apps/api/src/DemoData` (warstwa Deptrac `DemoData`: `Native`, `Vendor`, `Shared_Infrastructure`,
  `Catalog_Domain`, `Pricing_Domain`, `Ordering_Domain`; P1a).
  Żaden context od niego nie zależy, on od żadnego contextu.
- Skrypt `apps/api/bin/generate-demo` (`sh`, `set -eu`, jak `bin/seed-demo`): najpierw sprawdzenie opcji i puli zdjęć (`demo-data:products --list-parts`, `demo-data:photos --preflight`: nic nie jest jeszcze
  kasowane), potem `bin/seed-demo --generator` (reset i seedy modułów bez ogona skryptu: bez `catalog:reindex`, cięcia mapy strony, czyszczenia cache i bez czekania na indeks; wywołany sam, bez opcji, robi to wszystko), kroki generatora, `catalog:reindex`,
  `storefront:cache:purge-all`. Skrypt niczego nie weryfikuje: `demo-data:verify` to osobne polecenie (niżej). Profil (`--profile`, domyślnie `small`), chwila odniesienia (`--anchor`) i liczba
  procesów (`--processes`) z argumentów; w `prod` wymaga `--force-reset` jak seedy. Błąd kroku przerywa skrypt
  z niezerowym kodem; przerwane generowanie zaczyna się od nowa (reset seedów to `TRUNCATE`).
- Kroki (komendy `demo-data:*`); numer to nazwa kroku, nie kolejność wykonania (ta jest w nagłówku
  `apps/api/bin/generate-demo`, patrz niżej):
  1. katalog: kategorie, produkty, warianty, przypisania kategorii, ceny z historią i zdjęcia w jednym przejściu po
     produktach (jedna część: produkt, jego warianty, ich ceny i historia cen oraz klucze zdjęć wyliczone w jednym
     łańcuchu czystych funkcji, bez późniejszej aktualizacji wiersza); osobnego kroku cen nie ma;
  2. zdjęcia: tylko pliki puli do Garage (`demo-data:photos` nie czyta ani nie zmienia bazy; klucze zna już krok 1);
  3. zakończone promocje i historyczne kody rabatowe (`demo-data:promotions`; potrzebuje tylko kategorii i seedów,
     nie produktów w tabelach: plan promocji wynika z ziarna, więc krok produktów wylicza go sam);
  4. konta w Keycloak: osobna operacja `demo-data:accounts`, której skrypt generatora nie woła (sekcja „Konta w Keycloak”);
     role i uprawnienia indywidualne pracowników w bazie sklepu zapisuje krok `demo-data:staff-access` (po opiniach);
  5. zamówienia z liniami (z SKU), dostawą (udziały VAT), stanem płatności, historią statusów, płatnościami i użyciami kodów;
  6. stany, rezerwacje i ruchy stanów: jedno przejście SQL po zamówieniach generatora (sekcja „Stany po zamówieniach”);
  7. sekwencja numerów zamówień (`setval` za cały zakres numerów generatora, czyli za pierwszym numerem plus liczbą
     zamówień profilu; nigdy wstecz);
  8. modele odczytu i statystyki, których kroki 1–6 z pominięciem komend nie wypełniają: `ordering:read-models:rebuild`
     (sprzedaż godzinowa i klienci panelu z zamówień) i `ANALYZE` wypełnionych tabel (pulpit liczy produkty ze
     statystyk `catalog_product`). Rekordy stanów robi krok 6.
  9. faktury i korekty zwrotów zamówień generatora: jedno przejście SQL po zamówieniach (`demo-data:invoices`, sekcja
     „Dokumenty”).
  10. opinie o produktach z dostarczonych zamówień klientów i oceny produktów z opublikowanych opinii: jedno przejście
     SQL po zamówieniach (`demo-data:reviews`, `docs/features/reviews/spec.md`, „Dane demo”).
- Kolejność wykonania (nagłówek `apps/api/bin/generate-demo` jest źródłem; tu stan z chwili pisania): opcje, blokada przebiegów ruchu demo do
  końca skryptu (`docs/features/demo-traffic/spec.md`, W10), krok 7
  przed resetem (reset zostawia sekwencję tam, gdzie jest, więc zamówienie złożone w sklepie w trakcie generowania,
  także na otwartym sklepie, dostaje numer za zakresem generatora i nie koliduje z numerem generatora), reset
  (`bin/seed-demo --generator`; reset zostawia pliki oryginałów w buckecie, a ogon seeda robi koniec skryptu),
  wysyłka plików zdjęć do Garage w tle (nie czyta bazy, więc nic na nią
  nie czeka; gdy bucket ma już każdy plik manifestu, archiwum nie jest pobierane), kategorie ogona, promocje i kody, części produktów
  (z cenami i kluczami zdjęć), części zamówień, `ANALYZE` (kolejne kroki łączą zamówienia i produkty, a autovacuum
  nie zdążył policzyć milionów nowych wierszy), potem dwa łańcuchy obok siebie:
  modele odczytu zamówień w tle (czytają tylko zamówienia) i stany po zamówieniach, dokumenty (krok 9), opinie (krok 10), czekanie na zdjęcia, `ANALYZE`
  oraz indeks wyszukiwarki (`catalog:reindex --async --wait` na kolejce), na końcu cięcie mapy strony i cache
  sklepu. Błąd kroku, także w tle, przerywa skrypt z jego kodem.
- Postęp: każdy krok wypisuje na standardowe wyjście wiersz startu i wiersz końca z czasem UTC i czasem trwania
  w sekundach (`[generate-demo <czas>] <krok>: started`, `finished in <n> s`, przy błędzie `failed with code <kod>
  after <n> s`); liczby wierszy podaje sam krok w swoim komunikacie `[OK]`.
- Krok, który w tym samym przebiegu czyta tabelę zapisaną wcześniej (także tabelę tymczasową, której autovacuum nie
  analizuje), najpierw robi na niej `ANALYZE`; bez statystyk kolumn planer zgaduje selektywność złączeń i grupowań i potrafi
  łączyć miliony wierszy pętlami zagnieżdżonymi. Ustawień planera ani PostgreSQL generator nie zmienia.
  Zapytanie kroku czyta tabelę tymczasową dopiero po jej `ANALYZE` (`StepsPlannerStatisticsTest`, kolejność zapytań, nie plan).
- Ponowienie jednego kroku tym samym poleceniem `demo-data:*`, bez automatycznego wznawiania:
  - bezpieczne zawsze, bo krok jest idempotentny: `order-numbers`, `categories`, `photos`, `analyze`, `invoices`,
    `addresses`, `reviews`, `staff-access`, `accounts`, `ordering:read-models:rebuild`, `catalog:reindex` (alias
    przełącza dopiero nowy, kompletny indeks) i `storefront:cache:purge-all`;
  - bezpieczne po błędzie: `promotions` i `stock` to jedna transakcja, więc błąd nie zostawia nic. Po sukcesie
    ponowienie kończy się błędem klucza, a dane się nie dublują;
  - `products` i `orders`: każda część to osobna transakcja. Po przerwaniu zostają tylko kompletne części, ale
    ponowienie kroku kończy się błędem klucza na pierwszej zapisanej części. Takie generowanie zaczyna się od nowa
    (`bin/generate-demo`, reset `TRUNCATE`).
- Weryfikacja nie jest krokiem skryptu: `make seed-scale` uruchamia `demo-data:verify` po generatorze
  osobnym poleceniem (skrypt nie zmienia Keycloaka, a weryfikacja go nie sprawdza) i podaje jego wynik (nieudana weryfikacja niczego nie cofa), a na klastrze robi to W13 pomiaru (`make -C infra/k8s
  measure MEASURE_STAGES=w13`; nic nie blokuje).
- Kroki 1 i 5 dzielą dane na części o stałym rozmiarze z `profiles.yaml` (niezależnym od liczby procesów);
  skrypt uruchamia części równolegle (liczba procesów z opcji, domyślnie 4), czeka na każdy proces osobno, a błąd
  jednej części zatrzymuje pozostałe i kończy krok kodem różnym od 0. Produkt ma własne strumienie liczb
  pseudolosowych z ziarna i swojego indeksu (`Prng::forPart(przestrzeń, strumień, indeks produktu)`: `catalog`,
  `catalog-content`, `photos`, `pricing`), więc jego wiersze, ceny i zdjęcia nie zależą od rozmiaru części ani od tego,
  które produkty liczy ten sam proces; zamówienie ma strumień swojej części zamówień.
- **Wspólna logika katalogu (D, 2026-12-05).** Produkt, warianty, ceny z historią i klucze zdjęć to czyste funkcje
  indeksu produktu (`ProductGenerator::product`, `PriceGenerator::forProduct` z planem promocji `PromotionPlanner`,
  `PhotoAssigner::assign`). Używają ich ten sam krok produktów (zapis) i krok zamówień, który z nich liczy
  identyfikatory wariantów, ceny skuteczne w chwili złożenia i promocje bez jednego odczytu katalogu z PostgreSQL
  (warstwa `DbalOrderCatalog` nie istnieje). Kandydata na linię zamówienia krok sprawdza tanim wylosowaniem
  publikacji (`ProductGenerator::publication`: typ, szkic, czas publikacji), a pełny produkt i jego ceny liczy tylko
  dla wybranych linii (pamięć podręczna na czas jednej części). Zamówienia nie czekają więc na tabele produktów i
  cen, ale skrypt uruchamia je dopiero po krokach produktów (`bin/generate-demo`, nagłówek: powód i pomiar).
- Ładowanie przez `COPY FROM STDIN` (natywne `Pdo\Pgsql::copyFromArray` na połączeniu DBAL), paczkami, do tabel
  z indeksami z migracji (bez usuwania indeksów: pomiar na 1 mln produktów i 1 mln zamówień dał 2–3 razy wolniejsze
  ładowanie niż bez indeksów, a przerwanie nie zostawia bazy bez indeksów). Sesja ładowania ustawia
  `synchronous_commit = off`. Schematu generator nie zmienia.
- Generator nie publikuje zdarzeń (outbox) i nie planuje wiadomości; dane „w toku”, które ich wymagają, nie powstają
  (P8). Indeks wyszukiwarki i cache sklepu odświeża końcówka skryptu. To jawny wyjątek od „zdarzenia w tej samej
  transakcji co agregat”, ograniczony do danych demo.
- Wyjątek od persystencji przez rekordy ORM (`apps/api/CLAUDE.md`): `DemoData` pisze przez `COPY` i SQL. Tabele, które
  generator wypełnia: `catalog_category`, `catalog_product`, `catalog_product_variant`, `catalog_product_category`
  (krok 1), `pricing_variant_price`,
  `pricing_price_history` (krok 1, te same części), `pricing_promotion`, `pricing_promotion_variant` i `pricing_discount_code`
  (krok 3, jeden proces), `ordering_order`, `ordering_order_line`, `ordering_order_status_change`, `payment_payment`,
  `pricing_discount_code_usage`, `ordering_order_return` i `ordering_return_request` (krok 5, części), `inventory_reservation`, `inventory_reservation_line`,
  `inventory_stock_movement`, `inventory_stock_item` (krok 6, SQL), `invoicing_invoice` i `invoicing_billing_profile` (krok 9, SQL), `review_product_review` i `review_product_rating` (krok 10, SQL) i sekwencję
  `ordering_order_number_seq` (krok 7, `setval`). Nie pisze tabel znaczników e-maili (`ordering_*_notification`, `invoicing_invoice_notification`), `payment_webhook_event`, tabel symulatora płatności,
  `catalog_category_redirect`, outboxu ani kolejek.

### Treść produktów i kody wariantów (krok 1)

Każdy wygenerowany produkt dostaje pola treści karty (`docs/features/product-data/spec.md`, „Dane demo” → „Generator”),
a każdy wariant kody; wszystkie wartości są w postaci, którą zachowują reguły zapisu Catalog (`ProductBrand`,
`ProductDescription`, `ProductParameter`, `Sku`, `Ean`), bo generator pisze przez `COPY`, poza domeną
(`GeneratedText` i testy kontraktu w `CatalogStepsTest`, `ProductGeneratorTest`, `DictionariesTest`).

- **Marka:** ta, którą generator losuje do nazwy produktu; nie ma osobnego losowania.
- **Opis:** 2 albo 3 akapity rozdzielone pustym wierszem (`\n\n`), 300–600 znaków, inny niż krótki opis. Budowa:
  zdania działu z `descriptions.yaml` (`sentences`, od 9 na dział, każde 80–115 znaków) i akapit „Cechy: …” z trzech cech
  typu produktu (`features` w `product-types.yaml`) w losowej kolejności. Dwa akapity to trzy zdania i akapit cech, trzy
  akapity to dwa zdania, akapit cech i dwa zdania; zdania są losowane bez powtórzeń. Zdania nie mają słów, które
  musiałyby zgadzać się gramatycznie z nazwą produktu (zaimków ani czasowników i przymiotników odnoszących się do
  produktu), bo produkt bywa liczby pojedynczej i mnogiej, każdego rodzaju. Budżet długości wynika z długości zdań i cech:
  `DictionariesTest` liczy go dla każdego typu przy najkrótszych i najdłuższych zdaniach działu.
- **Parametry:** 3–6 par nazwa–wartość z zestawu typu: `parameters.yaml` ma zestawy (każdy co najmniej 6 parametrów,
  każdy parametr co najmniej 3 różne wartości), a typ w `product-types.yaml` wskazuje jeden (`parameters:`). Produkt
  bierze losowo od 3 do 6 parametrów zestawu (w kolejności zestawu) i jedną wartość każdego. Nazwa parametru nie jest nazwą
  osi wariantów typu (bez względu na wielkość liter): sprawdza to ładowanie słownika (błąd z nazwą typu i parametru)
  i `DictionariesTest`.
- **Parametry filtrowalne** (`docs/features/es-index/spec.md`, D3): każda nazwa parametru słowników i seeda jest na
  globalnej liście parametrów filtrowalnych Catalog (`catalog_filterable_parameter`), więc indeks ma tokeny `attrs`
  wszystkich parametrów danych demo. Listę pisze seed katalogu (`DemoCatalogLoader`) i krok `demo-data:categories`
  (`CatalogLoader::prepareFilterableParameters`, `INSERT … ON CONFLICT DO NOTHING` po kluczu nazwy, więc nazwa już
  zapisana przez seed zostaje w swojej formie). Lista nie zależy od profilu ani od liczby procesów.
- **SKU** (`VariantCodes::sku`): numer produktu (indeks + 1) dopełniony zerami do 8
  cyfr, `-` i numer wariantu (pozycja + 1), np. `00001235-3`. Zaczyna się cyfrą (SKU z seeda literą, więc zbiory są
  rozłączne), ma do 40 znaków alfabetu SKU i jest unikalny z konstrukcji, bez odczytów z bazy. Wiersze jednej części
  trafiają do sąsiednich stron indeksu unikalnego `catalog_product_variant_sku_key`, który zostaje na czas ładowania.
- **EAN** (`VariantCodes::ean`): EAN-13 `2` + numer produktu (9 cyfr) + numer wariantu (2 cyfry) + cyfra kontrolna GS1.
  Prefiks `2` to pula numerów obiegu ograniczonego (fikcyjny produkt nie nosi kodu prawdziwego towaru), więc sklep nie
  pokazuje dla niego `gtin`. Numer produktu albo wariantu, który nie mieści się w kodzie, to wyjątek, nie nieważny kod.
- **Determinizm.** Markę, opis i parametry losuje osobny strumień produktu (`catalog-content`), więc nie przesuwa
  żadnego losowania strumienia `catalog`; wszystkie wartości produktu nie zależą od liczby procesów ani od podziału na
  części (`ProcessCountDeterminismTest`: 1, 3 i 4 procesy; `GeneratedCatalogDigestTest` trzyma skróty kolumn profilu
  `small`, które zmienia się świadomie, gdy zmienia się losowanie).

### Identyfikatory, czas i determinizm

- Chwila odniesienia: opcja `--anchor` (domyślnie początek bieżącej doby UTC; tylko ISO 8601, bez dat względnych i bez spacji). Wszystkie czasy
  generatora liczą się od niej, nie od zegara. Anulowania przez pracownika i rozliczone zwroty mają notatkę ze stałego
  słownika (`StaffNotes`), wybraną deterministycznie z identyfikatora zamówienia.
- Kategorie, produkty, warianty, konta, promocje, historyczne kody: UUID v5 z nazw (`category:<ścieżka slugów>`,
  `product:<i>`, `variant:<i>:<k>`, `customer:<odcisk>:<n>`, `staff:<odcisk>:<n>`, `promotion:<i>`, `code:<n>`) w przestrzeni
  z `profiles.yaml`, innej niż `catalog.yaml`.
- Zamówienia, linie, płatności, historia cen, rezerwacje i ruchy stanów: UUID v7 z czasem zdarzenia i bitami
  pseudolosowymi z ziarna (rosnące w czasie, jak w aplikacji).
- Zamówienie ma globalny indeks `i`; część to ciągły zakres indeksów. Czas złożenia jest rosnącą funkcją `i`
  (odwrotność rozkładu ruchu w czasie z sezonowością), numer to `R-<pierwsza wartość sekwencji + i>`, a klient
  i warianty zamówienia wynikają z `i` i strumienia części. Numeracja zgodna z czasem nie wymaga przebiegu po
  załadowaniu; krok 7 tylko ustawia sekwencję za ostatnim numerem.
- Wiersze z `bin/seed-demo` mają czas seeda, a tokeny dostępu gości i klucze idempotencji są losowe; determinizm
  dotyczy pozostałych wierszy i kolumn generatora.

### Stany po zamówieniach

Krok 6 to SQL po załadowaniu zamówień (`INSERT … SELECT` z sumami narastającymi po wariancie), tylko dla zamówień
generatora (indeks numeru, czyli numer minus pierwszy numer, poniżej liczby zamówień profilu; zamówienie klienta sklepu
z trwającej generacji ma rezerwację ze sklepu i zostaje nietknięte):
- aktywna rezerwacja (klucz = id zamówienia, status `active`, linie) dla każdego zamówienia `paid`; w oknie 90 dni
  rezerwacja `committed` dla zamówień wysłanych i `released` dla anulowanych (okno to zamówienia złożone po jego
  początku: zamówienie z chwili początku okna, czyli chwili bilansu otwarcia, jest „zarchiwizowane”);
- `reserved` wariantu = suma linii aktywnych rezerwacji; `physical` = stan z rozkładu, nie mniejszy niż największa
  suma rezerwacji jednocześnie aktywnych w oknie (więc żaden ruch nie narusza `physical >= reserved`, a bilans
  otwarcia wariantu z zamówieniami w oknie jest dodatni); około 8% wariantów bez zamówień w oknie ma stan 0;
- ruchy w oknie: bilans otwarcia (`receipt`, źródło `seed`, `reference` = `opening:<variantId>`) na początku okna,
  potem `reservation` przy złożeniu, `commit` przy wysyłce albo `release` przy anulowaniu (źródło `system`,
  `reference` = klucz rezerwacji, jak w aplikacji), z `physical_after`
  i `reserved_after` z sum narastających; bilans otwarcia = stan końcowy + zatwierdzone w oknie; ostatni ruch zgadza
  się ze stanem;
- warianty bez ruchów w oknie: rekord stanu bez historii (jak `CreateEmptyStock`) albo przyjęcie `seed` przy stanie
  > 0 (jak `inventory:seed-demo`), więc rekord stanu (z `product_id`) ma każdy wariant, także bez zamówień: kolejki
  i filtr poziomu stanów pulpitu czytają tylko rekordy stanów.

### Dokumenty

Krok 9 (`demo-data:invoices`; `docs/features/invoicing/spec.md`, D14) to SQL po załadowaniu zamówień, w jednej
transakcji, tylko dla zamówień generatora (zakres numerów jak w kroku 6, `demo`) wysłanych (także dostarczonych
i zwróconych), które nie mają jeszcze dokumentu:
- faktura każdego takiego zamówienia: wystawiona w chwili wysyłki, z datą sprzedaży (dzień wysyłki w Warszawie),
  sprzedawcą z ustawień sklepu, nabywcą z kontaktu i adresu zamówienia (zamówienie do punktu odbioru nie ma adresu
  dostawy: adres nabywcy to adres z jego `billing_details`; zamówienie z firmą w `billing_details` ma nabywcę firmę
  z NIP, też w `buyer_nip`), linią na linię zamówienia, po nich linią „Dostawa: <metoda>”
  na każdy udział dostawy (jedna sztuka za brutto udziału, od najwyższej stawki; darmowa dostawa nie ma linii) i sumami
  według stawek w kolejności pierwszego wystąpienia, z dostawą w stawce swojego udziału; netto sumy liczy reguła
  `PriceBreakdown` (połówki w górę, na liczbach całkowitych), więc suma faktury to suma zamówienia z dostawą;
- korekta każdego zwrotu, wystawiona w chwili zwrotu, jak `Invoice::correctReturn()` (D7): zwrócone sztuki linii
  z przeciwnym znakiem (brutto linii to wartość sztuk zwróconych po zwrocie mniej przed nim), linie dostawy w zwrocie
  zamykającym, a w każdej stawce brutto zwrotu i VAT pozostałego po zwrocie brutto mniej VAT pozostałego przed nim;
  przyczyna „Zwrot towaru”, numeracja w kolejności zwrotów, a faktura ma wersję, którą dają jej korekty (jedna każda);
- `demo`, bez zdarzeń i e-maili; stan KSeF według reguł sklepu (D14 w `docs/features/invoicing/spec.md`): `off` przed
  1.04.2026 (Europe/Warsaw), `accepted` po nim, korekta ma stan swojej faktury; krok pisze też zapamiętane dane do faktury
  (`invoicing_billing_profile`) kont-firm.
Dokumenty są takie, jakie wystawia Invoicing dla tego samego zamówienia (`InvoiceStepTest` porównuje je z dokumentami
`IssueInvoiceForOrder` i `CorrectInvoiceForReturn`, także dla zwrotów częściowych i kolejnych).

Numeracja: seria to rodzaj i miesiąc wystawienia w Warszawie. Krok najpierw robi `ANALYZE` zamówień, linii
i dokumentów (zamówienia są świeżo po `COPY`; bez statystyk złączenia przechodzą w pętle po całych tabelach) i wyłącza
w swojej transakcji pętle zagnieżdżone (`SET LOCAL enable_nestloop = off`: wyniki pośrednie `WITH` nie mają statystyk,
a przy milionach zamówień profilu `server` zapytanie w pętlach się nie kończy), potem liczy
dokumenty każdej serii, bierze blokady serii (`pg_advisory_xact_lock(0x494E, crc32(seria))` w porządku alfabetycznym,
jak `PostgresInvoiceLocks`) i numeruje dokumenty serii `row_number()` w kolejności wystawienia, za największym numerem
serii. Dokument wystawiony w działającym sklepie w trakcie czeka na krok i bierze następny numer, więc w serii nie ma
luki ani powtórzenia. Numer nie ma limitu (`FV/N/MM/RRRR`, `BIGINT`), więc profil `full` też dostaje ciągłą numerację
(`docs/features/invoicing/spec.md`, D4). Ponowne uruchomienie pomija zamówienia z dokumentami. Identyfikatory to UUID v7 chwili
wystawienia z bitami z md5 ziarna, rodzaju i zamówienia.

### Spójność (sprawdzenie po załadowaniu)

`demo-data:verify` (osobne polecenie; skrypt generatora go nie woła) sprawdza kompletność danych i spójność między
tabelami; nie powtarza tego, co dowodzą testy generatora i ograniczenia PostgreSQL (treść produktów i kody wariantów,
unikalność identyfikatorów, drzewo kategorii, rozbicie ceny na netto i VAT, plan promocji i kodów rabatowych, historia zamówienia,
sumy zamówienia z ograniczeń `CHECK`), ani nie pyta Keycloaka (konta uzgadnia i sprawdza `demo-data:accounts`). Kończy się
kodem 1 i listą naruszeń, gdy:
- liczba wygenerowanych produktów różni się od profilu (produkty z `catalog.yaml` nie są liczone), opublikowany produkt
  nie ma wariantu albo wariant nie ma ceny, wpisu historii cen lub rekordu stanu, albo cena należy do nieistniejącego
  wariantu;
- bieżąca cena wariantu nie jest ostatnim wpisem jego historii;
- brakuje zamówienia generatora (zamówienia generatora to te, których indeks numeru, czyli numer minus pierwszy numer,
  jest od 0 do liczby zamówień profilu; nie ma dokładnej liczby wszystkich zamówień, bo zamówienie spoza tego zakresu,
  złożone w sklepie, przez scenariusz obciążenia albo test, nie jest naruszeniem z powodu pochodzenia i przechodzi te
  same sprawdzenia spójności: sum, płatności, stanów i cen linii);
- `reserved` wariantu różni się od sumy aktywnych linii rezerwacji, ostatni ruch wariantu nie zgadza się ze stanem
  albo zamówienie `paid` nie ma aktywnej rezerwacji;
- suma linii zamówienia minus rabat plus koszt dostawy (`delivery_gross`) różni się od sumy zamówienia, rabaty linii nie
  są sumą rabatu kodu (`discount_gross`) i rabatu koszykowego (`cart_promotion_gross`), sumy netto,
  VAT i brutto linii z `delivery_net`, `delivery_vat` i `delivery_gross` różnią się od sum zamówienia, opłacone
  zamówienie nie ma płatności z tą kwotą albo zamówienie z kodem nie ma użycia kodu;
- zamówienie ma dwie albo więcej udanych płatności bez oznaczenia do zwrotu (`refund_required_reason`; druga udana
  płatność z oznaczeniem to dopuszczony wyjątek P5 `docs/features/payment/spec.md`, generator takie tworzy), jednym
  zapytaniem agregującym płatności przed złączeniem z zamówieniami;
- dostawa zamówienia (`delivery_*`) nie jest sumą jego udziałów w `ordering_order_delivery_vat` (darmowa dostawa nie ma
  udziałów) albo udział ma stawkę, której nie ma żadna linia;
- zamówienie generatora nie ma metody dostawy, albo jego punkt odbioru, adres dostawy, dane do faktury i numer przesyłki
  nie pasują do metody i statusu: zamówienie do punktu ma kopię punktu ze wszystkimi sześcioma polami, dane do faktury
  i metodę typu `pickup_point` (gdy metoda jest w `delivery_method`), a zamówienie bez punktu ma adres (i `billing_details` tylko firmy); firma w danych do faktury przy każdej metodzie ma
  NIP, a NIP ma kształt, który przyjmuje KSeF (`Nip::hasTaxOfficeCode()`); numer przesyłki ma tylko wysłane zamówienie i ma kształt
  `TrackingNumber` (metody bez szablonu też: pracownik, a w nim symulator ruchu demo, może numer dodać, zmienić albo usunąć
  przy każdej metodzie, więc weryfikator nie sprawdza, czy numer ma metoda z szablonem, ani czy go brakuje);
- zwrot po anulowaniu zamówienia generatora nie jest jego sumą brutto z dostawą, albo suma zwrotów towaru nie jest
  wartością zwróconych sztuk według `Order::refundOf()` (z dostawą, gdy zamówienie jest `returned`);
- `payment_state` zamówienia różni się od tego, co wyprowadzają jego status, płatność i zwroty (niezrealizowany zwrot daje
  `refund_pending`, potem `awaiting`, `unpaid`, `paid`, `refunded`, `partially_refunded`: reguła `Order::paymentState()`
  na kolumnach);
- linia zamówienia generatora nie ma `sku` swojego wariantu z `catalog_product_variant` (pracownik może zmienić SKU
  wariantu później, więc sprawdzenie dotyczy tylko zakresu generatora);
- cena jednostkowa linii różni się od ceny skutecznej wariantu w chwili złożenia albo linia w okresie promocji nie ma
  jej kopii;
- zamówienie klienta z zakresu generatora wskazuje klienta spoza wygenerowanych kont (zamówienie spoza zakresu może
  być dowolnego klienta);
- zamówienie generatora wysłane do chwili odniesienia nie ma jednej faktury swojej sumy, zwrócone nie ma korekty zwrotu,
  która oddaje zwrot, dokument ma stan KSeF inny niż wynika z jego daty (D14), albo seria numerów ma lukę, powtórzenie lub numer niezgodny z serią i kolejnym numerem
  (zamówienia wysłane i zwrócone później dostają dokumenty od Invoicing z kolejki; tych sprawdzeń nie ma `--scoped`);
- dokument indeksu wyszukiwarki (alias `products`, także szkice) produktu z próby nie zgadza się z bazą: nie istnieje,
  ma inny status albo `product_version`, inną liczbę wariantów, wariant ma inną cenę skuteczną (`gross`: cena katalogowa
  z bieżącą stawką VAT po najlepszej aktywnej promocji katalogowej, regułą Pricing `EffectivePrice`) albo inną możliwość
  zakupu (cena i co najmniej 1 dostępna sztuka). Pozostałych pól dokumentu nie porównuje, bo wymagałoby to powtórzenia
  budowy dokumentu. Naruszenie podaje produkt i różnicę (pole, wariant, wartość w indeksie i w bazie).
W `small` sprawdzenie ceny linii obejmuje wszystkie zamówienia, w większych profilach deterministyczną próbkę
(jedno zamówienie na `zamówienia / 100000`, według indeksu); zgodność bieżącej ceny z historią obejmuje wszystkie
warianty w `small`, w większych jeden na `produkty / 300000`; pozostałe sprawdzenia są pełne.
Ograniczenia `CHECK` w tabelach odrzucają wiersz już przy `COPY`.

Sprawdzenie indeksu działa w każdej postaci (pełnej, `--only-orders`, `--scoped`), jako ostatnie i tylko wtedy, gdy baza nie ma naruszeń (błąd Elasticsearcha nie może zostawić zapisu, który przebieg obalił). Próba to
`--index-sample` produktów generatora (domyślnie 1000, `0` wyłącza) losowanych równomiernie po indeksie ze strumienia
ziarna, więc ta sama dla tego samego ziarna; id produktu wylicza się z indeksu jak w generatorze, a istnienie sprawdza
odczyt klucza głównego (produkty spoza generatora nie wchodzą do części losowej). W `--scoped`
próba obejmuje też do `--index-sample` produktów, których cena albo rekord stanu zmieniły się po zapisie weryfikacji
(sekwencyjny odczyt `pricing_variant_price` i `inventory_stock_item` po `updated_at`, jak zakres zamówień), bo losowa
próba 10 mln produktów prawie nigdy nie trafia w produkty zmienione przez przebieg. Opóźnienie indeksowania: różnice
sprawdza ponownie co 2 s przez najwyżej `--index-wait` sekund (domyślnie 60) i zgłasza tylko te, które zostały;
polecenie uruchamia się po opróżnieniu kolejek (po przebiegu pomiaru: po `--wait-load-orders`). Początek albo koniec
promocji zmienia ceny bez zapisu wariantów, a Pricing reindeksuje je po osiągnięciu granicy przez te same kolejki (cała
kategoria może trwać minuty), więc cena w dokumencie przechodzi też wtedy, gdy jest ceną skuteczną sprzed 15 minut. Dokumenty
czyta `mget` po id, bazę jednym zapytaniem na paczkę 500 produktów. Sama różnica indeksu (model odczytu) kończy polecenie
kodem 1, ale zapis weryfikacji bazy zostaje i przesuwa się jak przy przejściu, więc późniejsze `--scoped` nadal ma na czym
się oprzeć.

Sprawdzenie zamówień i stanów (opcja `--only-orders`, po przebiegu pomiaru; `--wait-load-orders=<s>` czeka najpierw,
aż żadne zamówienie scenariusza obciążenia nie jest `new`) ma dwie postacie. Pełne obejmuje całe tabele; ostatni ruch
każdego wariantu liczy jednym przejściem (`DISTINCT ON` po sortowaniu ruchów, na 30 mln wariantów 38,5 s w EXPLAIN), nie
wyszukiwaniem na wariant (ok. 2 h i 365 GB odczytu). Ceny linii zamówień spoza zakresu generatora są sprawdzane zawsze,
a nie próbką. Sprawdzenie zawężone (`--scoped`) opiera się na zapisie
ostatniej pełnej weryfikacji (tabela `demo_data_verification`: początek ostatniej pełnej weryfikacji bez naruszeń
i moment, do którego dane są zweryfikowane, czyli ten początek, potem początek każdego zawężonego sprawdzenia bez
naruszeń) i sprawdza tylko to, co zmieniło się po tym momencie (z zapasem 5 minut na zegary): zamówienia złożone albo ze
zmienioną historią, płatnością lub rezerwacją oraz warianty z ruchem, zmienionym rekordem stanu lub rezerwacją, każdą
linię ich cen, a obecność wszystkich zamówień generatora zawsze. Bez zapisu kończy się kodem 1 i niczego nie sprawdza. Pełna weryfikacja
bez naruszeń ustawia zapis, z naruszeniem go usuwa; usuwa go też każdy reset danych, które sprawdzenie czyta (resety katalogu, cen, płatności, zamówień i stanów, więc
`bin/seed-demo` i `make seed`) oraz `demo-data:categories` (generator), bo wygenerowane dane mają daty sprzed zapisu.
Zawężone sprawdzenie nie obejmuje katalogu ani cen. Zmiany bez znacznika czasu i brak stanu
wariantu (`variantsWithoutStock`) wykrywa tylko pełna weryfikacja. Zmiany znajduje po czasach wierszy (historia zamówień,
płatności, rezerwacje, rekordy i ruchy stanów), których tabele nie mają indeksów po czasie, więc czyta je sekwencyjnie: na profilu
`server` ok. 10 GB, 3 s w EXPLAIN z tabelami w pamięci podręcznej systemu; nowego indeksu na tych tabelach nie dodano.

### Konta w Keycloak

- Konta uzgadnia osobne polecenie `demo-data:accounts` (lokalnie `make seed-accounts [PROFILE=…]`, na klastrze `make -C
  infra/k8s accounts PROFILE=<profil z profiles.yaml>` po zgodzie użytkownika: Job `demo-data-run` z `DEMO_DATA_CONFIRM=accounts`
  i `DEMO_DATA_PROFILE`, bez zmian w danych sklepu). Skrypt `bin/generate-demo` ani `make seed-scale`
  go nie uruchamiają. Uruchamia się je, gdy zmienia się zbiór kont: inna liczba kont profilu, inne ziarno, wersja
  generatora zmieniająca losowanie osób albo nowy lub odtworzony Keycloak; przy niezmienionym zbiorze przebieg niczego
  nie zmienia, ale czyta całą listę członków. Zamówienia wskazują konta po identyfikatorach wyliczonych z ziarna,
  więc po zmianie ziarna albo profilu generowanie sklepu i uzgodnienie kont wykonuje się z tymi samymi opcjami.
- Polecenie tworzy pracowników (realm `backoffice`, bez ról realmu, aktywnych według planu) i klientów (realm `shop`) przez REST administratora
  Keycloaka (`partialImport`, `ifResourceExists=SKIP`, paczki po 2000, 4 strumienie), z identyfikatorem wyliczonym.
  Eksperyment na Keycloak 26.6.0 z Postgresem: identyfikator z importu zostaje, około 770 kont/s na komputerze
  użytkownika (1 mln w około 22 min).
- Żądania polecenia do Keycloaka idą własnym klientem HTTP (nie domyślnym klientem aplikacji z limitem 5 s na żądanie):
  `partialImport` paczki to jedna transakcja Keycloaka i nie odpowiada, dopóki się nie skończy, a na klastrze przy
  4 strumieniach trwa dłużej niż 5 s. Limit bezczynności żądania to 120 s, limit całego żądania 300 s (parametry
  `app.demo_data.keycloak_idle_timeout` i `app.demo_data.keycloak_max_duration` w `config/services.yaml`), więc
  zawieszony Keycloak nadal kończy polecenie błędem.
- Konta klientów są wyłączone, pracowników aktywne według planu, wszystkie bez poświadczeń (P5). Adres Keycloaka i login administratora z opcji albo zmiennych
  (`DEMO_DATA_KEYCLOAK_URL`, domyślnie `http://keycloak:8080`; login domyślnie `admin` jak w compose i Jobie
  `keycloak-config`). Hasło administratora pochodzi wyłącznie ze zmiennej `KC_BOOTSTRAP_ADMIN_PASSWORD` sekretu stosu:
  opcji w wierszu poleceń nie ma, bo argument jest widoczny na liście procesów; bez zmiennej polecenie kończy się błędem
  bez zmian i bez wypisania wartości. Nazwy realmów są opcjami polecenia
  (domyślnie `shop` i `backoffice`).
- **Własność (W1).** W każdym realmie generator zakłada (jeśli jej nie ma) grupę `demo-data-generated` z atrybutem
  opisu „konta generatora danych demo; nie dodawaj do niej innych kont”. Każde konto generatora należy do tej grupy od
  chwili utworzenia: przypisanie jest w tej samej reprezentacji konta w `partialImport`, a paczka jest zapisywana
  w jednej transakcji (eksperyment na Keycloak 26.6.0: paczka odrzucona przez błąd nie tworzy żadnego konta), więc nie
  ma konta generatora bez oznaczenia. Członkostwo nie zależy od ziarna ani od formatu nazwy; atrybutów użytkownika
  generator nie używa (Keycloak 26 domyślnie nie przechowuje atrybutów spoza profilu użytkownika, a realmów nie
  zmieniamy). Członkostwo nadaje wyłącznie generator; konto dodane do grupy ręcznie generator uzna za swoje.
- **Identyfikator niesie dane.** Identyfikator konta to UUID v5 z przestrzeni nazw i klucza `customer:<odcisk>:<n>`
  albo `staff:<odcisk>:<n>`, gdzie odcisk to skrót słowników osób i planu pracowników (`GENERATOR_VERSION` osób to `people-2`; odcisk pracowników `staffFingerprint()` dodaje plan, więc jego zmiana nie zmienia identyfikatorów klientów). Dział, role
  i aktywność pracownika są funkcją samego `n` (cykl 500 numerów), nie liczby kont.
  Ten sam identyfikator oznacza więc zawsze te same dane, a zamówienia liczą `customer_id` tą samą funkcją.
- **Reconciliacja (W1).** Każde uruchomienie polecenia robi to samo, niezależnie od poprzedniego przebiegu (inna
  przestrzeń nazw, liczba kont albo odcisk, przerwany krok, paczka odrzucona w połowie importu):
  1. zapewnia grupę;
  2. zbiera pełną listę członków grupy (stronami, bez zmian w trakcie, skróconą reprezentacją konta: po 20 000 kont) i wybiera spoza zbioru docelowego;
  3. usuwa wybranych po kolei, każde konto dopiero po odczycie jego grup i potwierdzeniu członkostwa (konto spoza
     grupy pomija i zgłasza, 404 pomija); bez grupy w realmie nic nie jest usuwane;
  4. importuje brakujące konta (`ifResourceExists=SKIP`) i sprawdza każdy wynik `SKIPPED`: konto pominięte, które nie
     należy do grupy albo ma inny identyfikator niż wyliczony, to konflikt.
  Po poleceniu realm ma dokładnie zbiór docelowy jako członków grupy, a konta spoza grupy są bez zmian.
- **Konflikt.** Nazwa użytkownika albo e-mail konta generatora zajęte przez konto spoza grupy (wynik `SKIPPED`)
  albo kolizja identyfikatora (paczka odrzucona, 409) kończy polecenie błędem z listą konfliktów; cudzego konta generator
  nie zmienia.
- Reset seedów kont nie usuwa; spójność kont z zamówieniami zapewnia to, że oba powstają z tej samej przestrzeni nazw,
  klucza i słowników (te same opcje profilu i ziarna).

### Zdjęcia (P6, P10)

- **Magazyn.** Prywatny bucket Cloudflare R2 użytkownika (bez publicznego dostępu i bez domeny publicznej), np.
  `shop-demo-photos`. Wersja puli to niezmienny obiekt `demo-photos/v<N>/photos.tar` (R2 nie ma wersjonowania obiektów
  S3, więc wersjonowanie to niezmienne klucze): wysyłka nie nadpisuje istniejącego klucza, a nowa pula to nowa
  wersja.
- **Manifest w repo.** `apps/api/fixtures/demo-data/photos.yaml`: wersja, klucz obiektu i lista plików z SHA-256
  pliku (archiwum to tylko transport), grupą typu, tekstem alternatywnym, `sourceId`, `variant`, stroną źródła, autorem i licencją. `sourceId` to
  `commons:<id strony pliku>` (dodatnia liczba całkowita), `variant` to `original`, `mirror`, `crop-left`,
  `crop-right`, `crop-top`, `crop-bottom`, `crop-center`, `mirror-crop-left`, `mirror-crop-right` albo
  `mirror-crop-center`, źródło to strona pliku `https://commons.wikimedia.org/wiki/File:…`, a licencja to `CC0 1.0`
  albo `Public domain`. Para `sourceId` i `variant` jest unikalna (to samo zdjęcie może wystąpić w wielu wariantach,
  każdy wariant ma własny plik i sumę), a wszystkie warianty jednego `sourceId` mają ten sam tekst alternatywny. Schemat jest zamknięty: nieznany klucz to błąd. Bez adresu bucketu i bez
  danych dostępu.
- **Dostęp.** Dwa tokeny API R2 ograniczone do tego bucketu: zapis i odczyt dla wysyłki puli, tylko odczyt dla
  generatora. Endpoint, nazwa bucketu i klucze są w pliku użytkownika poza repo (domyślnie
  `~/.config/shop/demo-photos.env`, zmienne `DEMO_PHOTOS_*`); narzędzia czytają go bez wypisywania wartości. Testy i CI
  biorą zdjęcia lokalne (`--local-photos`) i dostępu nie potrzebują.
- **Pobieranie.** Krok zdjęć każdego profilu najpierw sprawdza rozmiar archiwum w buckecie (HEAD, bez czytania pliku) względem
  limitu z manifestu (liczba plików × (blok nagłówka tar + 2 MiB zaokrąglone do bloku) + koniec archiwum, `PhotoPoolLoader::archiveLimit`;
  większe archiwum: błąd bez pobrania i bez zmian w Garage i bazie, także w `--preflight`); limit działa też w trakcie
  transferu (klient HTTP puli ma `on_progress`, `PhotoTransferLimit`: rozmiar z `Content-Length` albo przyjęte bajty ponad
  limit przerywają żądanie, zanim adapter S3 zapisze całość do `php://temp`), a `demo-data:photos:check --archive` odmawia
  archiwum ponad ten sam limit i usuwa je przed wysłaniem na R2; potem pobiera archiwum przez osobny filesystem Flysystem
  (adapter AsyncAws S3, już w zależnościach) z danymi odczytu ze zmiennych `DEMO_PHOTOS_*`, sprawdza SHA-256 każdego
  pliku i komplet plików z manifestu (niezgodność: błąd bez zmian w Garage i w bazie; archiwum około 1,6 GB rozpakowane
  do katalogu tymczasowego usuwanego po kroku, także po błędzie; opcja `--preflight` sprawdza tylko zmienne, manifest
  i obecność archiwum w buckecie, bez zmian), zapisuje każdy plik raz do Garage pod kluczem
  `originals/<sha256>.<rozszerzenie>` (format `FlysystemProductImageStorage`; test kontraktu) i odmawia pliku, który
  zapisałby się pod innym kluczem niż ten z manifestu (klucz to SHA-256 z manifestu i rozszerzenie nazwy pliku; pod tym
  kluczem produkty dostały już zdjęcia w kroku 1, który nie potrzebuje archiwum ani zmiennych `DEMO_PHOTOS_*`).
  W trakcie pobierania na dysku są dwie kopie archiwum (strumień `php://temp` adaptera i
  `photos.tar`), a szczyt miejsca w katalogu tymczasowym to około 2 × rozmiar archiwum (pobranie i rozpakowanie).
  Gdy bucket oryginałów ma już każdy klucz manifestu, krok kończy się bez pobierania archiwum: reset generatora nie
  usuwa oryginałów (`catalog:seed-demo --generator`), a klucze to skróty zawartości. Oryginały, do których nie odwołuje
  się żaden produkt (pliki poprzedniego katalogu seeda albo starszej wersji puli), zostają w buckecie; nic ich nie
  serwuje, bo adresy imgproxy powstają tylko z obrazów produktów.
  Bez zmiennych `DEMO_PHOTOS_*` każdy profil kończy się błędem przed pierwszym krokiem.
  Z opcją `--local-photos` (testy i CI) kroki produktów i zdjęć biorą 37 plików z `apps/api/fixtures/images` bez
  pobierania; krok produktów liczy ich klucze z tych plików.
- **Wysyłka.** Pulę (zdjęcia z Wikimedia Commons, przeskalowane, z wariantami, bez duplikatów: ta sama para `sourceId`
  i `variant` raz w puli) wysyła na R2 skrypt `apps/api/bin/upload-demo-photos` (`make upload-demo-photos DIR=…`; obraz
  `rclone` przypięty digestem w chartcie, `images.rclone`, `copyto --immutable`, więc istniejąca wersja nie zostanie nadpisana)
  z tokenem zapisu, a `photos.yaml` opisuje wysłaną wersję. Przed wysyłką `demo-data:photos:check` sprawdza katalog
  z manifestem (komplet plików, sumy) i każdy plik przechodzi te same reguły co upload w Catalog (typ po zawartości,
  rozmiar, wymiary). Archiwum ani zdjęcia puli nie trafiają do repo. Nowa pula to nowa wersja manifestu; wybór zdjęć
  z Commons idzie partiami z przerwami między pobraniami, a gdy Commons zacznie blokować pobieranie, zatrzymuje się,
  bez obchodzenia ochrony.

### Przebudowa indeksu wyszukiwarki

Przy 10 mln produktów przebudowa (`catalog:reindex`) trwa godzinami, więc pojedynczy przejściowy błąd zapisu partii
nie może jej przerywać:
- adapter Elasticsearcha (`ElasticsearchSearchIndexMaintenance::write`) ponawia pozycje partii z wyniku `transient`
  (`BulkResult`) i przejściowe błędy całego żądania, z odczekaniem podwajanym po każdej próbie (1, 2, 4, 8 s), do
  5 prób łącznie z pierwszą; zapis z `version_type: external_gte` jest bezpieczny do powtórzenia; trwały błąd albo
  wyczerpane próby kończą przebudowę błędem: nowy indeks jest usuwany, a alias zostaje na poprzednim;
- na czas wypełniania nowy indeks ma wyłączone odświeżanie (`refresh_interval: -1`), przywracane przed weryfikacją
  i przełączeniem aliasu;
- postęp (liczba dokumentów, tempo) i każde ponowienie są w logu (postęp co partię).
Opis szczegółowy: `docs/features/search/spec.md`.

## Środowiska

### Testy i lokalnie

- Testy API (`make -C apps/api test`; testy integracyjne generatora to suity `demo-data` i `demo-data-orders` (testy zamówień),
  pełne biegną na żądanie w `.github/workflows/demo-data.yml`, a standardowe CI uruchamia tylko grupę `demo-data-smoke`, po jednym teście na rodzinę kroków, w części `checks part api functional`; testy funkcjonalne w części `checks part api functional`) uruchamiają kroki `demo-data:*` z profilem `small` i zdjęciami lokalnymi (`--local-photos`)
  osobno, na bazie `shop_test`, bez `bin/seed-demo` i bez czyszczenia cache sklepu (worker i Varnish nie obsługują
  `shop_test`): w procesie testu, w transakcji testu, a test determinizmu przy innej liczbie procesów w osobnej grupie
  z czyszczeniem tabel po sobie. Polecenie kont w testach pracuje na tymczasowych realmach zakładanych i usuwanych przez
  test, nigdy na realmach stosu deweloperskiego, z przestrzenią nazw unikalną dla przebiegu testu (identyfikatory
  użytkowników są globalne w Keycloaku). Skrypt `bin/generate-demo` testuje się jak `bin/seed-demo`
  (`tests/Unit/Bin`, podstawiona konsola). Cały skrypt na prawdziwych usługach uruchamia `make seed-scale
  PROFILE=small` na stosie, w części 2 test dymny k3d.
- Stos E2E nie uruchamia generatora.
- Cel `make seed-scale [PROFILE=small]` (fragment `make/demo-data.mk`) uruchamia `bin/generate-demo` w kontenerze
  `api`, ze zmiennymi `DEMO_PHOTOS_*` z pliku użytkownika przekazanymi do procesu,
  a po nim `demo-data:verify` jako osobny krok (Keycloaka cel nie rusza; naruszenia albo błąd weryfikacji
  kończą cel błędem i niczego nie cofają). Po nim `make seed` przywraca dane, na których działają testy E2E. Cel
  `make seed-accounts [PROFILE=small]` uruchamia osobno `demo-data:accounts` z danymi administratora Keycloaka stosu
  (kontener `api` ma `KC_BOOTSTRAP_ADMIN_PASSWORD` z `.env.local`); konta trafiają do realmów `shop` i `backoffice`
  stosu, a `make seed` ich nie rusza.

### k3d (chart w profilach `ci` i `load`; część 2)

- Zawieszony CronJob `demo-data` tylko gdy `demoData.enabled` (profile `ci`, `load` i
  `prod`; na serwerze Job powstaje wyłącznie z celów `make -C infra/k8s generate` i `accounts`, które nie zmieniają stanu sklepu (zamyka go
  `close`, otwiera `open`): `docs/features/demo-scale/spec.md`): obraz api, skrypt chartu `files/scripts/demo-data.sh`, który
  uruchamia `bin/generate-demo` z profilem z `DEMO_DATA_PROFILE` (nazwa z `profiles.yaml`, podana przez tworzącego Job: chart nie ma
  wartości profilu) i chwilą odniesienia z wartości (dla `seed` `bin/seed-demo`) (dla `DEMO_DATA_CONFIRM=accounts` samo
  `demo-data:accounts`) i odmawia (kod 64) bez zmiennej `DEMO_DATA_CONFIRM` równej `generate`, `seed` albo `accounts`
  (ustawiają ją tylko `generate`, `accounts`, `load` i test dymny, więc Job utworzony ręcznie niczego nie kasuje),
  (po sygnale TERM zatrzymuje grupę procesów generatora: kod 75), sekret stosu, login administratora Keycloaka jak w Jobie `keycloak-config`, zasoby `resources.demoData`, jeden limit czasu
  `demoData.activeDeadlineSeconds` (24 h) dla każdego profilu, bez ponowień.
- `make -C infra/k8s load`: opcja `LOAD_DATA=seed|<profil z profiles.yaml>` (domyślnie `seed`, jak dziś). Dla pozostałych
  po `initialize` uruchamia Job generatora (profil przekazany w `DEMO_DATA_PROFILE`, bez progu miejsca) i czeka na niego (osobny limit czasu), potem pomiar jak dziś. Zamiast
  podnoszenia stanu wszystkich wariantów (dziś jedno `UPDATE` na każdym wariancie ze stanem, około 30 mln wierszy
  po generatorze) cel losuje porcje mapy strony, podnosi stan tylko wariantów produktów z tych porcji i przekazuje
  ich klucze k6. Cel tworzy w klastrze sekret odczytu puli zdjęć z pliku
  użytkownika (brak pliku: kod 2 przed utworzeniem klastra).
- **Zapas miejsca (W2).** `profiles.yaml` podaje dla profilu przewidywane szczytowe zużycie dysku (`diskPeakGb`:
  dane Postgresa, Elasticsearcha i Keycloaka, WAL, obrazy i klaster). Przed utworzeniem klastra cel sprawdza wolne
  miejsce w VM Dockera i na dysku hosta, na którym leży dysk VM (ścieżka z opcji, domyślnie katalog domowy; dysk VM
  Dockera Desktop rośnie w miarę zapisu, więc granicą jest host). Oba muszą mieć co najmniej 1,25 × `diskPeakGb`;
  inaczej cel kończy się kodem 2 bez startu, z wymaganym i dostępnym miejscem w komunikacie. W trakcie przebiegu miejsca nikt nie
  pilnuje. Szczytowe zużycie dysku, z którego uaktualnia się `diskPeakGb`, odczytuje się z metryk węzła (`node-stats.log`)
  po przebiegu. Próbniki pamięci i CPU (`top.log`, `node-stats.log`) działają
  od chwili, gdy klaster jest gotowy, więc obejmują generator. Wartości `diskPeakGb`: `medium` 28 GB, `server` 171 GB i `full` 366 GB. Każda to suma szczytu przebiegu `medium`
  z 2026-11-19 bez pól treści produktów (20,52 GB zmierzone; `server` i `full` jego ekstrapolacja, rachunek w „Wyniki
  przebiegu `medium`”), szacunku przyrostu od tych pól i indeksu SKU i dokumentów zamówień zmierzonych na `medium`
  („Rozmiar i czas pól treści produktów”) i przyrostu od magazynów („Przyrost od magazynów”). Wszystkie
  trzy są szacunkiem niezweryfikowanym przebiegiem po zmianie generatora.
- **Uśpienie komputera.** Gdy komputer się usypia, VM Dockera staje razem z nim, a czasy i przepustowość pomiaru są
  bezwartościowe, choć nic w wynikach tego nie pokazuje. Dlatego na macOS cel przez cały przebieg blokuje uśpienie
  z bezczynności, a na zasilaniu sieciowym także systemowe (`caffeinate -ims -w <pid skryptu>`); nie chroni przed
  zamkniętą klapą ani uśpieniem ręcznym, więc przy pomiarze klapa ma być otwarta, a komputer podłączony do prądu.
  Na innych systemach cel nic nie blokuje i bez błędu, a `environment.txt` w linii `sleep lock:` mówi, co zrobiono. Na końcu cel szuka przerw w odczytach, które sam zbiera (`node-stats.log` od chwili, gdy klaster jest gotowy,
  oraz koniec przebiegu): odstęp dłuższy niż 120 s to uśpienie. Przerwy trafiają do `environment.txt` (linia `host sleep:`, także gdy ich nie było) i jako ostrzeżenie na
  standardowe wyjście błędów, a przebieg doprowadzony do końca kończy się kodem 1, nie 0: wyniki zostają w `LOAD_OUT`,
  ale czasów nie wolno używać. Przebieg, który i tak padł, zachowuje swój kod i tylko nazywa przerwę. Kody wyjścia
  (także INT i TERM): nagłówek `scripts/load.sh`.
- **Odporność przebiegu.** Cel na starcie usuwa kontener k6 i `environment.txt` po poprzednim przebiegu tego worktree
  (zabity SIGKILL nie sprząta), a pod generatora, którego scheduler nie może umieścić (`Unschedulable`), kończy przebieg
  od razu (kod 2), nie dopiero po limicie Joba.
- Wynik `load` zawiera czasy kroków generatora i rozmiary tabel i indeksów (do raportu).

### Pomiar k6 (część 2)

- `load/lib/data.js` bierze porcje z indeksu mapy strony `/sitemap.xml` (albo z opcji, gdy podaje je `load`),
  produkty z losowych plików porcji (`/sitemaps/products/<klucz>.xml`), nazwy do fraz wyszukiwania z danych tych
  produktów w API, a facety z listingu kategorii, nie z listingu całego katalogu; liczba porcji i produktów z opcji.
  Na danych z seeda wynik jak dziś (`make load-smoke`).

### Wyniki przebiegu `medium` (część 2)

Pomiar `make -C infra/k8s load LOAD_DATA=medium` (1 mln produktów, 1 mln zamówień, 100 tys. klientów, k3d na komputerze
użytkownika) opisuje raport `docs/reports/demo-load-medium-2026-11-19.md`: czasy kroków i tempo generatora, rozmiary tabel
i indeksów, dysk, pamięć i CPU podów oraz wyniki k6. Z pomiaru wynikają:

- **`diskPeakGb`.** Szczyt zużycia dysku w VM Dockera względem odczytu sprzed startu, zaokrąglony w górę
  do pełnego GB: `medium` 21 GB (generator bez pól treści produktów; `diskPeakGb` `medium` w `profiles.yaml` to ta liczba
  plus szacowany przyrost od tych pól, niżej). Zmierzono go przy obrazach z cache, więc zimna budowa dodaje warstwy obrazów.
- **Limit Joba.** Około dwukrotność czasu Joba generatora (`medium`: 1731 s), w górę do pełnej godziny: `medium` 1 h.
- **Limit pamięci Joba** (`resources.demoData`) zostaje zapasem dla `server` i `full`, których zużycia pamięci nie
  zmierzono.

**Ekstrapolacja `server` i `full` (niezweryfikowana pomiarem).** Liniowa z wartości `medium`; produkty, warianty,
klienci i konta ×10 (oba profile), zamówienia ×10 (`server`) albo ×50 (`full`):

| Składnik `medium` | `medium` | `server` | `full` |
|---|---|---|---|
| tabele produktowe i Elasticsearch (×10) | 6,48 GB | 64,8 GB | 64,8 GB |
| tabele zamówieniowe | 3,44 GB | 34,4 GB | 171,7 GB |
| klienci i Keycloak (×10) | 0,29 GB | 2,9 GB | 2,9 GB |
| stały narzut (obrazy, klaster, pula zdjęć, WAL) | 10,31 GB | 10,31 GB | 10,31 GB |
| razem (szczyt bez pól treści produktów) | 20,52 GB | 112,4 GB | 249,7 GB |

Do tej sumy dochodzi przyrost od pól treści produktów i indeksu SKU (szacunek, niżej), z którego wychodzi `diskPeakGb`.

Czas generatora: kroki produktowe (produkty, zdjęcia, ceny, stany: 303 s) ×10, przebudowa indeksu (447 s) ×10,
zamówienia i sprzedaż (173 s) ×10 albo ×50, a `demo-data:verify` (596 s, przy założeniu, że połowa przypada na
produkty, a połowa na zamówienia) ×10 albo ×30. Wychodzi około 15 200 s (4,2 h) dla `server` i około 34 000 s
(9,5 h) dla `full`; konta (162 s dla 100 tys. kont, osobna operacja) nie wchodzą do tej sumy; limity Joba (9 h i 20 h) dają około dwukrotny zapas. Założenia nie sprawdzono:
indeksy B-drzewa, scalanie segmentów Elasticsearcha i weryfikacja mogą rosnąć szybciej niż liniowo.

Założenia rachunku dysku: część ruchów magazynowych (rezerwacja, zatwierdzenie, zwolnienie) skaluje się
z zamówieniami, nie z produktami, a rachunek skaluje wszystkie ruchy z produktami (×10): dla `full` to niedoszacowanie
rzędu kilku GB, w granicach zapasu 1,25.

### Rozmiar i czas pól treści produktów (PRODUCT-DATA, etap 1)

Pomiary i szacunki do `docs/features/product-data/spec.md` („Skala i dane na serwerze”, p. 3–5): co do rozmiaru
i czasu zmienia generator, który pisze markę, opis, parametry, SKU i EAN („Treść produktów i kody wariantów”). Różnica
jest liczona względem generatora bez tych pól na tym samym ziarnie (`8d3b6f1e-5a27-4c90-b1e4-7f02a96c35d8`), chwili
odniesienia `2026-11-17T00:00:00Z` i 4 procesach, na tym samym komputerze (macOS, Docker Desktop: 16 CPU, 31 GiB
pamięci, Postgres 18.6 z ustawieniami domyślnymi: `shared_buffers` 128 MB, `max_wal_size` 1 GB) i na stosie Compose
(nie k3d). Indeks unikalny SKU istnieje podczas ładowania. Rozmiary podaje `pg_relation_size` (sterta, TOAST i każdy
indeks osobno) i `pg_total_relation_size` (razem), po kroku, bez `VACUUM` i `ANALYZE`; GB to 10^9 bajtów.

**Pomiar 1: `small`, pełny przebieg generatora** (`make seed-scale PROFILE=small ANCHOR=2026-11-17T00:00:00Z
PROCESSES=4`, czyli `bin/generate-demo` ze wszystkimi krokami; 2 191 produktów, w tym 191 z seeda, i 7 081 wariantów).
Pomiar wykonano, gdy osobny krok zdjęć raz aktualizował każdy wiersz produktu, więc sterta zawiera martwe wersje
wierszy (dziś zdjęcia są w wierszu od zapisu produktu i tych wersji nie ma). Jeden przebieg przed i jeden po, bajty:

| Relacja | Część | Bez pól treści | Z polami treści |
|---|---|---|---|
| `catalog_product` | sterta | 2 170 880 | 5 300 224 |
| | TOAST (sterta, indeks) | 0, 8 192 | 0, 8 192 |
| | indeksy (9; największy `name_trgm`) | 5 120 000 (`name_trgm` 4 046 848) | 4 456 448 (`name_trgm` 3 391 488) |
| | razem | 7 356 416 | 9 789 440 |
| `catalog_product_variant` | sterta | 753 664 | 892 928 |
| | TOAST (sterta, indeks) | 0, 8 192 | 0, 8 192 |
| | `catalog_product_variant_sku_key` (SKU) | 73 728 | 352 256 |
| | pozostałe indeksy (`pkey`, `position_key`, `values_key`) | 1 212 416 | 1 220 608 |
| | razem | 2 080 768 | 2 506 752 |

W przeliczeniu na wiersz: tabela produktów 3 358 B → 4 468 B na produkt, tabela wariantów 294 B → 354 B na wariant;
sterta produktów 991 B → 2 419 B na produkt. Przyrost sterty (1 428 B) jest większy niż w pomiarze 2 (779 B), bo ówczesny krok
zdjęć zostawiał martwą wersję każdego wiersza: ponad przyrost wiersza dochodziła druga kopia o około 650 B na produkt.
Opis (300–600 znaków) i parametry (3–6 par) mieszczą się w wierszu poniżej progu TOAST, więc TOAST jest pusty.

**Pomiar 2: `medium`, kroki katalogu** (`bin/seed-demo`, `demo-data:categories`, potem `demo-data:products` w 4 procesach
`--worker=i --workers=4`, tak jak woła je `bin/generate-demo`; bez zdjęć, cen i zamówień; 1 000 191 produktów, w tym
191 z seeda, i 3 009 350 wariantów; średnia z 3 przebiegów bez pól treści i 4 z polami, rozrzut rozmiaru między
przebiegami poniżej 0,5%), MB:

| Relacja | Część | Bez pól treści | Z polami treści | Różnica |
|---|---|---|---|---|
| `catalog_product` | sterta | 396,3 | 1 175,4 | +779,1 |
| | TOAST | 0 | 0 | 0 |
| | indeksy (9) | 460,1 | 476,5 | +16,4 |
| | razem | 856,6 | 1 652,3 | +795,7 |
| `catalog_product_variant` | sterta | 313,0 | 387,5 | +74,5 |
| | TOAST | 0 | 0 | 0 |
| | `catalog_product_variant_sku_key` (SKU) | 30,2 | 167,1 | +136,9 |
| | pozostałe indeksy (`pkey`, `position_key`, `values_key`) | 495,3 | 494,1 | −1,1 |
| | razem | 838,6 | 1 048,9 | +210,3 |

Indeks SKU bez pól treści ma wpisy `NULL` dla każdego wariantu (10 B na wariant); z polami ma 55,5 B na wariant. Jedyny
indeks produktów, który się zmienił, to `catalog_product_name_trgm_idx` (`medium`: 125,5–125,7 MB w 3 przebiegach bez pól, 141,5–142,9 MB w 4 z polami, czyli różnica systematyczna +16,6 MB;
w `small` odwrotnie, −0,7 MB w jednym przebiegu; indeks jest po nazwie, której nowe pola nie zmieniają, przyczyny nie badano),
pozostałe różnią się o mniej niż 1 MB. Rachunek niżej bierze przyrost w całości, także tę różnicę.

**Bajty na produkt i na wariant (pomiar 2: `medium`, kroki katalogu, bez zdjęć, cen i zamówień).** Tabela produktów:
856 B → 1 652 B na produkt (+796 B, z tego sterta +779 B). Tabela wariantów: 279 B → 349 B na wariant (+70 B: sterta
+25 B, indeks SKU +46 B). Przyrost na produkt z jego wariantami (3,009 na produkt) to 1 006 B, czyli rząd 1 kB, który
dawał rachunek z budżetów („Skala i dane na serwerze” w specyfikacji PRODUCT-DATA); wszystkie tabele i indeksy katalogu
razem: 1 695 B → 2 701 B na produkt z wariantami.

**Rachunek przyrostu szczytu dysku (szacunek).** `diskPeakGb` to szacunek szczytu całego stosu w trakcie generowania, nie
rozmiar tabel po nim (tabele po kroku to część rachunku, nie szczyt). Przyrost szczytu składa się z:

| Składnik | Podstawa | `medium` | `server` | `full` |
|---|---|---|---|---|
| tabele i indeksy produktów | +796 B × produkty (pomiar 2) | 0,80 GB | 7,96 GB | 7,96 GB |
| tabele i indeksy wariantów, w tym indeks SKU | +70 B × warianty (3,009 na produkt; pomiar 2) | 0,21 GB | 2,10 GB | 2,10 GB |
| WAL nowych kolumn i indeksu SKU | zapis kroku produktów 8,93 → 10,84 GB na `medium` (+1,91 GB), ale na dysku WAL trzyma `max_wal_size` (1 GB, chart go nie zmienia, bez archiwizacji WAL), więc szczytu nie zwiększa; zawiera go stały narzut 10,31 GB | 0 | 0 | 0 |
| **przyrost szczytu** | | **1,79 GB** | **17,85 GB** | **17,85 GB** |
| dokumenty zamówień (krok 9): tabela z indeksami | 1 455 B na dokument (pomiar `medium` 2026-12-07: 977 681 dokumentów, 1,42 GB), dokumenty to 93,7% zamówień (faktury) i 4,2% (korekty) | 1,42 GB | 14,24 GB | 71,2 GB |
| dokumenty zamówień: WAL kroku | jedna transakcja; `medium` zapisał 1,92 GB WAL, poniżej `max_wal_size` (8 GB, `infra/postgres/postgresql.conf`), więc cały zostaje do punktu kontrolnego; większy profil najwyżej `max_wal_size` | 1,92 GB | 8 GB | 8 GB |
| szczyt bez pól treści | tabela „Ekstrapolacja `server` i `full`” wyżej | 20,52 GB | 112,4 GB | 249,7 GB |
| razem bez magazynów | | 25,64 GB | 152,49 GB | 346,75 GB |
| przyrost od magazynów | „Przyrost od magazynów” niżej | 1,84 GB | 18,37 GB | 18,52 GB |
| **razem, w górę do pełnego GB (`diskPeakGb`)** | | **27,48 → 28 GB** | **170,86 → 171 GB** | **365,27 → 366 GB** |

Wszystkie trzy wartości `diskPeakGb` są szacunkiem niezweryfikowanym przebiegiem po zmianie generatora: przyrost tabel
pochodzi z pomiaru `medium` skalowanego liniowo, a WAL to założenie. Sumy w tabeli wyżej (przyrost szczytu i `diskPeakGb`)
powstały z rachunku, który liczył jeszcze drugą kopię przyrostu wiersza produktu po osobnym kroku zdjęć (779 B × produkty:
0,78 GB dla `medium`, 7,79 GB dla `server` i `full`). Generator już jej nie zostawia (zdjęcia są w wierszu od zapisu
produktu), więc te wartości są teraz górną granicą; nie przeliczono ich po zmianie. Założenie o WAL
(przyrost 0): `max_wal_size` jest limitem miękkim, więc przy zapisie większym o 21% WAL może go chwilowo przekroczyć;
nie mierzono, o ile; zakładamy, że ewentualny nadmiar mieści się w zapasie 1,25. Sprawdzenie wolnego
miejsca przed startem (wolne ≥ 1,25 × `diskPeakGb`) wymaga więc dla `medium` 35 GB, dla `server` 213,75 GB, dla `full` 457,5 GB.

**Przyrost od magazynów (pomiar 2026-12-07).** Generator kładzie stan wariantu w 1, 2 albo 3 ze 100 magazynów (średnio
1,5; `docs/features/warehouses/spec.md`, D7). Pomiar: PostgreSQL 18 projektu, po 1 mln wierszy w kopiach tabel
(`LIKE … INCLUDING ALL`) w kształcie generatora, rozmiar z `pg_total_relation_size`, w transakcji wycofanej po pomiarze.

| Składnik | Pomiar na 1 mln wierszy | Na wariant ze stanem |
|---|---|---|
| `inventory_warehouse_stock` z PK i indeksem `warehouse_id`, 1,5 wiersza | 147 MB | 220 B |
| dodatkowe przyjęcia otwarcia (`opening:<wariant>:MAG-NNN`) w `inventory_stock_movement` z indeksami, 0,5 wiersza | 398 MB | 199 B |
| tymczasowa tabela kroku `demo_stock_place` (do końca kroku, więc w szczycie), 1,5 wiersza | 139 MB | 208 B |
| `warehouse_id` w pierwszym przyjęciu otwarcia | | 16 B |
| **razem** | | **643 B** |

Do tego 16 B `warehouse_id` w każdym ruchu okna (zatwierdzenia mają magazyn, reszta wartość pustą bez miejsca:
liczone w górę jako 16 B na każdy ruch). Wariantów ze stanem jest ok. 92,25% wariantów (27,76 mln przy 10 mln
produktów), WAL jak wyżej bez przyrostu.

| | `medium` | `server` | `full` |
|---|---|---|---|
| warianty ze stanem × 643 B | 2,776 mln: 1,79 GB | 27,76 mln: 17,85 GB | 27,76 mln: 17,85 GB |
| ruchy × 16 B | 3,24 mln: 0,05 GB | ok. 32,4 mln: 0,52 GB | ok. 42 mln: 0,67 GB |
| **przyrost od magazynów** | **1,84 GB** | **18,37 GB** | **18,52 GB** |

Liczbę ruchów `medium` daje raport `docs/reports/demo-load-medium-2026-11-19.md`; dla `server` i `full` to przyjęcia
otwarcia ze skali produktów i ruchy okna ze skali zamówień (szacunek).


**Czas kroku `demo-data:products`, `medium`, 4 procesy** (od startu pierwszego procesu do końca ostatniego, bez resetu
i kategorii; indeks SKU obecny):

| Wariant | Przebiegi (s) | Średnia |
|---|---|---|
| bez pól treści (5 przebiegów) | 36,97; 37,28; 39,91; 33,72; 33,91 | 36,4 s |
| z polami treści (6 przebiegów) | 42,85; 42,93; 41,02; 41,10; 41,90; 39,59 | 41,6 s |
| z polami treści, bez indeksu SKU (2 przebiegi, pomiar uzupełniający na lokalnej bazie, indeks usunięty i odtworzony) | 38,72; 39,54 | 39,1 s |

Różnica to pomiar `medium`: około +5 s (+14%), z czego około połowa przypada na indeks SKU (+2,5 s), a reszta na
szersze wiersze (+2,7 s). Rozrzut między przebiegami tego samego kodu wynosi około 6 s (komputer dzielił CPU i dysk
z innymi stosami), więc różnicę trzeba czytać jako rząd wielkości, nie jako dokładną liczbę. Indeks SKU (167 MB) nie mieści
się w `shared_buffers` (128 MB) już przy `medium`.

Czas dla `server` i `full` (oba mają 10 mln produktów, kroki katalogu nie zależą od zamówień) to szacunek ×10,
niezweryfikowany: krok produktów około 6 min bez pól treści i około 7 min z nimi na tym komputerze, a na serwerze demo,
gdzie krok `medium` zajął około 2 min (`docs/reports/demo-scale-medium-worf-2026-11-20.md`), około 20 min i około 23 min,
czyli przyrost około 3 min. Przy 128 MB `shared_buffers` (chart ich nie ustawia) indeks SKU `server` (około 1,7 GB)
jest kilkanaście razy większy od pamięci podręcznej bazy, a drzewo ma o poziom więcej niż przy `medium`, więc koszt
wpisu może rosnąć szybciej niż liniowo; kolejność SKU (numer produktu na początku) ogranicza to, bo wiersze części
trafiają do sąsiednich stron. Odniesienie: limit Joba `server` to 24 h (`docs/features/demo-scale/spec.md`) przy prognozie 11 h
(`docs/reports/demo-scale-medium-worf-2026-11-20.md`), więc przyrost rzędu kilku minut to około 0,5% prognozy;
nawet kilkukrotnie większy nie zbliża Joba do limitu.

Kroki cen, promocji i zamówień przechodzą generator produktów bez opisu i parametrów (`withContent: false`: te dwa pola
mają własny strumień liczb, więc pominięcie ich nie zmienia żadnej innej wartości; test `ProductGeneratorTest`). Opis
i parametry liczy tylko krok produktów, który je zapisuje.

Pomiar `server` i `full` nie został wykonany; szczyt dysku całego stosu po zmianie generatora też nie (`medium` na k3d
powtórzy DEMO-SCALE).

## Model zagrożeń

- **Aktywa i strony.** Konta w Keycloak (logowanie i reset hasła) przed osobami z internetu; adresy e-mail osób
  przed wysyłką z demo; dane w klastrze przed przypadkowym zastąpieniem.
- **Stan obecny (bez zmian w epiku).** Hasło administratora Keycloaka (`KC_BOOTSTRAP_ADMIN_PASSWORD`) jest we
  wspólnym sekrecie stosu, z którego czytają je tylko Keycloak, Job `keycloak-config` i Job generatora (zestawy kluczy
  `shop.secretEnv` w `_helpers.tpl`); epik nie dodaje nowej drogi do niego.
- **Drogi ataku w zakresie:**
  - logowanie na wygenerowane konta albo reset ich hasła: konta wyłączone i bez poświadczeń (P5); sprawdzenie: test
    integracyjny na Keycloaku (wygenerowany klient jest wyłączony, nie ma poświadczeń, logowanie i żądanie resetu
    nie dają sesji ani e-maila);
  - wysyłka e-maili do prawdziwych osób: adresy wyłącznie w domenach zarezerwowanych, generator nie publikuje
    zdarzeń; sprawdzenie: test generatora (każdy e-mail kończy się `@example.(com|net|org)`) i pusty outbox po `small`;
  - przypadkowe zastąpienie danych: CronJob `demo-data` zawieszony we wszystkich profilach, które go mają (`ci`,
    `load`, `prod`), a jego skrypt odmawia bez `DEMO_DATA_CONFIRM` (kod 64); sprawdzenie: test renderu
    (`suspend: true`) i test skryptu; na serwerze Job powstaje tylko z celu `generate` po zgodzie użytkownika
    (`docs/features/demo-scale/spec.md`, „Ochrona przed przypadkowym uruchomieniem”);
  - podmiana zdjęć puli: SHA-256 każdego pliku w repo; sprawdzenie: test kroku zdjęć z niezgodną sumą pliku
    i z brakującym plikiem (błąd bez zmian);
  - wyciek danych dostępu do bucketu puli: tylko w pliku użytkownika poza repo i w sekrecie jednorazowego klastra k3d,
    token generatora tylko do odczytu jednego bucketu; sprawdzenie: test, że manifest ani logi kroku nie zawierają
    wartości `DEMO_PHOTOS_*`;
  - usunięcie albo zmiana prawdziwego konta przez sprzątanie kont (W1): generator usuwa tylko członków grupy
    `demo-data-generated` po potwierdzeniu członkostwa, a import nie nadpisuje istniejących kont, a każdy pominięty import jest sprawdzany; sprawdzenie: test
    integracyjny na Keycloaku (konto spoza grupy z nazwą w formacie generatora i z identyfikatorem wyliczonym z ziarna,
    konto zwykłe i konto jak z `create-admin` przetrwają każdy wariant ponownego generowania i sprzątania bez zmian;
    bez grupy w realmie nic nie jest usuwane);
  - odczyt zamówień gości po wyliczonym tokenie dostępu albo przez powtórzenie złożenia z wyliczonym kluczem
    idempotencji: tokeny i klucze idempotencji zamówień i płatności losowe, nie z publicznego ziarna; sprawdzenie:
    test (dwa przebiegi z tym samym ziarnem dają różne tokeny i klucze; żądanie złożenia odtworzone z ziarna nie zwraca
    istniejącego zamówienia).
- **Poza zakresem.** Rozdzielenie sekretu administratora Keycloaka od sekretu aplikacji (#485); przejęty węzeł albo
  obraz zewnętrzny.

## Kryteria akceptacji

1. Kroki generatora z profilem `small` kończą się kodem 0 w testach API; dwa uruchomienia z tą samą chwilą
   odniesienia dają identyczne wiersze generatora (suma kontrolna każdej tabeli bez wierszy seeda, tokenów dostępu
   gości i kluczy idempotencji), także przy innej liczbie procesów; `bin/generate-demo` przerywa się na błędzie kroku
   i na błędzie jednej z równoległych części, a w `prod` bez `--force-reset` odmawia (test skryptu).
2. `demo-data:verify` przechodzi po `small` i wykrywa każde naruszenie z listy (wstrzyknięte w teście).
3. Wygenerowane dane czytają i zmieniają prawdziwe ścieżki: strona produktu z ogona, listing kategorii,
   wyszukiwarka, lista zamówień w panelu z filtrami, szczegół zamówienia z historią i płatnością, wysyłka i anulowanie
   wygenerowanego zamówienia `paid` przez API panelu, historia zamówień klienta (token z `sub` wygenerowanego
   klienta), historia cen i stanów wariantu, cena Omnibus wariantu z ogona po zaplanowaniu promocji przez API
   panelu (z wygenerowanej historii cen i zakończonych promocji).
4. Każde wygenerowane zamówienie (z historią statusów), płatność, stan, cena, promocja i kod rabatowy profilu `small`
   odtwarza się przez repozytorium modułu bez błędu (wartości enumów, warunki agregatów).
5. Testy kontraktu: reguły spoza warstw Domain powtórzone w generatorze dają te same wyniki co kod modułów (klucz
   zdjęcia, klucz wartości wariantu, ścieżka kategorii); reguły Domain generator woła wprost (P1a). Brak
   kolumny `NOT NULL` bez wartości domyślnej odrzuca `COPY`, więc wyłapuje go kryterium 1.
6. Rozkłady na `small` w tolerancjach z testu: udział zamówień gości, statusy według wieku, zwroty i anulowania,
   kody rabatowe, produkty bez zdjęć i szkice, warianty bez stanu.
7. Konta: wygenerowani klienci i pracownicy należą do grupy `demo-data-generated`, mają wyliczone identyfikatory
   i role pracowników według numeru konta, są wyłączeni i bez poświadczeń; ponowne uruchomienie z tymi samymi opcjami
   nic nie zmienia. Test integracyjny na Keycloaku, na tymczasowych realmach i z unikalną przestrzenią nazw (W1): po
   każdym przebiegu (inna przestrzeń nazw, mniejsza i większa liczba kont, inny odcisk, przerwany krok, paczka
   odrzucona w połowie importu, liczba kont większa niż strona listy członków; osobne polecenie, które skrypt generatora nie woła) członkami grupy są dokładnie konta
   zbioru docelowego z bieżącymi danymi, a konta spoza grupy (z kryterium modelu zagrożeń) są bez zmian; nazwa albo
   e-mail zajęte przez konto spoza grupy kończą polecenie błędem z listą.
8. Przebudowa indeksu ponawia przejściowe błędy (pozycje partii i całe żądanie) i kończy się sukcesem po kilku
   nieudanych próbach; trwały błąd i wyczerpane próby kończą przebudowę błędem (nowy indeks usunięty, alias bez zmian).
9. (część 2) Chart: CronJob `demo-data` zawieszony, tylko z `demoData.enabled`, z zasobami i limitem czasu z wartości (bez profilu); profil
   `load` bez kopii; `make -C infra/k8s check` przechodzi, a test renderu łapie brak `suspend` (CronJob w `prod`:
   DEMO-SCALE, kryterium 1).
10. (część 2) `make -C infra/k8s load` z `LOAD_DATA`: ścieżki błędu (nieznany profil, Job generatora zakończony błędem albo
    po czasie) testowane jak istniejące ścieżki `load`; bez opcji działa jak dziś. Zapas miejsca (W2): test skryptu
    odmawia startu, gdy VM albo host ma mniej niż 1,25 × `diskPeakGb` (także dokładnie na granicy minus 1 GB),
    i przerywa przebieg z kodem 2, gdy w trakcie miejsce spada poniżej progu (miejsce podawane przez podmienione
    polecenie w teście).
11. (część 2) Przebieg `LOAD_DATA=medium` w zadaniu (k3d na komputerze użytkownika) kończy się kodem 0; PR podaje tempo
    ładowania (wiersze/s na tabelę), czas kont i przebudowy indeksu, rozmiary, szczyt pamięci Postgresa i Joba,
    uaktualnione `diskPeakGb` i ekstrapolację dla `server` i `full` opisaną jako niezweryfikowana (W3).
12. (część 2) `load/lib/data.js` działa na danych z seeda jak dziś (`make load-smoke` w CI).
13. Dokumentacja części 1: `docs/vision.md` („Dane demo”: generator i profile), `apps/api/CLAUDE.md` (moduł
    `DemoData`, wyjątki persystencji i outboxu, komendy, sposób testów), `docs/features/search/spec.md`. Część 2:
    `docs/vision.md` („Skala docelowa”: pomiar na danych w skali, pomiar `full` odłożony; bez twierdzenia, że pełna
    skala jest zweryfikowana, W3), runbook `infra/k8s/README.md`
    i komentarz przy celu make (opis `LOAD_DATA` i CronJoba `demo-data`), `infra/k8s/CLAUDE.md` (tylko zasada, np.
    wymóg zgody użytkownika), `docs/features/hardening/spec.md` (opis `load`), `load/README.md`.
14. `make seed-scale PROFILE=small` na stosie (z plikiem puli zdjęć) kończy się kodem 0 (cały skrypt na prawdziwych usługach), a `make seed`
    po nim przywraca dane E2E.
15. Pula zdjęć (P10): obiekt archiwum w prywatnym buckecie istnieje pod kluczem z manifestu, sumy plików zgadzają
    się z manifestem, pula ma 4317 plików (1142 zdjęcia i ich warianty) bez powtórzonej pary `sourceId` i `variant` i 100–300
    plików na grupę zdjęć (test pliku `photos.yaml`: 3500–4500 plików), każdy plik spełnia reguły
    uploadu Catalog, bucket nie ma dostępu publicznego, a skrypt wysyłki
    przekazuje `--immutable` (test skryptu z podstawionym `docker`).

## Ryzyka

Hipotezy z analizy kodu do sprawdzenia pomiarem (P2), z miejscami w kodzie:
- **H1.** Listing i wyszukiwarka sklepu liczą dokładną liczbę wyników i agregacje zagnieżdżone przy każdym chybieniu
  cache; strona główna bez kategorii agreguje cały katalog (`ProductSearchQuery.php:36,117-184`), limit zapytania
  2 s, sterta Elasticsearcha 2 GB w `prod`.
- **H2.** Stronicowanie sklepu bez górnej granicy (`ListProductsQuery.php:40-41`, `Pagination.tsx`): przy 10 mln
  produktów setki tysięcy stron, każda z pełnym zapytaniem.
- **H3.** Pulpit panelu co 30 s (`useDashboard.ts:27`) liczy kolejki ograniczone do 1000 wierszy po indeksach list,
  a liczbę produktów szacuje ze statystyk tabeli (`PostgresProductTableStatistics.php:20`, bez `COUNT(*)`); do sprawdzenia
  pomiarem, czy to wystarcza przy 10 mln produktów.
- **H4.** Wyszukiwarka produktów w panelu z filtrem kategorii (`DbalBackofficeProductSource.php:35-43`): warunek
  `OR` z `EXISTS` nie jest warunkiem indeksu.
- **H5.** Przebudowa indeksu trwa godzinami (około 208 tys. wywołań `GetProductOffers` przy 10 mln produktów); ten
  epik zmniejsza ryzyko przerwania, nie czas.
- Brak `statement_timeout` na połączeniu bazy; czyszczenie całego cache sklepu przy każdym wydaniu; `count(*)` na
  pełnych tabelach w Jobie `initialize` przy każdym wdrożeniu.
- Rozmiary i czasy `server` i `full` to ekstrapolacja z przebiegu `medium` (sekcja „Wyniki przebiegu `medium`”), nie
  pomiar; `server` zmierzy dopiero przebieg na serwerze demo (DEMO-SCALE, jako pomiar tego serwera), a `full` nie ma
  pomiaru (odłożony, W3).
- Usuwanie kont generatora po zmianie przestrzeni nazw albo słowników to do miliona pojedynczych wywołań REST
  Keycloaka, a każdy przebieg polecenia kont przegląda pełną listę członków grupy. Dla 100 tys. kont polecenie trwało
  162 s; czasu dla miliona kont nie zmierzono.

## Wymagane przed startem

- Prywatny bucket Cloudflare R2 na pulę zdjęć (P10), bez dostępu publicznego, i dwa tokeny API ograniczone do niego:
  zapis i odczyt (wysyłka puli) oraz tylko odczyt (generator); endpoint, bucket i klucze w pliku
  `~/.config/shop/demo-photos.env` (zmienne `DEMO_PHOTOS_ENDPOINT`, `DEMO_PHOTOS_BUCKET`,
  `DEMO_PHOTOS_WRITE_ACCESS_KEY_ID`, `DEMO_PHOTOS_WRITE_SECRET_ACCESS_KEY`, `DEMO_PHOTOS_ACCESS_KEY_ID`,
  `DEMO_PHOTOS_SECRET_ACCESS_KEY`) — zakłada je użytkownik (wartości nigdy nie przechodzą przez rozmowę).
- Pobieranie zdjęć z Wikimedia Commons (tylko CC0 1.0 i domena publiczna) bez klucza API, przez publiczne API Commons
  z limitami zapytań i nagłówkiem `User-Agent`, potrzebne tylko do wyboru nowej puli (sekcja „Zdjęcia”).
- (część 2) Przebieg `LOAD_DATA=medium` w zadaniu: Docker na komputerze użytkownika z co najmniej 10 CPU, 20 GiB pamięci
  (wymagania `load`) i około 35 GB wolnego miejsca (1,25 × `diskPeakGb` `medium`, W2) w VM i na dysku komputera; przebieg `medium` z 2026-11-19
  miał 16 CPU, 31 GiB pamięci, w VM około 894 GB i na dysku komputera około 185 GB wolnego.

## Po epiku

Kroki sesji za zgodą użytkownika, nie zadania AO:
1. Dane w skali na serwerze demo: `generate PROFILE=medium`, po analizie `PROFILE=server`
   (`docs/features/demo-scale/spec.md`, „Przebieg na serwerze”).
2. Pomiar `full` (W3) na k3d jest odłożony: `make -C infra/k8s load LOAD_DATA=full` na komputerze użytkownika, raport
   w `docs/reports/`. Cel sam odmówi startu bez zapasu miejsca (W2): przy `diskPeakGb` `full` równym 366 GB
   (szacunek) potrzeba około 458 GB wolnego na dysku komputera, a przy przebiegu `medium` 2026-11-19 wolne było
   około 185 GB, więc przed pomiarem `full` trzeba zwolnić miejsce albo wskazać inny dysk.
