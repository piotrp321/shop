# INVOICING: faktury do zamówień

Issue: #1214 (dane firmy i NIP w kasie), rozszerzone do modułu faktur. Zamknięty epik #771 (INVOICING przez zewnętrzny
system fakturowy) jest przeanalizowany niżej, w sekcji „Co zostaje z #771”.

Zakres:
- `apps/api`: nowe moduły `Invoicing` i `Configuration`, zmiany w Ordering i DemoData;
- `apps/store`: kasa i konto;
- `apps/admin`: faktury, karta zamówienia, okno zwrotu, „Ustawienia sklepu”;
- `infra/k8s`: CronJob `order-expiry`;
- `e2e`, `load`, `docs/vision.md`, `docs/features/order-management/spec.md`.

Stan: decyzje D0–D14 przyjęte przez właściciela 2026-12-07, z jego ustaleniami; moduł jest zaimplementowany.

Badania źródłowe podają adres każdego twierdzenia i oddzielają obserwacje od hipotez:
- `docs/reports/invoicing-research-platforms-2026-12-07.md`: Shopify, Magento/Adobe Commerce, Shopware, commercetools,
  IdoSell, Shoper i duże sklepy w Polsce;
- `docs/reports/invoicing-research-ksef-law-2026-12-07.md`: KSeF 2.0, ustawa o VAT, retencja, biblioteki PHP,
  systemy fakturowe i ERP.

To nie jest porada podatkowa. Tezy prawne oznaczone tam jako hipotezy potwierdza księgowa przed prawdziwą sprzedażą
(D0).

## Cel

Każde zrealizowane zamówienie dostaje fakturę bez udziału pracownika. Faktura powstaje przy wysyłce. Kupujący dostaje
ją e-mailem z PDF, a klient z kontem widzi ją też w koncie. Domyślnie faktura jest wystawiona na kupującego; w kasie
można podać inne dane, także firmę z NIP. Klient z kontem ma jeden zapamiętany zestaw danych do faktury.

Korekty:
- zwrot całego zamówienia albo jego części daje korektę faktury;
- pracownik może poprawić dane nabywcy.

Faktury i korekty trafiają do atrapy KSeF. Atrapa symuluje przyjęcie, odrzucenie, statusy, numer KSeF i UPO.

W panelu pracownik:
- przegląda listę faktur;
- pobiera PDF, XML i UPO;
- wysyła e-mail ponownie;
- ponawia wysyłkę do KSeF;
- koryguje dane nabywcy.

Administrator ustawia dane sprzedawcy oraz ustawienia fakturowania i KSeF w nowej sekcji „Ustawienia sklepu”.
Wszystkie dokumenty są oznaczone jako demonstracyjne.

Moduł nie jest systemem księgowym. Nie ma w nim:
- ewidencji VAT ani JPK;
- rozrachunków;
- zaliczek;
- integracji z ERP;
- eksportu CSV (D13);
- komunikacji z prawdziwym KSeF (D1).

## Platformy w skrócie

| Pytanie | Jak to robią | Wniosek dla Shop |
|---|---|---|
| Faktura czy widok zamówienia | Magento ma encje `Invoice` i `Creditmemo` z własnymi pozycjami. Shopware renderuje dokument z zamrożonej wersji zamówienia. Sufio (Shopify): „order printer” pokazuje bieżące dane zamówienia, więc nie jest fakturą. | Osobny, niezmienny dokument z kopią danych (D5). |
| Numeracja | Magento: tabela sekwencji (luki po rollbacku). Shopware: zakresy numerów per typ i kanał. Ustawa: „kolejny numer w ramach jednej lub więcej serii” (art. 106e ust. 1 pkt 2). | Seria per typ i miesiąc, bez luk (D4). |
| Kiedy wystawić | Shopify: przy złożeniu. Magento: przy capture. Shoper i IdoSell: przy wybranym statusie. Empik: z potwierdzeniem wysyłki. | Przy wysyłce (D3). |
| Komu | Decathlon: faktura do każdego zamówienia. Allegro i Shoper: na żądanie, z polem NIP. Shopware: dane firmy na koncie. | Każde zamówienie, z danymi zapamiętanymi na koncie (D2). |
| Korekty | Magento credit memo: pełne i częściowe. IdoSell: korekta przy zwrocie. KSeF: błędnego NIP nie koryguje się; robi się korektę do zera i nową fakturę. | Całkowite, częściowe i korekty danych nabywcy (D7). |
| PDF | Magento: PDF na żądanie, bez zapisu. Shopware: Twig → HTML → Dompdf. | Twig i Dompdf na żądanie (D8). |
| KSeF | Shoper i IdoSell: przez systemy fakturowe albo własny moduł. Klient PHP: `n1ebieski/ksef-php-client`. | Lokalna atrapa, XML FA(3) walidowany schematem (D9). |

## Co zostaje z #771

#771 zakładał:
- fakturę po płatności, przez API zewnętrznego systemu, z KSeF po jego stronie;
- korektę po zwrocie;
- tabelę stawek VAT sprawdzoną przez księgową.

Co zostaje:
- dane firmy i NIP w kasie;
- korekta po zwrocie;
- tabela stawek jako warunek prawdziwej sprzedaży (D0).

Co się zmienia:
- dokumenty wystawia własny moduł (D1);
- faktura powstaje przy wysyłce, nie przy płatności (D3).

## Decyzje

Przyjęte przez właściciela 2026-12-07. Ustalenia właściciela są wpisane w treść decyzji.

**D0. Zakres wizji.** Faktury wchodzą do zakresu jako dokumenty demonstracyjne fikcyjnego sprzedawcy. PDF, XML i UPO
są jednoznacznie oznaczone jako demo i nie mają skutków prawnych.

Poza zakresem zostają:
- komunikacja z prawdziwym KSeF;
- ewidencja;
- pełna zgodność prawna sprzedawcy.

Warunki przed prawdziwą sprzedażą (dopisane do `docs/vision.md` w pierwszym PR epiku):
- prawdziwy KSeF (obowiązkowy dla wszystkich od 1.01.2027);
- retencja dokumentów do przedawnienia;
- decyzja: kasa fiskalna albo zwolnienie;
- tabela stawek sprawdzona przez księgową;
- reguły faktur zaliczkowych (D3).

**D1. Własny moduł `Invoicing`.** Pełny moduł w Symfony: dokumenty, numeracja, PDF, XML FA(3), atrapa KSeF.
Odrzucone: Fakturownia i inne zewnętrzne systemy fakturowania.

**D2. Faktura dla każdego zrealizowanego zamówienia B2C i B2B.** Domyślnie faktura jest wystawiana na kupującego:
imię i nazwisko z danych kontaktowych oraz adres dostawy, jako osoba prywatna.

W kasie można zaznaczyć „Inne dane do faktury” i podać:
- firmę: nazwa, NIP, adres;
- albo osobę prywatną: imię i nazwisko, adres.

Klient z kontem ma jeden zapamiętany zestaw danych do faktury:
- zapisuje się sam, gdy klient poda inne dane w kasie;
- klient edytuje go i usuwa w koncie (`/konto/dane-do-faktury`, link na stronie zamówień);
- przy kolejnych zakupach kasa zaznacza „Inne dane do faktury” i wypełnia nim pola, jeśli klient ich jeszcze nie
  ruszył; brak danych albo błąd odczytu zostawia kasę bez zmian.

Gość podaje dane przy każdym zamówieniu.

Odrzucone: faktura tylko na żądanie (pierwsza wersja specyfikacji).

**D3. Faktura powstaje automatycznie przy wysyłce.** Faktura `VAT` powstaje, gdy zamówienie przechodzi w status
`shipped`:
- data sprzedaży to data wysyłki;
- data zapłaty to data płatności.

Ręcznego wystawiania wcześniej nie ma. Anulowanie jest możliwe tylko przed wysyłką, więc nie wymaga korekty.

Założenie do potwierdzenia przez księgową przed prawdziwą sprzedażą: zapłata w jednym miesiącu i wysyłka
w następnym daje jedną fakturę przy wysyłce. Ściśle art. 106b ust. 1 pkt 4 wymagałby faktury zaliczkowej.

**D4. Numeracja: `FV/N/MM/RRRR` i `KOR/N/MM/RRRR`** (np. `FV/1/12/2026`). `N` to kolejny numer w serii od 1, bez zer
wiodących i bez limitu (`BIGINT`). Numeracja jest ciągła w serii, a seria to typ i miesiąc daty wystawienia
(Europe/Warsaw); liczniki faktur i korekt są niezależne i zaczynają się od 1 w każdym miesiącu. Seria w bazie ma postać
`FV/RRRR/MM` (klucz blokady i unikalności), numer jest budowany z serii i numeru w serii.

Jak powstaje numer:
- kolejny numer to `max + 1` w serii;
- liczy go transakcja zapisu dokumentu pod blokadą doradczą tej serii (PostgreSQL);
- unikalność `(series, sequence)` jest zabezpieczeniem;
- wycofana transakcja nie zostawia luki.

Odrzucone: sekwencja PostgreSQL, bo zostawia luki.

**D5. Faktura to osobny, niezmienny dokument z kopią danych.** Agregat `Invoice` kopiuje:
- sprzedawcę;
- nabywcę;
- pozycje;
- dostawę;
- podsumowanie per stawka;
- daty.

Jedyna zmiana po wystawieniu to usunięcie danych osobowych przez retencję (D10). Stan KSeF to osobny stan
przetwarzania, nie treść dokumentu.

Dane sprzedawcy są w nowym module `Configuration`, w sekcji panelu „Ustawienia sklepu” (decyzja właściciela,
„Configuration” niżej).

**D6. Kwoty: VAT od brutto według stawek, przez Pricing.** Dane pozycji pochodzą z zamówienia (`PriceCopy`,
`LineAmounts`):
- cena jednostkowa brutto po promocji;
- ilość;
- rabat pozycji (udział rabatu koszykowego i kodu, z kwot pozycji zamówienia, R14 w `docs/features/promotions/spec.md`);
- wartość brutto po rabacie.

Dostawa daje jedną pozycję na każdy udział stawki (`OrderDeliveryShare`).

Podsumowanie per stawka:
- brutto to suma wartości brutto pozycji tej stawki;
- netto i VAT liczy funkcja Pricing `PriceBreakdown::ofLineGross` (netto zaokrąglone połówkowo w górę, VAT = brutto
  − netto);
- Invoicing woła tę funkcję przez warstwę aplikacji Pricing, bez kopii.

Należność ogółem równa się sumie brutto zamówienia i zapłacie, co do grosza. VAT faktury może się różnić o grosze od
sumy VAT pozycji zamówienia.

Odrzucone: metoda od netto, bo suma faktury mogłaby się rozjechać z zapłatą.

**D7. Korekty: całkowite, częściowe i danych nabywcy.** Wszystkie powstają z istniejącego mechanizmu zwrotów. Nie ma
edytora korekt.

Zwrot częściowy w Ordering (decyzja właściciela):
- w istniejącym oknie zwrotu pracownik wybiera zwracane ilości pozycji;
- wszystkie pełne ilości to zwrot całkowity;
- zwrot pieniędzy to wartość zwróconych pozycji (wartość brutto pozycji po rabacie × zwrócone / zamówione,
  zaokrąglona połówkowo w górę, pełna ilość = pełna wartość);
- koszt dostawy wraca tylko przy zwrocie wszystkiego;
- zamówienie ma wiele zwrotów pozostałych sztuk (`docs/features/post-sale/spec.md`), status `returned` po ostatnich;
- przyjęcie na stan jest ograniczone do zwróconych ilości.

Zmienia to P1, P3 i P4 w `docs/features/order-management/spec.md`.

Korekta zwrotu obejmuje ilości jednego zwrotu. Jej suma brutto to minus kwota zwrotu pieniędzy tego zwrotu z Ordering,
co do grosza. Każdy zwrot ma swoją korektę faktury bieżącej; VAT przed zwrotem to faktura z korektami wcześniejszych
zwrotów. Dokument nie wskazuje zwrotu: n-ta korekta zwrotu odpowiada n-temu zwrotowi zamówienia, bo korekty powstają po
kolei pod blokadą zamówienia.

Korekta danych nabywcy:
- **ten sam NIP albo osoba bez NIP:** korekta `KOR` z poprawionymi danymi (w FA(3) `Podmiot2K`), z zerową różnicą
  kwot;
- **zmiana NIP** (dodanie, usunięcie, inny): w KSeF jedyną drogą jest korekta do zera i nowa faktura, w jednej
  transakcji, tylko dla zamówienia bez zwrotu.

Odrzucone:
- zwrotów kilka razy na zamówienie;
- rabaty po sprzedaży;
- noty korygujące.

**D8. PDF: Dompdf i Twig, jeden szablon faktury i korekty.** Nowe zależności: `dompdf/dompdf` oraz `symfony/twig-bundle`
w `require` (dziś Twig jest tylko w zależnościach deweloperskich). Szablon:
- jest jeden dla faktury i korekty;
- ucieka każdy tekst (autoescape Twig);
- używa czcionki DejaVu, która ma polskie znaki;
- ma oznaczenie „Dokument demonstracyjny – nie jest fakturą VAT”.

PDF powstaje przy pobraniu i przy wysyłce e-maila. Nie jest przechowywany ani cache'owany.

Odrzucone:
- zapis plików w Garage;
- Gotenberg;
- mPDF (GPL).

**D9. KSeF 2.0: XML FA(3), oficjalny schemat, lokalna atrapa.** Moduł generuje XML FA(3) z kopii dokumentu przez
`XMLWriter` (`ext-xmlwriter`). Każdy XML przed wysłaniem przechodzi walidację oficjalnym schematem XSD FA(3)
(`DOMDocument::schemaValidate`, `ext-dom`). Schemat i schematy importowane MF są zapisane w repo, a importy
wskazują pliki lokalne, więc walidacja nie korzysta z sieci (`apps/api/src/Invoicing/Infrastructure/Ksef/Schema`,
`FA3.xsd` z importami `StrukturyDanych`, `ElementarneTypyDanych` i `KodyKrajow` w wersji 10-0E). XML, który nie
przechodzi walidacji, nie jest wysyłany: wiadomość trafia od razu do `failed`.

Atrapa klienta KSeF (`FakeKsefGateway`) działa za portem `KsefGateway` i nie trzyma stanu:
- przyjmuje dokument i zwraca numer referencyjny `RRRRMMDDggmmss-NIP-12 znaków szesnastkowych` (czas wysłania w UTC);
- status liczy z czasu w numerze referencyjnym: przez 2 s „w przetwarzaniu”, potem rozstrzyga:
  - przyjęcie z numerem KSeF (35 znaków: NIP sprzedawcy, dzień przyjęcia w Europe/Warsaw, 12 znaków szesnastkowych,
    CRC-8 o wielomianie 0x07) i czasem przyjęcia (wysłanie + 2 s);
  - albo odrzucenie z kodem 450 i opisem, gdy w „Ustawieniach sklepu” jest włączona symulacja odrzuceń (ustawienie
    z chwili sprawdzenia).

Wysyłka i sprawdzanie statusu idą przez istniejący Messenger: transport `scheduled`, sprawdzenie z opóźnieniem 3 s
(`DelayStamp`), istniejące ponowienia i kolejka `failed`. Wywołanie atrapy jest w transakcji handlera pod blokadą
zamówienia; przy prawdziwym KSeF wycofana transakcja po wysłaniu zostawi dokument w `queued`, a ponowienie wyśle go
drugi raz (KSeF odrzuca duplikat numeru faktury, co wymaga obsługi przy przejściu na prawdziwą bramkę).

Biblioteki sprawdzone `composer require --dry-run` na PHP 8.5.13 (wszystkie się instalują):

| Biblioteka | Co daje | Ocena |
|---|---|---|
| `n1ebieski/ksef-php-client` 2.2.0 (MIT, PHP ^8.4, aktywnie aktualizowana do KSeF 2.11) | Pełne API KSeF, DTO FA(3), XSD, kody QR | Wnosi 8 pakietów (m.in. `cuyz/valinor`, `phpseclib/phpseclib` 4, `krowinski/bcmath-extended`, `psr-discovery/*`) potrzebnych do szyfrowania i HTTP. Atrapa ich nie używa. |
| `intermedia/ksef-fa3` 1.0.3 (MIT, bez zależności) | Wygenerowane modele FA(3), serializer, walidator XSD | Cztery wydania jednego autora; ma 127 klas z polami opcjonalnymi, które i tak trzeba wypełnić mapowaniem z kopii. |
| własny `XMLWriter` i XSD w repo | Podzbiór FA(3), którego używa sklep | Bez zależności; poprawność gwarantuje walidacja oficjalnym schematem w teście i przed każdą wysyłką. |

Decyzja: własny `XMLWriter` i oficjalny XSD, bez nowej zależności. Sklep używa małego podzbioru FA(3) (nagłówek,
`Podmiot1`, `Podmiot2`, pozycje, podsumowanie, `DaneFaKorygowanej`, `Podmiot2K`, stopka), a schemat sprawdza wynik.

Przy przejściu na prawdziwy KSeF implementację portu `KsefGateway` zastępuje `n1ebieski/ksef-php-client`
(zgodność z PHP 8.5 sprawdzona). Wnosi on wtedy szyfrowanie, sesje, limity (180 faktur/h, 429) i kody QR.

**D10. Retencja: dokumenty jak zamówienia.** Dokumenty zamówień `demo = false` tracą dane nabywcy (nazwę albo imię
i nazwisko, NIP i adres) 30 dni od złożenia zamówienia, tym samym CronJobem `order-expiry`. Tak samo zamówienie traci
dane do faktury. Zostają numer, daty, pozycje i kwoty, a PDF pokazuje „Dane usunięte”.
Partia pomija dokumenty zablokowane przez polecenie na ich zamówieniu (`FOR UPDATE SKIP LOCKED`; polecenie czyta
dokumenty zamówienia `FOR UPDATE` pod blokadą zamówienia), a podnosi ich wersję, więc korekta nabywcy z widoku sprzed
retencji dostaje 409.

Dane KSeF nie trzymają danych nabywcy: zapisane są tylko numer referencyjny, numer KSeF, czas i kod odrzucenia.
XML i UPO powstają na żądanie z kopii, więc po retencji też nie mają danych nabywcy.

Dokumenty z generatora (`demo = true`) zostają. Retencja wymagana prawem (5 lat, w KSeF 10 lat) obowiązuje dopiero
przy prawdziwej sprzedaży (D0).

Zapamiętane dane do faktury na koncie klienta to dane konta, nie zamówienia. Zostają, dopóki klient ich nie usunie
w koncie.

**D11. Panel, sklep, uprawnienia.**

Panel:
- osobna lista faktur: wyszukiwanie (numer dokumentu, numer zamówienia, NIP), filtry (typ, status KSeF, zakres
  dat), sortowanie (data wystawienia, kwota), paginacja kursorami;
- karta dokumentu: kopia, dokumenty powiązane, status KSeF;
- akcje: pobranie PDF, XML i UPO, ponowna wysyłka e-maila, ponowienie KSeF, korekta danych nabywcy;
- sekcja „Faktury” w karcie zamówienia.

Konto klienta: faktury i korekty w szczegółach zamówienia (sekcja „Faktury”), od najstarszej, z pobraniem PDF. Goście
dostają dokumenty e-mailem.
- Lista dokumentów zamówienia nie rozróżnia cudzego zamówienia od zamówienia bez dokumentów: obie dają 200 z pustą
  listą, bo Invoicing zna tylko klienta zapisanego na dokumencie. Cudzy i nieznany dokument przy pobraniu PDF dają
  ten sam 404.
- Pobranie PDF ma limit 60 na 15 minut na konto (`invoice_download`); przekroczenie to 429 z `Retry-After`, a sklep
  mówi o nim przy dokumencie, nie zmieniając listy.
- Sklep pobiera PDF przez BFF (`/api/account/invoices/{id}/pdf`), który przekazuje plik z nazwą `<numer>.pdf` tylko
  w postaci liter, cyfr i myślników.

Uprawnienia z `PermissionCatalog`:
- faktury widzi pracownik z `finance.invoices.view`, a korektę nabywcy, ponowny e-mail i ponowienie wysyłki do KSeF wykonuje
  pracownik z `finance.invoices.manage`;
- bez tych uprawnień nie ma dostępu;
- „Ustawienia sklepu” wymagają `system.shop_settings.manage`.

**D12. NIP: tylko lokalna walidacja.** Format i suma kontrolna: 10 cyfr po usunięciu spacji i myślników, wagi
6,5,7,2,3,4,5,6,7, a na początku kod urzędu skarbowego w kształcie typu `TNrNIP` schematu FA(3): pierwsza cyfra różna
od 0 i nie dwa zera po niej (`[1-9]((\d[1-9])|([1-9]\d))\d{7}`), bo faktury na inny NIP KSeF nie przyjmie. Jedna reguła
dla kasy, profilu faktur, korekty nabywcy i ustawień sprzedawcy (`App\Shared\Domain\Nip`). Bez GUS, VIES i Białej listy.

**D13. Bez integracji ERP i bez eksportu CSV faktur.** Punktem podpięcia przyszłej integracji jest zdarzenie
`InvoiceIssued` (outbox), a przy prawdziwej sprzedaży kanałem do księgowości jest KSeF.

**D14. Dokumenty w danych demo.** Generator tworzy:
- fakturę dla każdego zamówienia wysłanego, dostarczonego i zwróconego;
- korektę dla każdego zwrotu.

Numerację nadaje osobny krok SQL po zapisie zamówień: `row_number()` w serii, przesunięty o istniejące `max(sequence)`
i liczony pod blokadami serii, więc nie zderza się z fakturą wystawioną w działającym sklepie. E-maile nie są
wysyłane, a PDF powstaje na żądanie jak dla zwykłych zamówień.

Stan KSeF i nabywca dokumentów generatora wynikają z reguł sklepu, bez reguł osobnych dla demo:
- Sklep wysyła do KSeF każdy dokument (B2C i B2B), gdy KSeF jest włączony. Faktura dla konsumenta nie musi trafiać
  do KSeF (raport KSeF, 2.1), ale sklep jej nie wyłącza. Generator przyjmuje historię ustawień: KSeF włączony od
  1.04.2026 (Europe/Warsaw, początek obowiązku dla sklepu tej skali, raport KSeF, 1.1), bez symulacji odrzuceń.
- Dokument wystawiony wcześniej ma `off`. Dokument późniejszy ma `accepted`: numer referencyjny i numer KSeF
  w formacie atrapy, wysłanie w chwili wystawienia, przyjęcie po `PROCESSING_SECONDS`.
- Korekta faktury `off` ma `off`, a korekta faktury przyjętej ma `accepted` (`Invoice::correction`).
- `queued` i `pending` trwają sekundy, a `waiting` i `rejected` wymagają symulacji odrzuceń, więc generator ich nie
  tworzy. Na demo pokazuje je przełącznik w ustawieniach sklepu.
- Zamówienie z danymi firmy do faktury (`billingDetails` firmy: nazwa, NIP z poprawną sumą kontrolną, adres) ma
  fakturę na firmę z NIP. Inne zamówienia mają fakturę na osobę prywatną z kontaktu.
- Firmą jest około 10% kont i około 10% zamówień gości (założenie demo, nie dane rynkowe). Każde zamówienie konta-firmy
  ma tę samą firmę, a konto ma ją w zapisanym zestawie danych do faktury (`invoicing_billing_profile`).
- Korekta ma nabywcę faktury.

Reset danych demo czyści tabele faktur:
- `DbalInvoicingReset` (polecenie `invoicing:seed-demo` w `bin/seed-demo`, po zamówieniach);
- lista tabel resetu w `infra/k8s/scripts/demo-data-lib.sh`.

Seed lokalny (`make seed`) nie ma zamówień, więc nie ma też dokumentów. Lokalne dokumenty daje `make seed-scale
PROFILE=small`; korekty częściowe i korekty danych nabywcy powstają w panelu i mają testy funkcjonalne.

Numer nie ma limitu (D4), więc wszystkie profile, także `full` (50 mln zamówień), dostają ciągłą numerację.

## Architektura

### Configuration

Nowy moduł `src/Configuration`, przeznaczony na konfigurację biznesową sklepu edytowaną w panelu. W tym epiku ma tylko
dwie grupy ustawień:
- dane sprzedawcy;
- fakturowanie i KSeF.

Konfiguracja jest w PostgreSQL i zmienia się bez wdrożenia.

Bez uniwersalnego silnika, EAV i dynamicznych formularzy:
- jedna tabela `configuration_shop_settings` z jednym wierszem i typowanymi kolumnami;
- agregat `ShopSettings` z value objectami;
- wersja do blokady optymistycznej.

Kolejne ustawienia dopisują kolumny i pola formularza. Sekrety i konfiguracja infrastruktury zostają w obecnych
mechanizmach.

Pola:
- sprzedawca: nazwa, NIP (D12; spacje i myślniki między cyframi są pomijane, zapisywane jest 10 cyfr), ulica, kod
  `NN-NNN`, miasto (kraj PL);
- fakturowanie i KSeF: „Wysyłaj dokumenty do KSeF (atrapa)” i „Symuluj odrzucenia KSeF”.

Wiersz zakłada migracja z fikcyjnym sprzedawcą i poprawną sumą kontrolną NIP, z KSeF włączonym i bez symulacji
odrzuceń.

API:
- `GET /api/v1/admin/shop-settings`;
- `PUT /api/v1/admin/shop-settings` z `version`: nieaktualna wersja daje 409, błędne pole 422.

Invoicing czyta ustawienia przy wystawieniu dokumentu przez zapytanie aplikacji Configuration (Deptrac:
`Invoicing_Infrastructure → Configuration_Application`), a sprzedawcę kopiuje na dokument.

Zapis, który coś zmienia, zostawia po zatwierdzeniu transakcji wpis `shop_settings_revised` w logu strukturalnym (kto, nazwy zmienionych pól i nowa
wersja, bez wartości: NIP i adres to dane sprzedawcy). Zapis bez zmiany wartości nie jest logowany.

### Ordering

- **`BillingDetails`** (Domain, opcjonalne na `Order`): typ `company` albo `person`, nazwa albo imię i nazwisko, NIP
  (tylko firma), ulica, kod, miasto.
  - Zamrożone przy złożeniu.
  - Wchodzi do odcisku żądania (`RequestFingerprint`) tylko wtedy, gdy jest podane.
  - Retencja usuwa je z danymi osobowymi zamówienia.
- **Zwrot częściowy:** `Order::registerReturn` przyjmuje zwracane ilości pozycji (0 do zamówionej, co najmniej jedna
  większa od 0) i zapisuje je w zamówieniu.
  - `Refund::due` dostaje kwotę według D7.
  - `restockReturn` przyjmuje najwyżej zwrócone ilości.
  - Endpoint zwrotu w panelu ma wymagany klucz `lines` (`null` = zwrot całości).
  - Okno zwrotu w panelu pokazuje pozycje z polami ilości i kwotę zwrotu z podglądu API (`return-quote`).
- **Zdarzenia integracyjne** w `Ordering/Application/Event`, według wzorca Catalog (`IntegrationEvents::translate`):
  `OrderPlaced`, `OrderShipped` i `OrderReturned`, każde z id zamówienia.
  - Dzisiejsze handlery e-maili przechodzą na te klasy.
  - Routing `notifications` i `EventSubscriberTransportTest` zmieniają się razem z nimi.
- **Zapytanie `GetOrderForInvoice`** (Application) zwraca:
  - numer, status, `demo`, `customerId`;
  - daty złożenia, płatności, wysyłki i zwrotu;
  - kontakt: imię i nazwisko, e-mail;
  - adres dostawy i `BillingDetails`;
  - pozycje (nazwa, ilość, `PriceCopy`, `LineAmounts`);
  - dostawę z udziałami;
  - zwrócone ilości z kwotami zwrotu per pozycja i dostawy;
  - flagę usuniętych danych osobowych.

### Invoicing

Moduł `src/Invoicing/{Domain,Application,Infrastructure,UI}`. Zależy od Ordering w jedną stronę, jak Payment:
`Invoicing_Infrastructure → Ordering_Application`. Ordering nie zna Invoicing. Reguła Deptrac i komentarz
w `deptrac.yaml` zmieniają się w tym samym PR.

**Wystawienie i korekty:**

| Krok | Gdzie | Gwarancja |
|---|---|---|
| `OrderShipped` → `IssueInvoiceForOrder` | handler na kopii zdarzenia w `notifications`, więc zaległość `events` nie opóźnia dokumentu | idempotencja ze stanu |
| `OrderReturned` → `CorrectInvoiceForReturn` | jw. | jw. |
| `OrderPlaced` → `RememberBillingDetails` | handler na `events`; czyta zamówienie przez `GetOrderForInvoice` i zapisuje jego inne dane do faktury (klient z kontem, dane nieusunięte) jako zapamiętane dane | zapis z czasem złożenia zamówienia wygrywa tylko z wierszem nie nowszym, więc ostatnie zamówienie wygrywa w dowolnej kolejności zdarzeń, ponowienie niczego nie zmienia, a spóźnione zamówienie nie cofa zmiany ani usunięcia z konta |
| korekta danych nabywcy | polecenie panelu `CorrectInvoiceBuyer` | jw., blokada zamówienia |
| zapis dokumentu | jedna transakcja `command.bus`: blokada zamówienia, odczyt `GetOrderForInvoice` i ustawień, blokady serii, numer, zapis, `InvoiceIssued` w outboxie | dokument i zdarzenie razem albo wcale |
| `InvoiceIssued` → e-mail z PDF | `notifications`, raz (znacznik z dzierżawą, wspólny mechanizm z Ordering) | ponowienie nie wysyła drugi raz |
| `InvoiceIssued` → `SubmitToKsef` | `scheduled`, gdy KSeF jest włączony | stan KSeF w dokumencie |

**Reguły dokumentów zamówienia.** Obowiązują pod blokadą zamówienia; idempotencja wynika ze stanu. Faktura bieżąca to
faktura `VAT` zamówienia, której żadna korekta nie zeruje. Każde zamówienie ma co najwyżej jedną.

| Operacja | Warunek | Wynik |
|---|---|---|
| wysyłka | zamówienie nie ma żadnej faktury | faktura `VAT` |
| wysyłka | zamówienie ma fakturę | nic (ponowienie) |
| zwrot | jest faktura bieżąca, zwrot bez korekty | korekta każdego zwrotu bez korekty, w kolejności zwrotów (całkowita albo częściowa) |
| zwrot | zamówienie nie ma faktury | faktura `VAT` i korekta zwrotu |
| zwrot | każdy zwrot ma korektę | nic (ponowienie) |
| dane nabywcy, ten sam NIP | jest faktura bieżąca, dane osobowe obecne | korekta danych (`Podmiot2K`) |
| dane nabywcy, zmiana NIP | faktura bieżąca bez korekty zwrotu, zamówienie bez zwrotu, dane obecne | korekta do zera i nowa faktura |
| dane nabywcy | dokument nie jest fakturą bieżącą | 409 |
| dane nabywcy | dane usunięte, dane takie same jak bieżące dane nabywcy faktury (z ostatniej korekty danych, a bez niej z faktury) po regułach danych do faktury z kasy albo zmiana NIP po zwrocie | 422 z polskim komunikatem, bez dokumentu |

Zamówienie, którego dane osobowe usunęła retencja przed wysyłką, i tak dostaje fakturę: nabywca ma wtedy oznaczenie
„Dane usunięte”, a dokument nie idzie e-mailem. Dzięki temu każde wysłane zamówienie ma fakturę.

Ordering zmienia status bez blokady Invoicing, więc handler czyta stan od nowa pod blokadą zamówienia. Handler zwrotu
zawsze kończy poprawnie, także gdy przyjdzie przed handlerem wysyłki.

**Kwoty korekty:**
- **pozycje:** zwrócone ilości z wartością przeciwną do kwoty zwrotu tej pozycji; cena jednostkowa zostaje z faktury,
  a reszta wartości zwróconych sztuk jest rabatem; dostawa, gdy wraca;
- **nabywca korekty zwrotu:** z ostatniej korekty danych faktury bieżącej, a bez niej z faktury bieżącej; tak samo nabywca korekty do zera przy zmianie NIP;
- **różnica VAT per stawka:** VAT(brutto po korekcie) − VAT(brutto przed korektą), żeby suma faktury i korekt każdej
  stawki zgadzała się z jednym liczeniem od brutto;
- **korekta danych nabywcy:** zerowe kwoty i nowa kopia nabywcy.

**Blokady,** zawsze w tej kolejności:
1. `pg_advisory_xact_lock(0x4946, crc32(orderId))`;
2. blokady serii `pg_advisory_xact_lock(0x494E, crc32(series))`, w porządku alfabetycznym serii.

Wewnątrz transakcji nie ma PDF, e-maila ani KSeF. Nowe klucze trafiają do listy w `apps/api/CLAUDE.md`.

**KSeF.** Dokument ma stan KSeF (agregat, wersja). Atrapa i Messenger obsługują przejścia między stanami:

| Stan | Znaczenie | Przejście |
|---|---|---|
| `off` | KSeF wyłączony przy wystawieniu albo dokument z generatora | brak |
| `queued` | czeka na wysyłkę | `SubmitToKsef` → `pending` (numer referencyjny), potem `CheckKsefStatus` z opóźnieniem |
| `waiting` | korekta czeka na numer KSeF faktury korygowanej | przyjęcie faktury korygowanej → `queued` |
| `pending` | w przetwarzaniu | `CheckKsefStatus` → `accepted`, `rejected` albo ponowne sprawdzenie z opóźnieniem |
| `accepted` | numer KSeF i czas przyjęcia | końcowy |
| `rejected` | kod i opis | ponowienie w panelu → `queued` |

Wysyłkę zaczyna subskrybent `SubmitToKsefOnIssue` na `events`: każde `InvoiceIssued` (faktura i korekta, z każdej
ścieżki wystawienia) daje `SubmitToKsef`, a handler działa tylko w stanie `queued`. Ponowienie w panelu to komenda
`RetryKsefSubmission` (`rejected` → `queued`, czyści numer referencyjny i błąd, wysyła `SubmitToKsef`; inny stan daje
409). Przyjęcie faktury w tej samej transakcji przenosi czekające na nią korekty do `queued` i wysyła ich
`SubmitToKsef`. Każda zmiana stanu podnosi wersję dokumentu. Handlery blokują zamówienie (`InvoiceLocks::lockOrder`)
i czytają dokumenty od nowa (`ofOrder`), więc dwie kopie wiadomości dla jednego dokumentu idą po kolei, a druga widzi
stan po pierwszej.

Wiadomości są idempotentne ze stanu: wiadomość niezgodna ze stanem dokumentu albo dla nieznanego dokumentu nic nie
robi. Błąd atrapy daje ponowienia transportu, a potem kolejkę `failed`. XML, którego nie da się zbudować albo który nie
przechodzi schematu (np. stawka bez pola w FA(3)), to błąd kodu: wiadomość trafia od razu do `failed`, a dokument
zostaje w `queued` (ponowienie z panelu działa tylko z `rejected`); wyjściem jest poprawka kodu i ponowienie wiadomości
z `failed`. Wyłączenie KSeF w ustawieniach dotyczy dokumentów wystawianych później: dokumenty już w `queued`
i czekające korekty idą do atrapy. Sprawdzanie statusu nie ma limitu prób: atrapa rozstrzyga po 2 s, a prawdziwa
bramka wymagałaby limitu albo wydłużania odstępu.

Pliki:
- XML FA(3) (`KsefXml`) i UPO (`KsefUpo`, symulowane, oznaczone jako demo) powstają na żądanie z kopii i stanu KSeF;
  UPO ma tylko dokument `accepted` (inny stan daje 409) i niesie numer referencyjny, numer KSeF, czas przyjęcia
  i skrót SHA-256 XML dokumentu;
- XML korekty odwołuje się do numeru KSeF faktury korygowanej (`DaneFaKorygowanej`, `NrKSeF`).

**Panel** (`/api/v1/admin`, tylko `openapi-admin.json`; odczyt (lista, karta, PDF, XML, UPO,
`GET /orders/{orderId}/invoices`) wymaga `finance.invoices.view`, a e-mail, `ksef-retry` i `buyer-correction`
`finance.invoices.manage`; bez uprawnienia 403):

| Trasa | Działanie |
|---|---|
| `GET /invoices` | lista dokumentów (F14), niżej |
| `GET /invoices/{invoiceId}` | karta: kopia dokumentu, `customerId` (`sub` konta, `null` dla gościa), dokument korygowany, stan KSeF z numerem albo błędem, dokumenty powiązane (wszystkie dokumenty zamówienia) i dostępne akcje (`actions`: pobranie UPO według stanu, ponowienie KSeF, wysyłka e-maila i korekta nabywcy według stanu i tylko z `finance.invoices.manage`) |
| `GET /invoices/{invoiceId}/pdf`, `/xml`, `/upo` | pliki z `Cache-Control: private, no-store` i `Content-Disposition: attachment` z numerem dokumentu; UPO tylko `accepted`, inny stan 409 |
| `POST /invoices/{invoiceId}/email` | ponowna wysyłka e-maila z PDF na adres z dokumentu, poza znacznikiem wysyłki zdarzenia; 200 z adresem; bez adresu (dane usunięte, generator) 422; limit `invoice_resend` 3 na godzinę na dokument (klucz ścieżki), ponad limit 429 z `Retry-After` |
| `POST /invoices/{invoiceId}/ksef-retry` | `RetryKsefSubmission`; tylko `rejected`, inny stan 409; zwraca kartę |
| `POST /invoices/{invoiceId}/buyer-correction` | `CorrectInvoiceBuyer` z treścią jak `billingDetails` kasy i `version` karty (wszystkie klucze wymagane); reguły dokumentów zamówienia; zwraca kartę dokumentu, na którym zadziałano |
| `GET /orders/{orderId}/invoices` | dokumenty zamówienia do sekcji „Faktury” karty zamówienia |

Nieznany dokument i identyfikator, który nie jest UUID, to 404.

Lista (`ListBackofficeInvoices`, odczyt DBAL bez portu):
- `q` to zamknięty format, nigdy fragment: pełny numer dokumentu (`FV/…`, `KOR/…`, dowolna wielkość liter), numer
  zamówienia (`R-…`, zamieniany na id zamówienia zapytaniem Ordering) albo NIP (10 cyfr, spacje i myślniki między nimi
  pominięte). Brzegi przycina reguła tekstu (T1, potem T2); inny tekst to 400 z polskim komunikatem przy `q`;
- filtry `kind` (`invoice`, `correction`), `ksefStatus`, `issuedFrom` i `issuedTo` (dni Europe/Warsaw, oba końce
  włącznie; odwrócony zakres to 400) oraz `customerId` (`sub` konta sklepu, 1–255 znaków bez znaków sterujących,
  inaczej 400 przy `customerId`); `customerId` łączy się z pozostałymi filtrami jak każdy filtr;
- `sort`: `-issuedAt` (domyślny), `issuedAt`, `-total`, `total`; id rozstrzyga remisy w kierunku sortu. Sort po kwocie
  łączy się z filtrami tylko przy wyszukiwaniu (wynik wyszukiwania to kilka wierszy), inaczej 400 przy `sort`;
- kursor keyset niesie klucz sortu (kursor innego sortu to 400 przy `after`), `perPage` 1–100 (domyślnie 25),
  licznik `BoundedCount` tylko na pierwszej stronie.

**Ekrany panelu** (`apps/admin/src/invoices`, menu Zamówienia › Faktury, trasy `/invoices` i `/invoices/:invoiceId`
z `finance.invoices.view`, pracownik bez niego wraca na pulpit z komunikatem odmowy; korekta nabywcy i ponowna wysyłka do KSeF wymagają `finance.invoices.manage`). Wzorcem są `apps-invoice-list`
i `apps-invoice-details` Paces Minimal (wartości według `docs/adr/ui-reference-templates.md`), na tych samych
klockach co ekrany zamówień:
- lista według standardu listy: pasek listy zamówień w jednym rzędzie (wyszukiwanie z ikoną; „Filtruj:” Typ, Status
  KSeF i Data wystawienia jako wybór z presetami dni i „Własny zakres”, ten sam komponent i ten sam komunikat
  odwróconego zakresu co lista zamówień; sort, liczba wierszy), bez przycisku dodawania. Wyszukiwanie działa po
  Enter, filtry od razu po wyborze. Sort po kwocie jest niedostępny (z powodem przy „Sortuj”) przy filtrze bez
  wyszukiwania, a wybranie filtru przy takim sorcie wraca do „Najnowsze”. 400 wyszukiwania pokazuje komunikat API;
- kolumny listy: Numer (ikona dokumentu, numer jako link, pod nim rodzaj korekty), Data wystawienia
  (`DateTimeCell`), Nabywca (nazwa, pod nią NIP albo nic), Zamówienie (link), Kwota, KSeF (`Badge`), akcje wiersza
  (karta dokumentu, pobranie PDF). Bez zaznaczania wierszy i operacji masowych;
- lista z `customerId` w adresie pokazuje nad tabelą znacznik „Faktury klienta” z linkiem do karty klienta (z `customers.view`) i przyciskiem usunięcia filtru;
- karta w siatce 3:1 od 1280 px. Kolumna główna to jeden dokument w układzie PDF: nagłówek z numerem i stanem KSeF,
  sprzedawca i nabywca (link „Karta klienta” przy `customerId` z `customers.view`), daty, zamówienie (link),
  dokument korygowany i przyczyna, tabela pozycji, podsumowanie stawek i sumy pod nią po prawej. Kolumna boczna:
  karta akcji z przyciskami na całą szerokość (Drukuj, Pobierz PDF, Pobierz XML, Pobierz UPO, Wyślij e-mail ponownie,
  Ponów KSeF, Popraw dane nabywcy; tylko z `actions`, PDF i XML zawsze), karta KSeF (numer, numer referencyjny,
  czas przyjęcia albo błąd) i pozostałe dokumenty zamówienia z linkami do ich kart. Odmowę pliku (409 UPO) karta mówi
  przy przyciskach (`aria-live`);
- „Drukuj” pokazuje prawdziwy PDF dokumentu: panel otwiera kartę przeglądarki przy kliknięciu, pobiera PDF tym
  samym żądaniem co „Pobierz PDF” i pokazuje go w tej karcie z adresu `blob:`, gdzie przeglądarka go drukuje. Błąd
  zamyka kartę i pokazuje komunikat przy przyciskach;
- ponowna wysyłka e-maila i ponowienie KSeF pytają `ConfirmDialog`, który zostaje otwarty z odmową API; brak
  odpowiedzi, błąd sieci i 5xx to „nieznany wynik”, po którym ponowienie KSeF nie czyta karty. Udane ponowienie
  i 409 czytają kartę ponownie;
- korekta danych nabywcy to okno z polami danych do faktury, wypełnione bieżącym nabywcą faktury
  z karty (`currentBuyer`: z ostatniej korekty danych, a bez niej z faktury; NIP tylko dla firmy). „Wystaw korektę” jest
  nieaktywne, dopóki pola nie różnią się od wypełnionych. Na czas żądania pola są tylko do odczytu, a okna nie da się zamknąć; 422 pokazuje błędy przy polach z fokusem na
  pierwszym, nieznany wynik zostawia wpisane dane z komunikatem, 409 zamyka okno, mówi powód i czyta kartę ponownie,
  a sukces pokazuje kartę z odpowiedzi z nowymi dokumentami;
- karta zamówienia ma sekcję „Faktury” (tylko z `finance.invoices.view`) z dokumentami zamówienia, czytanymi ponownie przy
  każdej nowej wersji zamówienia (zwrot wystawia korektę). Fakturę wystawia worker chwilę po wysyłce, więc stan pusty
  ma przycisk „Odśwież”;
- karta klienta ma sekcję „Faktury” (tylko z `finance.invoices.view`): pięć najnowszych dokumentów klienta (`customerId`)
  z linkiem „Wszystkie faktury klienta” do listy z tym filtrem;
- pulpit ma kolejkę „Odrzucone w KSeF” (tylko z `finance.invoices.manage`): liczba dokumentów `rejected` (`BoundedCount`
  po indeksie stanu KSeF) z linkiem do listy z tym filtrem. Pulpit czyta ją portem Invoicing, jak kolejki zamówień.

### Dane

`invoicing_invoice`:
- identyfikacja: id, `kind` (`VAT`/`KOR`), `correction_kind` (`return`, `buyer`, `zero`), `series`, `sequence`,
  `number`;
- zamówienie: `order_id`, `order_number`, `order_placed_at`, `customer_id`, `demo`;
- daty: `issued_at`, `sale_date`, `paid_at`;
- kopie: `seller` i `buyer` (JSONB), `lines` i `rates` (JSONB, dokument czytany zawsze w całości);
- korekta: `corrected_invoice_id`, `correction_reason`;
- sumy: `total_gross`, `total_net`, `total_vat`;
- dane osobowe: `buyer_nip` (kolumna do wyszukiwania), `buyer_email` (do wysyłki), `personal_data_removed`;
- KSeF: `ksef_status`, `ksef_reference`, `ksef_number`, `ksef_accepted_at`, `ksef_error`;
- `version`: liczy zmiany dokumentu (korekta, stan KSeF), robione pod blokadą zamówienia; korekta danych nabywcy
  porównuje ją z wersją, którą widział pracownik, więc drugie z dwóch równoległych żądań dostaje 409.

`invoicing_billing_profile` (zapis i odczyt przez DBAL, `DbalBillingProfiles`):
- `customer_id` (klucz, `sub` tokenu realmu `shop`);
- typ, nazwa, NIP, ulica, kod pocztowy, miejscowość (kraj zawsze PL);
- `updated_at`: czas złożenia zamówienia albo zmiany w koncie.

Każdy zapis to jeden `INSERT … ON CONFLICT … DO UPDATE … WHERE updated_at <= nowy` (dla zamówienia `<`, bo czasy
mają pełne sekundy i przy remisie wygrywa konto). Usunięcie w koncie zostawia
wiersz z samym `customer_id` i `updated_at` (wszystkie dane `NULL`), więc nic osobowego nie zostaje, a zamówienie
złożone przed usunięciem i obsłużone po nim nie przywraca danych. `GET` bez danych (także po usunięciu) to 404.

Indeksy na `invoicing_invoice`:
- unikalne `(series, sequence)` i `number` (jedna faktura bieżąca zamówienia nie ma klucza unikalnego, bo korekta do
  zera daje nową fakturę; pilnuje jej blokada zamówienia);
- `(order_id)`, przez który idą dokumenty zamówienia (także konta klienta) i wyszukiwanie numeru zamówienia (panel
  zamienia numer na id zapytaniem Ordering);
- listy panelu `(issued_at, id)` i `(total_gross, id)`, filtr typu `(kind, issued_at, id)` i stanu KSeF
  `(ksef_status, issued_at, id)` (filtr obu czyta indeks stanu albo typu, a dni zawężają zakres indeksu);
- NIP częściowy `(buyer_nip, issued_at, id) WHERE buyer_nip IS NOT NULL` i klient częściowy
  `(customer_id, issued_at, id) WHERE customer_id IS NOT NULL` (karta klienta i lista z `customerId`); wyszukiwanie czyta indeks swojego terminu
  (numer dokumentu: unikalny `number`) i sortuje swoje kilka wierszy;
- retencja częściowy `(order_placed_at, id) WHERE NOT demo AND NOT personal_data_removed`.

Strona listy panelu najpierw bierze z indeksu same identyfikatory i klucze sortu, a dopiero potem czyta ich wiersze po
kluczu głównym. Przy odczycie całych wierszy planer wybierał indeks dat, bo jest w kolejności tabeli: stan KSeF zależy
od daty (od włączenia KSeF wszystko jest `accepted`), więc najnowsza strona `off` przechodziła miliony dokumentów
(2,4 s na 9,8 mln, tym sposobem 0,4 ms). Znane ograniczenie: typ, stan `off` i zakres dni naraz, bez wyników, czyta
zakres dni indeksem typu albo dat (około 0,5 s na miesiąc przy 9,8 mln dokumentów), bo żaden indeks nie ma obu kolumn.

Kwoty są w groszach, stawka w punktach bazowych.

Dysk: 1 455 B na dokument z indeksami (pomiar `medium` 2026-12-07: 977 681 dokumentów, 1,42 GB, i 1,92 GB WAL kroku).
Przy profilu `server` (10 mln zamówień, około 9,4 mln faktur i 0,4 mln korekt) to około 14,2 GB tabeli i do 8 GB WAL
(`max_wal_size`), czyli około 22 GB `diskPeakGb` `server` (razem z magazynami 171 GB); dysk worf.pl ma 193 GB. Przy `full` tabela to około
71 GB. Rachunek: `docs/features/demo-data/spec.md`, „Rozmiar i czas pól treści produktów”.

## Wymagania

| # | Wymaganie | Sprawdza |
|---|---|---|
| C1 | „Ustawienia sklepu” w panelu: formularz sprzedawcy oraz fakturowania i KSeF. Zły NIP, puste pola, kod spoza `NN-NNN`, znaki sterujące i same białe znaki Unicode dają 422 z polem i polskim komunikatem. Nieaktualna wersja daje 409. Pola są zablokowane na czas zapisu. Fokus i `aria-live` są według wzorca panelu. Wymaga `system.shop_settings.manage` (bez niego 403). Zmiana działa bez wdrożenia: następny dokument ma nowe dane. | testy domeny, `ShopSettingsEndpointTest`, testy widoku panelu |
| F1 | Złożenie zamówienia (gość i klient) przyjmuje opcjonalne `billingDetails` z polami `type`, `name`, `nip`, `street`, `postalCode`, `city`. NIP jest normalizowany do 10 cyfr. 422 z polem i polskim komunikatem dają: zła długość NIP, NIP bez kodu urzędu (D12), zła suma kontrolna, NIP przy `person`, brak NIP przy `company` i każde pole złe według reguł adresu dostawy. | testy `BillingDetails` i `Nip`, `GuestOrderEndpointTest`, `CustomerOrderEndpointTest` |
| F2 | `billingDetails` wchodzi do odcisku żądania tylko wtedy, gdy jest podane; zamówienia bez niego mają ten sam odcisk co przed zmianą. | `BillingDetailsTest` (odcisk żądania z `billingDetails` i bez) |
| F3 | Kasa: pole „Inne dane do faktury”, przełącznik „Firma / Osoba prywatna” i pola zależne od typu. Klient z kontem ma pola wypełnione zapamiętanymi danymi. Błędy z API są przy polach, a fokus trafia na pierwsze błędne pole. Działa z klawiatury i na 375 px. BFF przekazuje pole (`GUEST_ORDER_FIELDS`, `CUSTOMER_ORDER_FIELDS`). | `CheckoutPage.test.tsx`, testy BFF, E2E kasy |
| F4 | Zapamiętane dane do faktury: zamówienie klienta z `billingDetails` zapisuje je na koncie. `GET`, `PUT` i `DELETE /api/v1/me/billing-details` pozwalają je czytać, zmieniać i usuwać, z walidacją F1 przez zapytanie Orderingu `ValidateBillingDetails` (422 z pierwszym złym polem; `PUT` zwraca zapisane dane, `DELETE` jest idempotentne, `GET` bez danych to 404). Strona konta ma formularz. Cudze dane są niedostępne, bo klucz to `sub` tokenu. Usunięcie konta w Keycloaku usuwa też zapamiętane dane: Keycloak nic o nim nie zgłasza, więc `invoicing:forget-deleted-accounts` w CronJobie `order-expiry` pyta API administracyjne Keycloaka (`GET /admin/realms/shop/users/{sub}`, client credentials klienta `shop-accounts` realmu `shop` z jedyną rolą `view-users`, sekret `KEYCLOAK_ACCOUNTS_CLIENT_SECRET`) o partię klientów z danymi (domyślnie 500, `--batch-size`), najdawniej sprawdzonych najpierw (`checked_at`, indeks częściowy `WHERE type IS NOT NULL`). Dla 404 woła `forget`, które zostawia wiersz bez danych z chwilą usunięcia, więc późniejsze `OrderPlaced` nie odtwarza profilu; 200 tylko odnotowuje sprawdzenie. Inna odpowiedź albo brak odpowiedzi Keycloaka to kod wyjścia 2 (dane zostają, Job kończy się błędem, następny przebieg ponawia). Wystawione dokumenty zostają, retencja D10 bez zmian. | `RememberBillingDetailsTest`, `BillingDetailsOfDeletedAccountsTest`, `KeycloakShopAccountsTest`, `BillingDetailsEndpointTest`, `BillingDetailsPage.test.tsx`, `billing-details/route.test.ts`, `infra/k8s/tests/test_jobs.py` |
| F5 | Przejście w `shipped` wystawia jedną fakturę `VAT` o numerze `FV/N/MM/RRRR`, z kopią sprzedawcy z ustawień, nabywcy (D2), pozycji, dostawy i podsumowania (D6). Powtórzona wiadomość nie daje drugiej faktury. Zamówienie z usuniętymi danymi dostaje fakturę z „Dane usunięte” i bez e-maila. | `InvoiceTest`, `IssueInvoiceForOrderTest`, test na kernelu `test_messaging` |
| F6 | Suma brutto faktury równa się sumie brutto zamówienia dla każdej kombinacji stawek, rabatów, promocji i dostawy. Netto i VAT per stawka są liczone funkcją Pricing. Przypadki graniczne: 1 gr, pozycja z rabatem do 0, dwie stawki z dostawą dzieloną, reszta groszowa. | `InvoiceAmountsTest` (testy tablicowe) |
| F7 | N równoległych wystawień w jednej serii daje numery 1..N bez luk i duplikatów. Wycofana transakcja nie zużywa numeru. Seria zaczyna się od 1 w każdym miesiącu i typie. | `InvoiceNumberingConcurrencyTest` (PostgreSQL, ≥ 20 procesów) |
| F8 | Zwrot częściowy w Ordering. Okno zwrotu przyjmuje ilości (0 do zamówionej, co najmniej jedna > 0; złe dają 422). Kwota zwrotu to wartość zwróconych pozycji, a dostawa wraca tylko przy zwrocie wszystkiego. Przyjęcie na stan jest ograniczone do zwróconych ilości. `lines: null` oznacza zwrot całości jak dziś. | testy `Order`, `ChangeOrderStatusEndpointTest`, `ReturnQuoteEndpointTest`, testy okna w panelu |
| F9 | Zwrot daje korektę `KOR/N/MM/RRRR` faktury bieżącej, z odwołaniem do jej numeru, przyczyną „Zwrot towaru”, zwróconymi ilościami i sumą równą minus kwota zwrotu, co do grosza. Różnica VAT per stawka jest według D7. Spełnione są reguły dokumentów zamówienia, także zwrot przed automatem wysyłki i ponowienie. | `CorrectInvoiceForReturnTest`, `CorrectInvoiceOnReturnFlowTest`, `InvoiceAmountsTest`, test współbieżności |
| F10 | Korekta danych nabywcy w panelu (formularz jak w kasie) według reguł dokumentów zamówienia: ten sam NIP daje korektę danych, zmiana NIP daje korektę do zera i nową fakturę. Dwa równoległe żądania dają jeden wynik i 409. | `CorrectInvoiceBuyerTest`, test współbieżności, `AdminInvoiceEndpointTest` |
| F11 | Po wystawieniu dokumentu nabywca dostaje jeden e-mail „Faktura nr … do zamówienia …” albo „Faktura korygująca nr …” z PDF. Ponowienie nie wysyła drugiego. Bez adresu (dane usunięte) nie ma wysyłki. Seed i generator nie wysyłają e-maili. | `SendInvoiceTest`, test na kernelu `test_messaging`, E2E `invoicing.spec.ts` (kasa z danymi firmy, wysyłka, e-mail z PDF, pobranie w koncie, zwrot częściowy, korekta, status KSeF), Mailpit w QA |
| F12 | PDF zawiera elementy z art. 106e ust. 1 (numer, daty, sprzedawca, nabywca, NIP, pozycje, ilość, cena, rabat, wartość, stawka, podsumowanie per stawka, należność). Korekta dodatkowo: „FAKTURA KORYGUJĄCA”, numer i data faktury korygowanej, przyczyna, a dla korekty danych dane przed i po. PDF ma polskie znaki i oznaczenie demo. Tekst z `<script>`, `<img>` i `&` renderuje się jako tekst. | `InvoicePdfTest` (HTML szablonu i PDF z czcionką DejaVu) |
| F13 | Konto klienta: `GET /api/v1/me/orders/{orderId}/invoices` i `GET /api/v1/me/invoices/{invoiceId}/pdf`. Cudzy dokument daje 404, nieodróżnialne od nieistniejącego. PDF ma `Cache-Control: private, no-store`, `Content-Disposition: attachment` z numerem i limit RateLimiter. Szczegóły zamówienia w sklepie mają listę dokumentów z pobraniem. | `CustomerInvoiceEndpointTest`, testy sklepu, skill `security` |
| F14 | Panel, lista faktur: wyszukiwanie (dokładny numer dokumentu, numer zamówienia, NIP), filtry (typ, status KSeF, zakres dat w Europe/Warsaw), sortowanie (data, kwota), paginacja kursorami, stany loading, empty i error, 375 px. Plan zapytania każdego filtra i sortu na danych w skali czyta wiersze rzędu strony. | `AdminInvoiceListEndpointTest`, test planu (skill `persistence`), testy widoków |
| F15 | Panel, karta dokumentu: kopia, dokumenty powiązane, status KSeF z numerem albo błędem. Akcje: PDF, XML, UPO (tylko `accepted`), ponowna wysyłka e-maila (limit, brak adresu daje 422), ponowienie KSeF (tylko `rejected`, inny stan daje 409), korekta danych nabywcy. Karta zamówienia ma sekcję „Faktury”. | `AdminInvoiceEndpointTest`, testy widoków |
| F16 | Uprawnienia: faktury tylko z `finance.invoices.view` (akcje: `finance.invoices.manage`), pracownik bez nich dostaje 403. Ścieżki panelu są tylko w `openapi-admin.json`, sklepu tylko w `openapi.json`. | `AdminRouteAccessTest`, testy kontraktu OpenAPI |
| F17 | XML FA(3) każdego rodzaju dokumentu przechodzi walidację oficjalnym XSD z repo, bez sieci. Rodzaje: faktura firmy, faktura osoby z `BrakID`, korekta zwrotu całkowitego, korekta częściowa, korekta danych, korekta do zera. Kwoty `P_13_x`, `P_14_x` i `P_15` równają się podsumowaniu. Stopka ma oznaczenie demo. | `Fa3XmlTest` |
| F18 | Atrapa KSeF: przejścia stanów z tabeli KSeF. Numer KSeF ma 35 znaków i poprawne CRC-8. Symulacja odrzuceń z ustawień daje `rejected` z kodem. Ponowienie z panelu daje nowe przetwarzanie. Korekta czeka na przyjęcie faktury korygowanej. Wiadomość niezgodna ze stanem nic nie robi. Wyłączony KSeF daje `off`. | `InvoiceKsefTest`, `KsefNumberTest`, `KsefSubmissionTest`, `FakeKsefGatewayTest`, `KsefConcurrencyTest`, `SubmitToKsefOnIssueFlowTest` (kernel `test_messaging`) |
| F19 | Retencja (D10): `invoicing:anonymize-expired` w CronJobie `order-expiry` usuwa dane nabywcy (kopia `buyer`, `buyer_nip`, `buyer_email`) z dokumentów zamówień `demo = false` złożonych ponad 30 dni temu. Działa partiami, po indeksie częściowym. Dokumenty demo zostają. Ponowne uruchomienie nic nie zmienia. Kody wyjścia są jak w `ordering:anonymize-expired`. Anonimizacja zamówień obejmuje `BillingDetails`. | `DbalInvoicePersonalDataTest`, testy polecenia, `DbalOrderPersonalDataTest`, `infra/k8s/tests/test_jobs.py` |
| F20 | Generator i seed tworzą dokumenty według D14, z ciągłą numeracją. Reset usuwa dokumenty. Brak luk i duplikatów sprawdza zapytanie po generatorze. | testy generatora, `test_demo_data_lib.py` |
| F21 | Zdarzenia integracyjne Ordering zastępują domenowe na granicy: e-maile zamówień działają jak przed zmianą. | istniejące testy e-maili, `EventSubscriberTransportTest` |

## Wydajność i skala

- **W1. Transakcja wystawienia:** p95 ≤ 20 ms lokalnie na zamówieniu z 50 pozycjami. Blokada serii trwa tylko tyle, co
  ta transakcja, więc seria przyjmuje ≥ 50 wystawień na sekundę. Wystawień jest tyle, ile wysyłek, a nie ruchu sklepu.
- **W2. PDF:** Dompdf zajmuje CPU, rzędu 0,1–0,3 s na stronę; mierzy to PR PDF na dokumencie z 50 pozycjami. Pobrania
  mają limit, a e-maile idą przez `worker-notifications`.
- **W3. Listy i retencja w skali:** około 9 mln dokumentów przy `server`. Plany listy, filtrów, sortów i partii
  retencji sprawdza test planu na danych z `ANALYZE`.
- **W4. Generator:** czas i dysk profilu `medium` mierzy PR generatora i porównuje z przebiegiem bez dokumentów.
  `diskPeakGb` profili wynika z pomiaru.

## Poza zakresem

- prawdziwy KSeF, kody QR i tryb offline (D9);
- faktury zaliczkowe i pro forma;
- kilka zwrotów jednego zamówienia;
- noty korygujące i duplikaty;
- waluty inne niż PLN i sprzedaż zagraniczna;
- paragony;
- GUS, VIES i Biała lista (D12);
- ERP i eksport CSV (D13);
- operacje masowe w panelu (zaznaczanie, masowy PDF) i wyszukiwanie po nazwisku albo e-mailu nabywcy (pracownik
  szuka przez zamówienie albo kartę klienta);
- ewidencja VAT i JPK;
- inne ustawienia biznesowe w module Configuration.
