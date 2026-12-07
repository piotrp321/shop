# INVOICING: faktury do zamówień

Issue: #1214 (dane firmy i NIP w kasie), rozszerzone do modułu faktur. Zamknięty epik #771 (INVOICING przez zewnętrzny
system fakturowy) przeanalizowany niżej, „Co zostaje z #771”.
Zakres: `apps/api` (nowy moduł `Invoicing`, zmiany w Ordering, DemoData), `apps/store` (kasa, konto, status gościa),
`apps/admin` (faktury, karta zamówienia), `infra/k8s` (CronJob `order-expiry`), `e2e`, `load`, `docs/vision.md`.
Stan: **projekt czeka na decyzje właściciela** (D0–D14). Wymagania opisują wariant z rekomendacjami; inna odpowiedź
zmienia wskazane wymagania i plan (`plan.md`).

Badania źródłowe, z adresem każdego twierdzenia i rozdzieleniem obserwacji od hipotez:
`docs/reports/invoicing-research-platforms-2026-12-07.md` (Shopify, Magento/Adobe Commerce, Shopware, commercetools,
IdoSell, Shoper, duże sklepy w Polsce) i `docs/reports/invoicing-research-ksef-law-2026-12-07.md` (KSeF 2.0, ustawa
o VAT, retencja, biblioteki PHP, systemy fakturowe i ERP). To nie jest porada podatkowa: tezy prawne oznaczone tam
jako hipotezy potwierdza księgowa przed prawdziwą sprzedażą (D0).

## Cel

Kupujący, który w kasie poprosi o fakturę (firma z NIP albo osoba prywatna), dostaje ją bez udziału pracownika:
e-mailem z PDF i w koncie albo na stronie statusu zamówienia. Zwrot zamówienia daje fakturę korygującą. Pracownik
widzi faktury w panelu, pobiera je, wysyła ponownie, wystawia fakturę na późniejsze żądanie, poprawia dane nabywcy
i eksportuje rejestr do CSV. Dokumenty są niezmienne, numeracja ciągła, a model danych pozwala później wysyłać
faktury do KSeF bez przebudowy.

Moduł nie jest systemem księgowym: nie prowadzi ewidencji VAT, JPK, rozrachunków, płatności częściowych ani
zaliczek, nie integruje się z ERP i (w rekomendowanym wariancie D9) nie wysyła faktur do KSeF.

## Platformy w skrócie

| Pytanie | Jak to robią | Wniosek dla Shop |
|---|---|---|
| Faktura czy widok zamówienia | Magento ma encje `Invoice` i `Creditmemo` z własnymi pozycjami; Shopware renderuje dokument z zamrożonej wersji zamówienia i zapisuje plik; Sufio (Shopify) podkreśla, że „order printer” pokazuje bieżące dane zamówienia, więc nie jest fakturą. | Osobny, niezmienny dokument z kopią danych (D5). |
| Numeracja | Magento: tabela sekwencji per typ i sklep (auto_increment, luki po rollbacku); Shopware: zakresy numerów per typ i kanał (SQL albo Redis); IdoSell: przedrostek per sklep i kraj. Ustawa: „kolejny numer w ramach jednej lub więcej serii” (art. 106e ust. 1 pkt 2). | Seria per typ i miesiąc, bez luk (D4). |
| Kiedy wystawić | Shopify (VAT invoices UE): przy złożeniu; Magento: przy capture; Shopware: Flow Builder (np. „paid”); Shoper, IdoSell: przy wybranym statusie; Empik: z potwierdzeniem wysyłki; Decathlon: po płatności i skompletowaniu. | Przy wysyłce (D3). |
| B2B w kasie | Shopware: konto prywatne/firmowe, VAT ID tylko dla firm; Shoper: pole NIP, zalecany wybór „osoba prywatna / firma”; Allegro: `invoice.required`, adres i NIP; Empik, Decathlon, Allegro: NIP-u nie dopisuje się po zamówieniu. | Przełącznik osoba/firma, NIP tylko w kasie (D2). |
| Korekty | Magento credit memo (pełne i częściowe); Shopware `credit_note` i `storno`; IdoSell: korekta przy zwrocie, korekta do zera i nowa faktura przy zmianie danych. KSeF: błędnego NIP nie koryguje się, tylko korekta do zera i nowa faktura; anulowania nie ma. | Korekta do zera przy zwrocie i przy zmianie nabywcy (D7). |
| PDF | Magento: Zend_Pdf na żądanie, bez zapisu; Shopware: Twig → HTML → Dompdf, zapis jako media; IdoSell: link w e-mailu i konto klienta. | dompdf na żądanie z kopii danych (D8). |
| KSeF i księgowość | Shoper, IdoSell przez iFirma, wFirma, Fakturownię albo własny moduł KSeF; commercetools: faktury w ERP. Fakturownia API: KSeF, PDF, korekty, 0–83 zł/mies. Klient PHP KSeF: `n1ebieski/ksef-php-client` (MIT, jeden opiekun). | W demo bez wysyłki do KSeF, XML FA(3) gotowy (D9); bez ERP (D13). |

## Co zostaje z #771

#771 zakładał fakturę po płatności przez API jednego zewnętrznego systemu (KSeF po jego stronie), korektę po zwrocie
i tabelę stawek VAT sprawdzoną przez księgową. Zostaje: dane firmy i NIP w kasie, korekta po zwrocie, tabela stawek
jako warunek prawdziwej sprzedaży (D0). Zmienia się: dokumenty wystawia moduł Shop, nie zewnętrzny system (D1),
a moment wystawienia to wysyłka, nie płatność (D3). Zależności #771 (DELIVERY #120 i operator płatności) nie
blokują: dostawa ma udziały VAT (`OrderDeliveryShare`), a płatność demo daje datę zapłaty.

## Decyzje do akceptacji właściciela

Każda ma rekomendację; jedna odpowiedź „przyjmuję rekomendacje” zamyka wszystkie.

**D0. Zmiana zakresu wizji.** `docs/vision.md`, „Poza zakresem”, wymienia „faktury i KSeF” jako elementy prawdziwej
sprzedaży. Rekomendacja: faktury wchodzą do zakresu jako **dokumenty demonstracyjne** fikcyjnego sprzedawcy
(oznaczone na PDF, bez skutków prawnych); poza zakresem zostają wysyłka do KSeF, ewidencja i pełna zgodność prawna
sprzedawcy. Warunki przed prawdziwą sprzedażą (dopisane do wizji): KSeF (od 1.01.2027 obowiązek dla wszystkich),
retencja faktur do przedawnienia, decyzja kasa fiskalna albo zwolnienie (poz. 41 rozporządzenia Dz.U. 2024 poz. 1902,
zależne od asortymentu), tabela stawek sprawdzona przez księgową, wystawianie na żądanie przez 3 miesiące od końca
miesiąca dostawy (art. 106b ust. 3) i ścisłe reguły faktur zaliczkowych (D3). Zmianę wizji wnosi pierwszy PR epiku.
Odrzucone: pełne fakturowanie zgodne z prawem już teraz (demo nie ma podmiotu, NIP ani certyfikatu KSeF; koszt bez
odbiorcy).

**D1. Własny moduł `Invoicing`, nie zewnętrzny system.** Moduł w API z dokumentami, numeracją, PDF i XML FA(3).
Odrzucone: Fakturownia, inFakt albo wFirma przez API (#771). Mniej kodu i KSeF po stronie dostawcy, ale demo wymaga
konta i sekretu u dostawcy, wysyła dane prawdziwych odwiedzających do podmiotu trzeciego (umowa powierzenia),
a dostawca w trybie demo nie wystawia dokumentów fikcyjnego sprzedawcy. Wariant zostaje opisany jako droga dla
prawdziwej sprzedaży, gdyby utrzymanie KSeF okazało się za drogie.

**D2. Kto dostaje fakturę.** Tylko kupujący, który zaznaczy w kasie „Chcę fakturę” i wybierze firmę (nazwa, NIP,
adres) albo osobę prywatną (imię i nazwisko, adres); adres domyślnie jak adres dostawy. Zamówienie bez prośby nie
dostaje faktury. Później fakturę wystawia tylko pracownik, na żądanie zgłoszone obsłudze (F14), dopóki zamówienie ma dane
osobowe (w demo 30 dni od złożenia, D10). Termin z art. 106b ust. 3 (3 miesiące od końca miesiąca dostawy) jest
warunkiem prawdziwej sprzedaży (D0), bo w demo retencja usuwa dane wcześniej. Klient sam w koncie nie dopisuje danych po zamówieniu
(Empik, Decathlon, Allegro). Odrzucone: faktura do każdego zamówienia (Decathlon) – dokument z danymi każdego
odwiedzającego bez potrzeby; dopisanie NIP przez klienta po zamówieniu – drugi formularz i reguły czasu, bez korzyści
w demo.

**D3. Moment wystawienia: wysyłka.** Faktura `VAT` powstaje automatycznie, gdy zamówienie z prośbą o fakturę
przechodzi w status `shipped`; data sprzedaży = data wysyłki, data zapłaty = data płatności. Anulowanie jest możliwe
tylko przed wysyłką (`OrderStatus::allowedStaffTransitions`), więc nigdy nie wymaga korekty; korektę daje wyłącznie
zwrot. Tak robią Empik, IdoSell, Shoper (status) i Decathlon (po skompletowaniu). Odrzucone: przy płatności – zapłata
przed dostawą to dokument zaliczkowy (`ZAL`, art. 106f ust. 4), a każde anulowanie opłaconego zamówienia wymaga
korekty `KOR_ZAL`; przy złożeniu – zamówienie nieopłacone nie jest sprzedażą. Założenie do potwierdzenia przez
księgową przed prawdziwą sprzedażą: zamówienie opłacone w jednym miesiącu i wysłane w następnym dostaje jedną
fakturę `VAT` przy wysyłce (ściśle art. 106b ust. 1 pkt 4 i art. 106i ust. 2 wymagałyby faktury zaliczkowej dla
podatnika do 15. dnia miesiąca po zapłacie). Skutek retencji: zamówienie, które pracownik wyśle po usunięciu danych
osobowych (30 dni od złożenia, `docs/features/privacy/spec.md`, P1), nie dostaje faktury (F9).

**D4. Numeracja: seria per typ i miesiąc, bez luk.** `FV/2026/12/000123` dla faktur i `KOR/2026/12/000045` dla
korekt; miesiąc daty wystawienia w czasie polskim. Kolejny numer to `max + 1` w serii, liczony pod blokadą doradczą
transakcji tej serii w transakcji zapisu dokumentu; unikalność `(series, sequence)` w bazie jest zabezpieczeniem.
Wycofana transakcja nie zostawia luki. Odrzucone: sekwencja PostgreSQL (`ordering_order_number_seq` zostawia luki,
`apps/api/CLAUDE.md`), tabela liczników (wiersz zakładany przez `INSERT … ON CONFLICT`, nowy wyjątek DBAL bez zysku),
numeracja roczna (miesięczna jest w Polsce powszechna i daje krótsze numery; obie są zgodne z art. 106e).

**D5. Model: agregat `Invoice` z kopią danych.** Dokument `VAT` albo `KOR` z kopią sprzedawcy, nabywcy, pozycji,
dostawy, podsumowania per stawka, płatności i (dla korekty) odwołaniem do faktury korygowanej z przyczyną. Agregat
nie ma metod zmiany treści; jedyna zmiana po wystawieniu to usunięcie danych osobowych przez retencję (D10). Dane
zamówienia czyta przez zapytanie Ordering w chwili wystawienia, nigdy później. Odrzucone: widok zamówienia jako
faktura (Shopify order printer) – zmiana danych zamówienia zmieniałaby wystawiony dokument; faktury częściowe
(Magento) – Ordering zna tylko zwrot całego zamówienia (`docs/features/order-management/spec.md`, P1).

**D6. Kwoty: metoda od brutto per stawka.** Pozycja ma cenę jednostkową brutto (po promocji), ilość, rabat z kodu
i wartość brutto po rabacie z zamówienia (`PriceCopy`, `LineAmounts`). Dostawa to pozycja per udział stawki
(`OrderDeliveryShare`, dziś proporcjonalny do wartości towarów). Podsumowanie per stawka: brutto = suma wartości
brutto pozycji tej stawki, VAT = `round_half_up(brutto × stawka / (100 + stawka))`, netto = brutto − VAT (art. 106e
ust. 7–9 i 11, w FA(3) pola `P_9B`, `P_11A`, `P_13_x`, `P_14_x`). Należność ogółem = suma brutto zamówienia = kwota
zapłaty, zawsze co do grosza. VAT faktury może się różnić o grosze od sumy VAT pozycji zamówienia (Pricing liczy VAT
per pozycja); panel i sklep pokazują na fakturze kwoty faktury. Odrzucone: metoda od netto (sklep B2C pokazuje ceny
brutto, suma do zapłaty mogłaby się rozjechać z płatnością); VAT per pozycja na fakturze (`P_11Vat` jest opcjonalne,
druga reguła sum bez potrzeby).

**D7. Korekty: tylko do zera.** Zwrot zamówienia (status `returned`) daje automatycznie korektę `KOR` do zera faktury
zamówienia, z przyczyną „Zwrot towaru”. Zmiana danych nabywcy przez pracownika (F15) to korekta do zera i nowa
faktura w jednej transakcji (IdoSell; w KSeF jedyna droga przy zmianie NIP). Odrzucone: korekty częściowe, rabaty
po sprzedaży i korekta samych danych nabywcy (`Podmiot2K`) – Ordering ich nie potrzebuje, a jedna reguła daje jedną
ścieżkę testów; faktury zaliczkowe i pro forma.

**D8. PDF: dompdf, renderowany na żądanie z kopii.** Nowa zależność `dompdf/dompdf` (LGPL-2.1, czysty PHP, używa go
Shopware). Szablon HTML w PHP z ucieczką każdego tekstu, czcionka DejaVu (polskie znaki), oznaczenie „Dokument
demonstracyjny – nie jest fakturą VAT”. PDF powstaje przy pobraniu i przy wysyłce e-maila; nie jest przechowywany.
Treść dokumentu jest niezmienna, bo pochodzi z niezmiennej kopii; szablon może zmienić wygląd starych dokumentów,
co przy KSeF jest normą (dokumentem jest XML, PDF to wizualizacja). Odrzucone: zapis PDF w Garage (Shopware,
IdoSell) – bucket, sprzątanie, retencja plików i krok asynchroniczny bez zysku w demo; Gotenberg – nowa usługa;
mPDF – GPL-2.0; strona HTML do druku zamiast PDF – brak pliku do e-maila i panelu.

**D9. KSeF: struktura FA(3) bez wysyłki.** Moduł generuje XML FA(3) z kopii dokumentu (`XMLWriter`, bez zależności),
test sprawdza go schematem XSD z `crd.gov.pl` zapisanym w repo, panel pozwala pobrać XML. Wysyłki do KSeF nie ma.
Powody: sprzedawca demo jest fikcyjny; środowisko testowe KSeF ma dane współdzielone między integratorami, więc dane
prawdziwych odwiedzających nie mogą tam trafić; produkcja wymaga certyfikatu i NIP prawdziwego podmiotu; API KSeF
zmienia się co kilka tygodni (2.8–2.11 w 2026), a utrzymanie bez odbiorcy to czysty koszt. Odrzucone: wysyłka do
środowiska testowego przez `n1ebieski/ksef-php-client` (MIT, PHP ^8.4, jeden opiekun; dochodzą kody QR przez
`endroid/qr-code`, kolejka z limitem 180 faktur/h, obsługa 429 i offline24) – osobna decyzja przed prawdziwą sprzedażą;
brak XML – model nie byłby sprawdzony na zgodność z FA(3), a koszt XML jest mały.

**D10. Retencja: faktury demo jak zamówienia, 30 dni.** Faktura zamówienia z `demo = false` traci dane nabywcy (nazwa
albo imię i nazwisko, NIP, adres) razem z zamówieniem: 30 dni od jego złożenia (P1), tym samym CronJobem
`order-expiry`. Zostają numer, daty, pozycje i kwoty; PDF pokazuje „Dane usunięte”. Uzasadnienie: sprzedawca jest
fikcyjny, więc nie ma obowiązku przechowywania (art. 112, 112aa), a przechowanie danych prawdziwych osób na
fikcyjnym dokumencie nie ma podstawy z art. 6 ust. 1 lit. c RODO. Anonimizacja zamówień zostaje bez zmian, poza tym,
że obejmuje też dane do faktury na zamówieniu. Warunek prawdziwej sprzedaży (D0): faktury i dane nabywcy na nich
zostają do przedawnienia zobowiązania (5 lat od końca roku, art. 70 Ordynacji; w KSeF 10 lat, art. 112aa), mimo
żądania usunięcia (RODO art. 17 ust. 3 lit. b); anonimizacja zamówień obejmuje wtedy tylko e-mail, telefon i adres
dostawy. Odrzucone: przechowywanie danych na fakturach demo 5 lat – sprzeczne z celem #119 bez obowiązku prawnego.

**D11. Panel: lista, karta, akcje; role `admin` i `support`.** Lista faktur (filtry: numer, numer zamówienia, NIP, typ,
zakres dat; sort po dacie wystawienia), karta dokumentu, pobranie PDF i XML, ponowna wysyłka e-maila, wystawienie na
żądanie, zmiana danych nabywcy, eksport rejestru CSV; sekcja „Faktury” w karcie zamówienia. Uprawnienia jak
`CUSTOMER_SERVICE` zamówień (`admin`, `support`); `warehouse` i `marketing` nie widzą faktur. Odrzucone: wyszukiwanie
po nazwie nabywcy (indeks trigramowy na liście, która ma już numer i NIP); osobna rola księgowa (brak takiego
użytkownika w demo).

**D12. Bez weryfikacji NIP w rejestrach.** NIP: 10 cyfr po usunięciu spacji i myślników, suma kontrolna (wagi
6,5,7,2,3,4,5,6,7). Odrzucone na etap demo: Biała lista VAT (limit 100 zapytań/dzień w `search`, zewnętrzna
zależność w kasie), VIES (sprzedaż tylko w Polsce), GUS/CEIDG (podpowiedź danych po NIP).

**D13. Bez integracji z ERP.** Rejestr sprzedaży jako CSV z panelu (wspólny `CsvDownload`) i XML FA(3) każdego
dokumentu wystarczają do importu w programie księgowym. Zdarzenie `InvoiceIssued` (outbox) jest punktem podpięcia
przyszłej integracji; przy prawdziwej sprzedaży kanałem do księgowości jest sam KSeF. Odrzucone: API dla ERP,
eksport EDI, integracje Optima, Subiekt, enova, Symfonia (ERP desktopowe łączą się przez partnerów).

**D14. Faktury w danych demo.** Generator (`docs/features/demo-data/spec.md`) prosi o fakturę w ok. 10% zamówień
(ok. 70% z nich na firmę), wystawia faktury zamówieniom wysłanym, dostarczonym i zwróconym oraz korekty zwróconym,
z ciągłą numeracją per miesiąc; seed lokalny ma kilka faktur i jedną korektę. Przy `full` (50 mln zamówień) to ok.
5 mln dokumentów. Numerację nadaje osobny krok SQL po zapisie zamówień, w jednym procesie (jak krok stanów):
`INSERT … SELECT` z `row_number() OVER (PARTITION BY series ORDER BY issued_at, id)` przesuniętym o istniejące
`max(sequence)` serii, pod blokadami serii, więc nie zależy od podziału zamówień na części i nie zderza się
z fakturą wystawioną w panelu przy otwartym sklepie. Reset danych demo czyści tabele faktur (`DbalInvoicingReset`
i lista tabel resetu w `infra/k8s/scripts/demo-data-lib.sh`), a `diskPeakGb` profili rośnie o dokumenty. Odrzucone: brak faktur w danych demo (pusta lista w panelu i brak pomiaru planów zapytań w skali).

## Architektura

### Moduł `Invoicing`

Nowy bounded context `src/Invoicing/{Domain,Application,Infrastructure,UI}`. Jak Payment zależy od Ordering w jedną
stronę: `Invoicing_Infrastructure → Ordering_Application` (zapytania i zdarzenia integracyjne Ordering), Ordering nie
zna Invoicing w żadnej warstwie. Reguła Deptrac i komentarz w `deptrac.yaml` („Only Payment depends on Ordering”)
zmieniają się w tym samym PR.

- **Ordering publikuje zdarzenia integracyjne** w `Ordering/Application/Event` (wzorzec Catalog,
  `IntegrationEvents::translate`): `OrderShipped` i `OrderReturned` z id zamówienia. Dzisiejsze handlery e-maili
  przechodzą na te klasy; routing `notifications` w `messenger.yaml` i `EventSubscriberTransportTest` zmieniają się
  razem z nimi.
- **Zapytanie `GetOrderForInvoice`** (Ordering Application) daje to, czego potrzebuje faktura: numer, status, `demo`,
  datę złożenia, płatności i wysyłki, prośbę o fakturę, kontakt (e-mail do wysyłki), pozycje (nazwa, ilość,
  `PriceCopy`, `LineAmounts`), dostawę z udziałami, sumy. Zapytanie `OrderAccess` (istniejące) rozstrzyga dostęp
  klienta i gościa.
- **Dane do faktury w zamówieniu.** Value object `InvoiceRequest` w Ordering Domain (nullable na `Order`): typ
  (`company`, `person`), nazwa albo imię i nazwisko, NIP (tylko firma), adres (ulica, kod NN-NNN, miasto, kraj PL).
  Zamrożony przy złożeniu, część odcisku żądania (`RequestFingerprint`) tylko wtedy, gdy jest, więc dzisiejsze
  odciski się nie zmieniają.

### Wystawienie i korekta

| Krok | Gdzie | Gwarancja |
|---|---|---|
| `OrderShipped` → `IssueInvoiceForOrder` | handler Invoicing na kopii zdarzenia w `notifications` (`worker-notifications`, `fromTransport`), więc zaległość `events` (indeksowanie, ceny, import) nie opóźnia faktury, tak jak nie opóźnia e-maili | ponowienie nie daje drugiej faktury (idempotencja ze stanu) |
| `OrderReturned` → `CorrectInvoiceForReturn` | jw. | reguły dokumentów zamówienia niżej |
| zapis dokumentu | jedna transakcja `command.bus`: blokada zamówienia, odczyt `GetOrderForInvoice`, blokady serii, numer, zapis, zdarzenie `InvoiceIssued` w outboxie | dokument i zdarzenie razem albo wcale |
| `InvoiceIssued` → e-mail z PDF | transport `notifications`, raz (znacznik wysyłki z dzierżawą) | ponowienie nie wysyła drugi raz |

- **Reguły dokumentów zamówienia (idempotencja ze stanu, pod blokadą zamówienia).** Zamówienie ma co najwyżej
  jedną nieskorygowaną fakturę (faktura `VAT`, do której nie odwołuje się żadna korekta). Status zamówienia handler
  czyta od nowa pod blokadą, ale Ordering zmienia status bez tej blokady, więc poprawność końcową daje handler
  zwrotu, który zawsze działa ostatni dla zwróconego zamówienia:

  | Operacja | Warunek pod blokadą | Wynik |
  |---|---|---|
  | automat wysyłki | zamówienie ma `InvoiceRequest` i żadnej faktury | faktura `VAT`; inaczej nic |
  | zwrot | jest nieskorygowana faktura | korekta `KOR` do zera każdej nieskorygowanej faktury (pochodzi z automatu, F14 albo F15) |
  | zwrot | nie ma żadnej faktury, a zamówienie ma `InvoiceRequest` | faktura `VAT` i jej korekta |
  | zwrot | pozostałe przypadki | nic |
  | F14 (panel) | brak nieskorygowanej faktury, status `shipped` albo `delivered`, dane osobowe obecne | faktura `VAT`; nieskorygowana faktura: 409, inny status albo dane usunięte: 422 |
  | F15 (panel) | dokument jest nieskorygowaną fakturą `VAT`, status inny niż `returned`, dane obecne | korekta do zera i nowa faktura; skorygowana: 409, `returned` albo dane usunięte: 422 |

  Ponowiona wiadomość i ponowione żądanie panelu nie dają więc drugiego dokumentu, bez osobnego klucza
  idempotencji. Gdy F14 albo F15 przeczyta status sprzed równoległego zwrotu, nowa faktura zostaje nieskorygowana
  tylko do chwili, gdy handler zwrotu (czekający na tę samą blokadę) ją skoryguje.
- **Blokady, zawsze w tej kolejności:** `pg_advisory_xact_lock(0x4946, crc32(orderId))` (jedno zamówienie naraz:
  automat i pracownik nie wystawią dwóch faktur, nawet na granicy miesięcy, gdy serie są różne), potem blokady serii
  `pg_advisory_xact_lock(0x494E, crc32(series))` w porządku alfabetycznym serii (`FV/…` przed `KOR/…`), więc korekta
  z nową fakturą nie zakleszczy się z inną transakcją. Pod blokadą zamówienia handler sprawdza regułę
  idempotencji wyżej.
- **Krótka transakcja:** wewnątrz nie ma PDF, e-maila ani wywołań sieciowych; blokada serii trwa tyle co kilka
  `INSERT` (budżet niżej, W1).
- **Wyjątki od persystencji przez rekordy ORM:** brak nowych. Blokady doradcze są ogólnie dozwolone
  (`apps/api/CLAUDE.md`), `max(sequence)` liczy repozytorium; nowe klucze (`0x4946`, `0x494E`) dopisuje się do listy
  kluczy w `apps/api/CLAUDE.md`. Retencja faktur (D10) robi partię jak `DbalOrderPersonalData` (CTE z `FOR UPDATE
  SKIP LOCKED`) i dopisuje się do listy wyjątków tym samym zdaniem.
- **Awaria w połowie:** handler bez wyniku zostaje w ponowieniach `events`, potem w `failed` z alertem jak inne
  handlery; ponowienie z `failed` jest bezpieczne (idempotencja ze stanu). Pracownik może też wystawić fakturę ręcznie
  (F14), co nie dubluje dokumentu, bo kolejny automat znajdzie fakturę zamówienia i nic nie zrobi.

### Dane

`invoicing_invoice` (id, `kind` `VAT`/`KOR`, `series`, `sequence`, `number`, `order_id`, `order_number`,
`order_placed_at`, `demo`, `issued_at`, `sale_date`, `paid_at`, kopia sprzedawcy, kopia nabywcy, `corrected_invoice_id`,
`correction_reason`, sumy brutto/netto/VAT, `personal_data_removed`) i `invoicing_invoice_line` (pozycja albo udział
dostawy, nazwa, ilość, cena jednostkowa brutto, rabat, wartość brutto, stawka) oraz `invoicing_invoice_rate`
(podsumowanie per stawka). Indeksy: unikalne `(series, sequence)` i `number`; `(order_id)`, przez który idzie też
filtr numeru zamówienia (panel zamienia numer na id zapytaniem Ordering); listy panelu
`(issued_at, id)`; NIP częściowy `WHERE buyer_nip <> ''`; retencja częściowy `(order_placed_at, id) WHERE NOT demo
AND NOT personal_data_removed`. Kwoty w groszach (`int`), stawka w punktach bazowych jak w Pricing.

Sprzedawca: parametry w konfiguracji Symfony (nie zmienne środowiska, więc bez zmian w compose i chartcie), dane
fikcyjne z poprawną sumą kontrolną NIP; kopia na każdym dokumencie.

## Wymagania

| # | Wymaganie | Sprawdza |
|---|---|---|
| F1 | Złożenie zamówienia (gość i klient) przyjmuje opcjonalne `invoice` z `type` (`company`/`person`), `name`, `nip` (tylko `company`, wymagany), `street`, `postalCode`, `city`. NIP z odstępami i myślnikami jest normalizowany do 10 cyfr; zła długość, zła suma kontrolna, NIP przy `person`, brak NIP przy `company` i każde pole złe według reguł adresu dostawy (długość, znaki sterujące, same białe znaki Unicode, kod NN-NNN) dają 422 z polem naruszenia i polskim komunikatem. Brak `invoice` = zamówienie bez faktury, jak dziś. | testy jednostkowe `InvoiceRequest` i `Nip`, `GuestOrderEndpointTest`, `CustomerOrderEndpointTest` |
| F2 | `invoice` jest częścią odcisku żądania tylko, gdy jest: powtórzenie złożenia z tym samym kluczem i inną prośbą o fakturę daje konflikt klucza; zamówienia bez faktury mają ten sam odcisk co przed zmianą. | `RequestFingerprintTest` |
| F3 | Panel w karcie zamówienia pokazuje dane do faktury, sklep pokazuje je w podsumowaniu zamówienia (konto i status gościa); BFF przekazuje pola `invoice` (`GUEST_ORDER_FIELDS`, `CUSTOMER_ORDER_FIELDS`). | testy widoków panelu i sklepu, E2E kasy |
| F4 | Kasa: pole wyboru „Chcę fakturę”, przełącznik „Firma / Osoba prywatna”, pola zależne od typu, adres domyślnie skopiowany z adresu dostawy z możliwością zmiany; błędy pól z API przy polach, fokus na pierwsze błędne pole; działa z klawiatury i na 375 px. | `CheckoutPage.test.tsx`, E2E kasy, skill `ui` |
| F5 | Przejście zamówienia z prośbą o fakturę w `shipped` wystawia jedną fakturę `VAT` z numerem `FV/RRRR/MM/NNNNNN` (miesiąc daty wystawienia w Europe/Warsaw), kopią sprzedawcy, nabywcy, pozycji, dostawy i podsumowania per stawka (D6). Zamówienie bez prośby nie dostaje faktury. Powtórzona wiadomość nie daje drugiej faktury. | `IssueInvoiceForOrderTest` (aplikacja), `InvoiceTest` (domena), test na kernelu `test_messaging` |
| F6 | Kwoty: suma brutto faktury = suma brutto zamówienia (z dostawą) dla każdej kombinacji stawek, rabatów z kodu, promocji i dostawy darmowej i płatnej; VAT per stawka liczony od sumy brutto stawki z zaokrągleniem połówkowym w górę; netto = brutto − VAT. Przypadki graniczne: 1 gr, pozycja z rabatem do 0, dwie stawki i dostawa dzielona, wiele pozycji z resztą groszową. | `InvoiceAmountsTest` (testy tablicowe) |
| F7 | Numeracja: N równoległych wystawień w jednej serii daje numery 1..N bez luk i duplikatów; wycofana transakcja nie zużywa numeru; seria zaczyna się od 1 w każdym miesiącu i typie. | `InvoiceNumberingConcurrencyTest` (PostgreSQL, ≥ 20 procesów), `DoctrineInvoiceRepositoryTest` |
| F8 | Zwrot (`returned`) daje korektę `KOR/RRRR/MM/NNNNNN` do zera każdej nieskorygowanej faktury zamówienia, z odwołaniem do jej numeru, przyczyną „Zwrot towaru”, pozycjami z wartością przeciwną i sumą 0 po korekcie, według reguł dokumentów zamówienia; zwrot zamówienia bez faktury i bez prośby nie daje dokumentu; zwrot przetworzony przed automatem wysyłki daje fakturę i korektę; powtórzenie nie daje drugiej korekty. Przypadki: faktura z F14, potem zwrot; F15 po zwrocie (422); F15 równolegle ze zwrotem (żadna faktura nie zostaje nieskorygowana). | `CorrectInvoiceForReturnTest`, test współbieżności |
| F9 | Zamówienie, którego dane osobowe usunęła retencja przed wysyłką, nie dostaje faktury: handler kończy się bez dokumentu i z ostrzeżeniem w logu; karta zamówienia w panelu pokazuje „Faktura nie została wystawiona: dane nabywcy usunięte”. | `IssueInvoiceForOrderTest`, test widoku panelu |
| F10 | Po wystawieniu faktury albo korekty nabywca dostaje jeden e-mail „Faktura nr … do zamówienia …” z PDF w załączniku; ponowienie wiadomości nie wysyła drugiego; brak e-maila (dane usunięte) = brak wysyłki. Pracownik może wysłać ponownie (F16). | `SendInvoiceTest`, test na kernelu `test_messaging`, Mailpit w QA |
| F11 | PDF: wszystkie elementy z art. 106e ust. 1 obecne w kopii (numer, daty, sprzedawca, nabywca, NIP, pozycje, ilość, cena brutto, rabat, wartość, stawka, podsumowanie per stawka, należność), korekta dodatkowo „FAKTURA KORYGUJĄCA”, numer i data faktury korygowanej, przyczyna; polskie znaki; oznaczenie dokumentu demonstracyjnego; każdy tekst nabywcy i nazwy produktu przechodzi przez ucieczkę HTML (nazwa z `<script>`, `<img>` i `&` renderuje się jako tekst). Dwa renderowania tej samej faktury dają ten sam tekst. | `InvoicePdfTest` (tekst wyciągnięty z PDF), test ucieczki |
| F12 | Klient pobiera fakturę zamówienia ze swojego konta (`GET /api/v1/me/orders/{orderId}/invoices`, `GET /api/v1/me/invoices/{invoiceId}/pdf`), gość ze strony statusu z `Order-Access-Token` (`GET /api/v1/orders/{orderId}/invoices`, `GET /api/v1/orders/{orderId}/invoices/{invoiceId}/pdf`). Cudza faktura, zły token, faktura innego zamówienia: 404, bez różnicy w treści i czasie odpowiedzi od nieistniejącej. PDF ma `Cache-Control: private, no-store` i `Content-Disposition: attachment` z numerem w nazwie. Pobrania mają limit RateLimiter. | `CustomerInvoiceEndpointTest`, `GuestInvoiceEndpointTest`, skill `security` |
| F13 | Panel: lista faktur z paginacją keyset po `(issued_at, id)`, filtry numer (dokładny), numer zamówienia, NIP, typ, zakres dat; karta dokumentu z korektami i fakturą korygowaną; pobranie PDF i XML; stany loading, empty, error; 375 px. Plan zapytania listy i każdego filtra na danych w skali czyta liczbę wierszy rzędu strony, nie całego indeksu (`EXPLAIN (ANALYZE, BUFFERS)`); filtr numeru zamówienia idzie przez id zamówienia. | `AdminInvoiceListEndpointTest`, test planu (skill `persistence`), testy widoków panelu |
| F14 | Pracownik wystawia fakturę zamówieniu bez nieskorygowanej faktury na żądanie (formularz danych nabywcy jak w kasie): tylko status `shipped` albo `delivered` i tylko, gdy zamówienie ma dane osobowe; inny status albo dane usunięte: 422 z polskim komunikatem; zamówienie z nieskorygowaną fakturą: 409. | `IssueInvoiceOnRequestTest`, `AdminIssueInvoiceEndpointTest` |
| F15 | Zmiana danych nabywcy nieskorygowanej faktury: korekta do zera z przyczyną „Zmiana danych nabywcy” i nowa faktura z nowymi danymi w jednej transakcji; dokument skorygowany: 409; zamówienie `returned` albo dane usunięte przez retencję: 422; dwa równoległe żądania dają jedną parę dokumentów i 409. | `ReplaceInvoiceBuyerTest`, test współbieżności |
| F16 | Ponowna wysyłka e-maila z panelu wysyła PDF na adres z zamówienia, z limitem częstotliwości; brak adresu: 422. | `ResendInvoiceTest` |
| F17 | Eksport rejestru CSV (wspólny `CsvDownload`, limit 10 000 wierszy, filtry listy): numer, typ, data wystawienia, data sprzedaży, nabywca, NIP, netto/VAT/brutto per stawka i razem, numer faktury korygowanej. | `ExportInvoicesEndpointTest` |
| F18 | Uprawnienia: listę, kartę, pliki, eksport i akcje mają `admin` i `support`; `warehouse` i `marketing` dostają 403; nowe uprawnienia w voterze Invoicing. Ścieżki panelu tylko w `openapi-admin.json`, sklepu tylko w `openapi.json`. | `InvoiceVoterTest`, testy endpointów, testy kontraktu OpenAPI |
| F19 | XML FA(3) każdego dokumentu (faktura i korekta, firma z NIP i osoba z `BrakID`) przechodzi walidację schematem XSD FA(3) zapisanym w repo; kwoty `P_13_x`, `P_14_x`, `P_15` równe podsumowaniu dokumentu. | `Fa3XmlTest` |
| F20 | Retencja (D10): `invoicing:anonymize-expired` w CronJobie `order-expiry` usuwa dane nabywcy (nazwa, NIP, adres) z dokumentów zamówień `demo = false` złożonych ponad 30 dni temu, partiami po częściowym indeksie; dokumenty demo nie tracą danych; ponowne uruchomienie nic nie zmienia; kody wyjścia i alerty jak `ordering:anonymize-expired` (P6). Anonimizacja zamówień obejmuje też `InvoiceRequest`. | `DbalInvoicePersonalDataTest`, `AnonymizeExpiredInvoicesCommandTest`, `DbalOrderPersonalDataTest`, `infra/k8s/tests/test_jobs.py` |
| F21 | Generator i seed tworzą faktury według D14 z ciągłą numeracją per seria, także gdy w trakcie generowania pracownik wystawia fakturę w panelu; reset danych demo usuwa faktury; po generatorze F7 (brak luk i duplikatów w każdej serii) jest sprawdzane zapytaniem. | testy generatora (`demo-data.yml` i smoke w CI), `test_demo_data_lib.py` |
| F22 | Zdarzenia integracyjne Ordering zastępują domenowe na granicy: e-maile zamówień działają jak przed zmianą. | istniejące testy e-maili, `EventSubscriberTransportTest` |

## Wydajność i skala

- **W1. Budżet transakcji wystawienia:** p95 ≤ 20 ms lokalnie (blokady, odczyt zamówienia, zapis dokumentu
  z pozycjami i outbox), mierzone w PR rdzenia na zamówieniu z 50 pozycjami; blokada serii jest trzymana tylko przez
  tę transakcję, więc seria przyjmuje ≥ 50 wystawień na sekundę. Wystawień jest tyle, ile wysyłek, a wysyłkę zmienia
  pracownik albo generator, nie ruch sklepu. Pomiar spod obciążenia innych stosów jest porównawczy (skill `perf`).
- **W2. PDF:** dompdf zajmuje CPU workera albo żądania (rzędu 0,1–0,3 s na stronę, do zmierzenia w PR PDF na
  fakturze z 50 pozycjami). Pobrania mają limit (F12), e-maile idą przez `worker-notifications`.
- **W3. Listy i retencja w skali:** 5 mln dokumentów przy `full`; plan listy, filtrów i partii retencji sprawdzany
  testem planu na danych z `ANALYZE` (skill `persistence`), jak P7 prywatności.
- **W4. Generator:** faktury powstają w osobnym kroku SQL po zamówieniach (D14); czas `medium` mierzony
  w PR generatora i porównany z przebiegiem bez faktur.

## Poza zakresem

Wysyłka do KSeF i kody QR (D9), faktury zaliczkowe, pro forma, częściowe i korekty częściowe (D5, D7), noty
korygujące, duplikaty (PDF zawsze można pobrać ponownie), waluty inne niż PLN i sprzedaż zagraniczna (VIES, OSS),
paragony i kasa fiskalna, weryfikacja NIP w rejestrach (D12), zapisane dane do faktury w koncie klienta, integracje
z ERP i systemami fakturowymi (D13), ewidencja VAT i JPK.
