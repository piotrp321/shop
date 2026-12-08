# Fakturowanie w platformach e-commerce: badanie na potrzeby modułu Invoicing

Data badania: 2026-12-07. Cel: wzorce dla modułu Invoicing w sklepie demo (Symfony 8, DDD, PostgreSQL, Polska, PLN).

Konwencja:
- **OBSERWACJA**: wynika wprost z dokumentacji albo kodu (podane źródło).
- **HIPOTEZA**: mój wniosek albo uogólnienie, niepotwierdzone wprost w źródle.
- „Nie zweryfikowano”: nie znalazłem źródła; nie zgaduję.

Źródła odczytane narzędziem WebFetch/WebSearch (dokumentacja, kod na GitHubie, strony pomocy). Strony pomocy sklepów
detalicznych bywają stare; przy każdej zaznaczam, czego dotyczy.

---

## 1. Tabela porównawcza

| Obszar | Shopify | Magento / Adobe Commerce | Shopware 6 | commercetools | IdoSell | Shoper | Duże sklepy PL (x-kom, Empik, Decathlon, Allegro) |
|---|---|---|---|---|---|---|---|
| Faktury w rdzeniu | Tak, ale wąsko: „VAT invoices” Shopify Tax tylko dla zamówień do UE/UK, generowane przy złożeniu zamówienia; szablony dokumentów do druku; pełne fakturowanie w aplikacjach (Sufio) | Tak: encja `Invoice` i `Creditmemo` w module Sales | Tak: dokumenty `invoice`, `credit_note`, `storno`, `delivery_note` | Nie: faktury w ERP, w commercetools tylko odnośniki w polach Custom | Tak: FV, pro forma, zaliczkowe, korygujące, paragony | Domyślnie tylko pro forma; FV przez „Shoper Faktury i Magazyn” albo wFirma/iFirma/Fakturownia | Własne systemy (ERP); Allegro tylko przekazuje dane, faktury wystawia sprzedawca |
| B2B w kasie | Pole „Company VAT number” (walidacja VIES, Shopify Tax), B2B: Tax ID na lokalizacji firmy | VAT ID w adresie + walidacja VIES i przydział grupy klienta; B2B company: VAT/TAX ID | Typ konta prywatne/firmowe; VAT ID tylko dla firm | Adres rozliczeniowy + Custom Fields | Dane do faktury w zamówieniu | Pole NIP jako „dodatkowe pole formularza”; aplikacja pobiera dane z CEIDG | NIP podany przy zamówieniu; po zamówieniu na osobę prywatną NIP-u nie da się dodać (Empik, Decathlon) |
| Numeracja | Nie zweryfikowano (natywne VAT invoices) | `sales_sequence`: tabela sekwencji per typ i sklep, auto_increment, wzorzec prefiks + 9 cyfr + sufiks | Number ranges per typ dokumentu i kanał sprzedaży, wzorzec `{n}`, `{date}`; storage SQL albo Redis | ERP | Automatycznie po wystawieniu, przedrostek per sklep i kraj | Nie zweryfikowano | — |
| Moment wystawienia | Przy złożeniu zamówienia (VAT invoices) | Ręcznie; automatycznie przy „Authorize and Capture” | Ręcznie albo Flow Builder (np. order placed, transakcja „paid”) | Subskrypcja `OrderCreated` → ERP | Automatycznie (status) i ręcznie; blokada wysyłki bez dokumentu | Automatycznie przy wybranym statusie zamówienia | Empik: z potwierdzeniem wysyłki; Decathlon: po zaksięgowaniu płatności i skompletowaniu |
| Częściowe | — | Tak (ilości per pozycja) | Nie w rdzeniu (wtyczki) | ERP | Zaliczkowe | — | — |
| Korekty | Sufio: credit notes, faktura nie jest zmieniana | Credit memo (pełny/częściowy, online/offline, adjustment refund/fee) | `credit_note` (pozycje typu credit), `storno` (odwrócenie całej faktury) | ERP | Korekta przy zwrocie/reklamacji, korekta do zera, brak noty korygującej | Przez program fakturowy | Empik: korekta drobnych błędów; zmiana na inną firmę niemożliwa |
| PDF | Natywny PDF (VAT invoices) | Zend_Pdf, generowany na żądanie, nieprzechowywany | Twig → HTML → Dompdf, zapisywany jako media; ZUGFeRD/XRechnung | ERP | PDF + XML KSeF | — | Załącznik e-mail / konto klienta |
| Konto klienta | Strona potwierdzenia zamówienia (VAT invoices) | Tak (kontrolery `Invoice`, `PrintInvoice`) | Tak, gdy typ dokumentu ma „display in customer account” | Link w Custom Field | Tak + link w e-mailu | Tak (panel klienta przy zamówieniu) | Tak (Empik, Decathlon) |

---

## 2. Shopify

### 2.1 B2B/B2C w kasie
- OBSERWACJA: pole „Company name” w formularzu kasy jest opcjonalne albo wymagane; ustawienie „Required” może psuć
  Apple Pay / Google Pay. https://help.shopify.com/manual/checkout-settings/checkout-form-options
- OBSERWACJA: od 2026-02-25 sprzedawcy z Shopify Tax w UE/UK mogą włączyć walidację numeru VAT w kasie (pole
  „Company VAT number” = Optional); numer sprawdzany pod kątem formatu i ważności, co „nie potwierdza, że klient jest
  uprawniony do użycia numeru”; numer zapisywany w profilu klienta; reverse charge zależy od kraju lokalizacji
  realizacji. https://changelog.shopify.com/posts/vat-number-validation-available-in-checkout
- OBSERWACJA: walidacja w VIES (strona pomocy w wersji chorwackiej): https://help.shopify.com/hr/manual/taxes/shopify-tax/vat-validate
- OBSERWACJA (B2B): każda lokalizacja firmy ma własny Tax ID, zwolnienia podatkowe, adres dostawy i rozliczeniowy,
  warunki płatności; adres dostawy podany w kasie B2B dotyczy tylko tego zamówienia. Pole w API: `tax_registration_id`
  (Liquid), `taxIdentifier` (Customer API). https://help.shopify.com/en/manual/b2b/companies ,
  https://shopify.dev/docs/api/liquid/objects/company_location

### 2.2 Model danych, numeracja
- OBSERWACJA: natywne „VAT invoices” (Shopify Tax) są generowane automatycznie dla zamówień z adresem docelowym w UE
  lub UK („Generate and display invoices when orders are placed”), nie są wysyłane e-mailem automatycznie, PDF do
  pobrania przez sprzedawcę, klient widzi je na stronie potwierdzenia zamówienia. Numeracja: nie zweryfikowano.
  https://help.shopify.com/en/manual/taxes/shopify-tax/vat-invoices
- OBSERWACJA: szablony dokumentów (faktura, list przewozowy, pick list) drukuje się z panelu bez aplikacji; aplikacje
  Order Printer nie są już dostępne dla nowych instalacji.
  https://help.shopify.com/en/manual/fulfillment/managing-orders/printing-orders ,
  https://help.shopify.com/en/manual/fulfillment/managing-orders/printing-orders/order-printer
- OBSERWACJA (materiał marketingowy Sufio): aplikacje typu „order printer” renderują dokument z bieżących danych
  zamówienia, które się zmieniają; Sufio tworzy osobne faktury i noty uznaniowe przy zwrotach i edycjach, a wystawionej
  faktury nie zmienia; numeracja sekwencyjna, e-faktury (Peppol, ZUGFeRD, Factur-X, KSeF).
  https://apps.shopify.com/sufio , https://sufio.com/alternative/shopify-order-printer/
- HIPOTEZA: dokument drukowany z szablonu Liquid nie jest niezmiennym snapshotem (renderuje stan zamówienia w chwili
  druku); to główna różnica między „drukiem zamówienia” a fakturą księgową.

### 2.3–2.8
- Moment: VAT invoices przy złożeniu zamówienia (wyżej). Korekty: tylko w aplikacjach (Sufio). PDF: natywny PDF
  VAT invoice. Panel: pobranie z zamówienia. Integracje: aplikacje (Sufio „data export”), ERP przez API.
- Nie zweryfikowano: stawki VAT dostawy i zaokrąglenia w natywnych VAT invoices.

---

## 3. Magento / Adobe Commerce

### 3.1 B2B/B2C w kasie
- OBSERWACJA: walidacja VAT ID (VIES) z automatycznym przydziałem grupy klienta według wyniku walidacji; grupa może
  zmienić się po zmianie VAT ID domyślnego adresu; w one-page checkout zmiana grupy może być emulowana.
  https://experienceleague.adobe.com/en/docs/commerce-admin/stores-sales/site-store/taxes/vat ,
  https://commerce-docs.github.io/merchdocs-archive/user-guide/v2.3/tax/vat-validation-configure.html
- OBSERWACJA (B2B): konto firmy ma Company Legal Name, VAT/TAX ID, Reseller ID i Legal Address; profil edytuje admin
  firmy w sklepie albo administrator w panelu.
  https://experienceleague.adobe.com/en/docs/commerce-admin/b2b/companies/account-company-create
- Faktura bierze adres rozliczeniowy zamówienia (HIPOTEZA na podstawie modelu `sales_order_address`; nie sprawdzałem
  szablonu PDF).

### 3.2 Model danych, niezmienność, numeracja
- OBSERWACJA: `Invoice` ma stany `STATE_OPEN=1`, `STATE_PAID=2`, `STATE_CANCELED=3`; `register()` rejestruje pozycje
  z ilością > 0 i dodaje kwoty faktury do sum „invoiced” zamówienia; `cancel()` możliwe tylko w stanie open (odejmuje
  sumy, zamówienie wraca do processing); `canRefund()` tylko w stanie paid i gdy pozostało coś do zwrotu.
  `app/code/Magento/Sales/Model/Order/Invoice.php`, repo magento/magento2 (gałąź 2.4-develop).
- OBSERWACJA: po utworzeniu faktury zamówienie „moves to a state in which it cannot be canceled or changed”.
  https://experienceleague.adobe.com/en/docs/commerce-admin/stores-sales/order-management/invoices
- OBSERWACJA (numeracja): `increment_id` nadawany w `_beforeSave` tylko dla nowych encji:
  `$this->sequenceManager->getSequence($object->getEntityType(), $storeId)->getNextValue()` —
  `app/code/Magento/Sales/Model/ResourceModel/EntityAbstract.php`.
- OBSERWACJA: `Sequence::getNextValue()` wstawia pusty wiersz do tabeli sekwencji i czyta `lastInsertId`; wartość =
  `(lastId - start_value) * step + start_value`, format `DEFAULT_PATTERN = "%s%'.09d%s"` (prefiks, 9 cyfr, sufiks) —
  `app/code/Magento/SalesSequence/Model/Sequence.php`.
- OBSERWACJA: osobna tabela `sequence_{typ}_{store_id}` dla order/invoice/shipment/creditmemo/rma; konfiguracja
  w `sales_sequence_meta` i `sales_sequence_profile` (prefix, suffix, start_value, step); zmiana przez SQL.
  https://experienceleague.adobe.com/en/docs/commerce-operations/configuration-guide/multi-sites/change-increment-id
- OBSERWACJA: Adobe przyznaje, że numery mogą mieć luki (np. `auto_increment_increment=3` w klastrze).
  https://experienceleague.adobe.com/en/docs/experience-cloud-kcs/kbarticles/ka-30556 ; zgłoszenia „missing invoice
  numbers”: https://community.magento.com/t5/Magento-2-x-Admin-Configuration/missing-invoice-numbers-since-update-to-Magento-ver-2-3-2/td-p/141322
- HIPOTEZA: auto_increment nie cofa się przy rollbacku transakcji, więc mechanizm gwarantuje unikalność przy
  współbieżności, ale nie ciągłość numeracji. Dla polskiej faktury (ciągła numeracja w ramach serii) to za mało.

### 3.3 Moment wystawienia
- OBSERWACJA: faktura ręcznie z zamówienia; automatycznie przy płatności „Authorize and Capture” (część metod kartowych);
  opcja „Automatically Invoice All Items” przy stanie nowego zamówienia `Processing`; metody offline nie tworzą faktur
  automatycznie. Przy fakturze można od razu utworzyć wysyłkę („Create Shipment”).
  https://experienceleague.adobe.com/en/docs/commerce-admin/stores-sales/order-management/invoices
- OBSERWACJA: capture `online` (bramka płatności) / `offline` / `not_capture` — stałe w `Invoice.php`.
- Idempotencja: HIPOTEZA — chroni ją ilość „qty invoiced” per pozycja (nie da się zafakturować więcej niż zamówiono),
  nie klucz idempotencji.

### 3.4 Częściowe, korekty, zwroty, anulowanie
- OBSERWACJA: częściowa faktura przez „Qty to Invoice”; częściowe wysyłki fakturuje się osobno (strona invoices wyżej).
- OBSERWACJA: podatek częściowej faktury liczony proporcjonalnie do ilości
  (`$tax / $availableQty * $item->getQty()`), ostatnia faktura bierze resztę (pochłania zaokrąglenia); podatek od
  dostawy tylko na pierwszej fakturze z kosztem dostawy —
  `app/code/Magento/Sales/Model/Order/Invoice/Total/Tax.php`.
- OBSERWACJA: credit memo = pełny lub częściowy zwrot; online przez bramkę albo offline; „Adjustment Refund” i
  „Adjustment Fee”; przy „Authorize” najpierw trzeba wystawić fakturę.
  https://experienceleague.adobe.com/en/docs/commerce-admin/stores-sales/order-management/credit-memos/credit-memos
- Zwrot do magazynu w credit memo: nie zweryfikowano.

### 3.5 VAT, rabaty, dostawa, zaokrąglenia
- OBSERWACJA: „Tax Calculation Method Based On”: Unit Price / Row Total / Total; przy Unit Price podatek zaokrąglany
  per pozycja i sumowany, przy Total liczony bez zaokrąglania per pozycja. Ustawienie w Stores > Configuration > Sales >
  Tax (zakres Website). https://experienceleague.adobe.com/en/docs/commerce-admin/config/sales/tax ,
  https://commerce-docs.github.io/merchdocs-archive/user-guide/v2.3/configuration/sales/tax.html
- Klasa podatkowa dostawy i „apply discount before/after tax”: w tej samej konfiguracji (nie cytuję szczegółów).

### 3.6 PDF, e-mail, konto klienta
- OBSERWACJA: PDF przez legacy `\Zend_Pdf` (`new \Zend_Pdf()`, `\Zend_Pdf_Page`), generowany w pamięci na żądanie, bez
  zapisu — `app/code/Magento/Sales/Model/Order/Pdf/Invoice.php`.
- OBSERWACJA: e-mail „Email Copy of Invoice” przy tworzeniu; masowy „PDF Invoices” z siatki.
- OBSERWACJA: frontend ma kontrolery `Invoice.php`, `PrintInvoice.php`, `Creditmemo.php`, `PrintCreditmemo.php`
  w `app/code/Magento/Sales/Controller/Order/`.
- HIPOTEZA: skoro PDF jest renderowany na żądanie z danych faktury i aktualnego szablonu/konfiguracji sklepu, wygląd
  dokumentu może się zmienić po zmianie konfiguracji (np. adresu sprzedawcy) — ryzyko dla archiwum.

### 3.7 Panel
- OBSERWACJA: Sales > Invoices: siatka (numer, data, nr zamówienia, status, kwota, nabywca, e-mail), View, masowy PDF.

### 3.8 Integracje
- HIPOTEZA: REST/GraphQL API faktur i credit memo (`/V1/invoices`, `/V1/order/{id}/invoice`) oraz rozszerzenia
  marketplace; nie weryfikowałem szczegółów.

---

## 4. Shopware 6

### 4.1 B2B/B2C w kasie
- OBSERWACJA: VAT ID mogą podać tylko klienci firmowi; wybór konta prywatne/firmowe włącza się w ustawieniach
  logowania i rejestracji; od 6.3.5.0 VAT ID jest drukowany na fakturze.
  https://docs.shopware.com/en/shopware-6-en/tutorials-and-faq/customers-vat-id
- OBSERWACJA: renderer faktury ustawia `intraCommunityDelivery`, gdy kraj pozwala na dostawę WDT i VAT ID jest
  poprawny (`isValidVat`) — `src/Core/Checkout/Document/Renderer/InvoiceRenderer.php`, repo shopware/shopware.
- OBSERWACJA: walidacja w VIES i obowiązkowy VAT ID są w rozszerzeniach, nie w rdzeniu (lista wtyczek w Store).
  https://store.shopware.com/en/acris82076579589/b2b-vat-tax-free-when-entering-the-uid-number-with-validation.html
- OBSERWACJA: na fakturze można pokazać rozbieżny adres dostawy (opcja dokumentu).
  https://docs.shopware.com/en/shopware-6-en/settings/documents

### 4.2 Model danych, niezmienność, numeracja
- OBSERWACJA: jeden wiersz `document` = jedno zamówienie, jedna wersja zamówienia, jeden numer; każdy format ma
  własny `document_file` powiązany z media. Numer z number range `document_<technicalName>`, chyba że podany jawnie.
  https://developer.shopware.com/docs/concepts/commerce/checkout-concept/document/architecture.html
- OBSERWACJA: `DocumentGenerator` używa `orderVersionId` dokumentu (wersja zamówienia), sprawdza duplikat numeru
  dokumentu tego samego typu (`checkDocumentNumberAlreadyExits`) i zapisuje wynik jako media —
  `src/Core/Checkout/Document/Service/DocumentGenerator.php`.
- HIPOTEZA: wersja zamówienia (Shopware DAL versioning) pełni rolę snapshotu: dokument renderuje się z zamrożonej
  wersji, a nie z bieżącego zamówienia. Dokumentacja mówi wprost, że storno renderuje się na wersji zamówienia faktury
  („A cancellation invoice must invert exactly what the invoice billed”).
- OBSERWACJA: usuwanie dokumentów z zamówienia usunięto z rdzenia (~2021/2022).
  https://feedback.shopware.com/forums/942607-shopware-6-product-feedback-ideas/suggestions/47591234-missing-option-to-delete-documents
- OBSERWACJA (numeracja): typy number range m.in. order, invoice, credit note, delivery note, storno, customer;
  zakres per kanał sprzedaży z fallbackiem na Global; wzorzec z `{n}`, `{date}`, `{date_dmy}`; wartość startowa.
  https://docs.shopware.com/en/shopware-6-en/settings/Numberranges
- OBSERWACJA: generowanie numerów jest atomowe („guarantees that the sequence is consecutive and that no number is
  generated twice”); domyślnie w bazie, przy dużym ruchu Redis; migracja storage nieatomowa.
  https://developer.shopware.com/docs/guides/hosting/performance/number-ranges
- OBSERWACJA (kod): `IncrementSqlStorage::reserve()` robi jeden upsert `INSERT ... ON DUPLICATE KEY UPDATE last_value =
  @nr := IF(last_value+1 > :value, last_value+1, :value)` i czyta zmienną sesji; bez własnej transakcji —
  `src/Core/System/NumberRange/ValueGenerator/Pattern/IncrementStorage/IncrementSqlStorage.php`.
- HIPOTEZA: jeśli upsert wykona się w transakcji, która potem zostanie wycofana, licznik wraca razem z nią (luka nie
  powstaje), ale gdy wykona się poza transakcją dokumentu (albo w Redis), błąd po rezerwacji zostawia lukę. Deklaracja
  „consecutive” w dokumentacji nie obejmuje przypadku awarii.

### 4.3 Moment wystawienia
- OBSERWACJA: ręcznie w zamówieniu albo Flow Builder: akcja „generate document” na zdarzeniach np.
  `checkout.order.placed` albo `state_enter.order_transaction.state.paid`.
  https://developer.shopware.com/docs/resources/references/core-reference/flow-reference.html ,
  https://docs.shopware.com/en/shopware-6-en/tutorials-and-faq/flow-builder-example-flows
- OBSERWACJA: `InvoiceRenderer` pomija zamówienie z istniejącym dokumentem tylko przy `forceDocumentCreation=false`;
  domyślnie true, więc każde wywołanie tworzy nową fakturę (kod jak wyżej). Poradniki zalecają warunek „czy faktura
  już istnieje”; na forum błąd „Document number has already been allocated” przy automatycznym tworzeniu.
  https://qualimero.com/en/blog/shopware-invoices ,
  https://forum.shopware.com/t/automatische-dokumenten-erstellung-ueber-flow-builder-schlaegt-fehl-document-number-has-already-been-allocated/108708
- HIPOTEZA: idempotencja automatycznego wystawienia nie jest gwarantowana przez rdzeń, zależy od konfiguracji flow.

### 4.4 Częściowe, korekty, storno
- OBSERWACJA: `credit_note` bierze tylko pozycje typu `credit` (`LineItem::CREDIT_LINE_ITEM_TYPE`), wyklucza już
  uznane, wymaga istniejącej faktury („no invoice document exists”), kwoty ujemne —
  `src/Core/Checkout/Document/Renderer/CreditNoteRenderer.php`.
- OBSERWACJA: `storno` wymaga faktury (`referencedDocumentId`), odwraca ceny i podatki dzieląc przez -1, zapisuje
  `custom.stornoNumber` i `custom.invoiceNumber` — `src/Core/Checkout/Document/Renderer/StornoRenderer.php`.
- OBSERWACJA: faktury częściowe i częściowe storno w rozszerzeniach, nie w rdzeniu.
  https://store.shopware.com/en/iwv4282159896396m/create-documents-partial-invoices-credit-memos-and-partial-reversals.html
- OBSERWACJA (Pickware): przy zmianie pozycji (zwrot) należy wystawić credit note zamiast storno.
  https://help.pickware.com/en/articles/659301-wie-konfiguriere-ich-meine-stornorechnung

### 4.5 VAT, zaokrąglenia
- OBSERWACJA: metoda liczenia podatku per kanał sprzedaży: horyzontalna (podatek per pozycja) i wertykalna (suma netto
  per stawka, podatek od sumy); obie dopuszczalne, różnica rzędu 0,01.
  https://docs.shopware.com/en/shopware-6-en/tutorials-and-faq/Calculation-of-the-shopping-cart

### 4.6 PDF, e-mail, konto
- OBSERWACJA: Twig → HTML → PDF przez Dompdf; formaty `zugferd_xml` (EN 16931, profil XRechnung) i
  `zugferd_embedded_pdf` (PDF/A-3); dodatkowo wersja HTML dostępności zapisywana jako media (architektura v2 za flagą
  `DOCUMENT_GENERATION_REWORK`). Link architektury wyżej; ADR:
  https://developer.shopware.com/docs/resources/references/adr/2026-03-18-new-document-generation-architecture.html
- OBSERWACJA: dokument „static” (wgrany ręcznie plik) — `upload()` przyjmuje tylko dokument statyczny bez pliku
  (`DocumentGenerator.php`).
- OBSERWACJA: „display in customer account”: wysłane dokumenty danego typu widoczne w „Moje konto”, nie działa
  wstecz. https://docs.shopware.com/en/shopware-6-en/settings/documents
- OBSERWACJA: dane firmy sprzedawcy (numer podatkowy, urząd, bank) w konfiguracji dokumentów; szablon globalny
  i nadpisania per kanał (tamże).

### 4.7–4.8
- Panel: lista dokumentów w zamówieniu, tworzenie, wysyłka e-mail (HIPOTEZA szczegółów UI — strona pomocy zamówień
  zwraca 404). Integracje: Admin API, ZUGFeRD XML dla programów księgowych, Flow Builder/webhooki aplikacji (HIPOTEZA).

---

## 5. commercetools

- OBSERWACJA: brak natywnego wystawiania faktur. Tutorial ERP: „Keep invoices, credit notes, and overdue-payment
  collection records in the ERP as the system of record”; numer, data, status i kwota faktury w Custom Fields
  zamówienia; dokument renderowany w ERP, w commercetools tylko URL; „Do not treat commercetools as the archive”.
  https://docs.commercetools.com/tutorials/erp-integration
- OBSERWACJA: eksport zamówień przez Subscriptions; konsument „idempotent and tolerant of duplicate or out-of-order
  messages”, potwierdzenie dopiero po trwałym przetworzeniu; API Extensions synchroniczne, nieodpowiednie dla ERP
  (tamże). `OrderCreated` uruchamia subskrypcje; ponowienia z tym samym `orderNumber` chronią przed duplikatami.
  https://docs.commercetools.com/learning-implement-checkout/custom-checkout/order-creation.md
- OBSERWACJA: adres rozliczeniowy zamówienia z Custom Fields (miejsce na NIP).
  https://docs.commercetools.com/api/releases/2021-01-29-custom-fields-for-addresses
- OBSERWACJA (VAT/zaokrąglenia): `TaxCalculationMode` = `LineItemLevel` (domyślny, podatek po pomnożeniu przez ilość)
  albo `UnitPriceLevel` (podatek per jednostka); `taxRoundingMode` domyślnie HalfEven, konfigurowalny w
  CartsConfiguration (2025). https://docs.commercetools.com/api/releases/2017-11-15-release-tax-calculation-mode ,
  https://docs.commercetools.com/api/releases/2025-06-27-configurable-price-rounding-modes-for-carts ,
  https://docs.commercetools.com/learning-model-b2b-commerce/configure-b2b-pricing/net-and-gross-prices-and-tax
- OBSERWACJA: stawki podatku z kategorii podatkowych produktów i metod dostawy; koszyk nie liczy podatku bez adresu
  dostawy. https://docs.commercetools.com/api/carts-orders-overview
- OBSERWACJA: zwroty jako `ReturnInfo` na zamówieniu (stany płatności zwrotu Initial → Refunded/NotRefunded).
  https://docs.commercetools.com/api/projects/orders
- Pkt 3–7 (moment, PDF, panel): w ERP; nie dotyczy rdzenia.

---

## 6. IdoSell (PL)

- OBSERWACJA: typy dokumentów z panelu: faktury, pro forma, zaliczkowe, korygujące, potwierdzenia sprzedaży
  i zwrotu, paragony fiskalne; IdoSell nie przechowuje paragonów fiskalnych (druk przez IdoSell POS/Printer).
  https://pomoc.idosell.com/sprzedaz/dokumenty-sprzedazy-i-rozliczenia/dokumenty-sprzedazy
- OBSERWACJA: automatyczne wystawianie FV, potwierdzeń, paragonów; korekty automatycznie tylko przy automatyzacji
  modułu Zwroty; blokady: paragon dla wybranych statusów, paragon gdy klient żąda FV, zmiana statusu na „wysłane”
  bez dokumentu sprzedaży (tamże).
- OBSERWACJA: ręcznie z karty zamówienia albo masowo „Faktury VAT – wystaw brakujące”; przy masowym data wystawienia
  = moment generowania (tamże).
- OBSERWACJA: numer nadawany automatycznie po wystawieniu; przedrostek per sklep i kraj sprzedaży; nowy przedrostek
  = niezależna numeracja (tamże).
- OBSERWACJA: korekty w zwrocie/reklamacji (po zwrocie pieniędzy); korekta do zera + nowa faktura przy poprawie
  zamówienia; pro forma i potwierdzenia się nie koryguje (ponowne pobranie daje aktualne dane); brak noty
  korygującej; duplikatów nie ma (tamże).
- OBSERWACJA: faktura do klienta e-mailem jako link do pobrania (dowód odbioru z datą i godziną), także w panelu
  klienta; XML KSeF przy włączonej integracji (tamże).
- OBSERWACJA: faktura do paragonu oznaczana znacznikiem FP w JPK_VAT i XML KSeF, gdy paragon wystawiono przed fakturą.
  https://www.idosell.com/pl/blog/kategoria/zmiany-produktowe/prawo-i-compliance (wpis o FP) oraz strona dokumentów
  wyżej.
- OBSERWACJA (KSeF): integracja per sklep; wszystkie faktury i korekty trafiają do KSeF; pro forma, potwierdzenia,
  paragony i faktury uproszczone nie; wizualizacja dokumentu wysyłana klientowi dopiero po uzyskaniu numeru KSeF
  (changelog lipiec 2026). https://pomoc.idosell.com/sprzedaz/ksef/ksef-konfiguracja-integracji ,
  https://www.idosell.com/pl/blog/changelog-idosell-lipiec-2026
- OBSERWACJA: zmiana kolejności operacji przy wystawianiu FV przy zmianie statusu na „wysłane/wykonane” (marzec 2026).
  https://www.idosell.com/pl/blog/changelog-idosell-marzec-2026-1235328738
- Integracje: iFirma importuje zamówienia z IdoSell i wystawia faktury według reguł (po opłaceniu lub wysłaniu),
  odsyła je do sklepu. https://www.ifirma.pl/ecommerce/integracje/idosell/ ; faktury z zewnętrznego ERP można
  dołączyć jako PDF (EDI) — strona dokumentów wyżej.
- Nie zweryfikowano: pola NIP w kasie i walidacja VIES/GUS, zaokrąglenia.

---

## 7. Shoper (PL)

- OBSERWACJA: Shoper domyślnie wystawia tylko pro forma; FV przez integracje: wFirma, iFirma, Shoper Faktury i Magazyn.
  https://www.shoper.pl/learn/tag/nip (artykuł o NIP), https://www.shoper.pl/learn/artykul/jak-aktywowac-integracje-z-wfirma-faktury-vat
- OBSERWACJA (kasa): NIP jako „dodatkowe pole formularza” (rejestracja/zamówienie), w koszyku „NIP do paragonu”;
  aplikacja „Pobranie danych firmy po NIP” z CEIDG; Shoper zaleca wybór „kupuję jako osoba prywatna / jako firma”.
  https://www.shoper.pl/learn/artykul/aplikacja-pobranie-danych-firmy-po-nip
- OBSERWACJA (Faktury i Magazyn): „Wystawiaj automatycznie” = TAK + „Wystawiaj w momencie” = wybrany status
  zamówienia; automatyczna wysyłka do kontrahenta przy wystawieniu; znaczniki w uwagach (np. `[numer_zamowienia]`).
  https://www.shoper.pl/learn/artykul/fim-konfiguracja-integracji-faktury-vat
- OBSERWACJA: faktura może być dostępna w panelu klienta przy zamówieniu; admin pobiera fakturę z akcji zamówienia lub
  masowo; status „opłacone” przenosi się na fakturę.
  https://www.shoper.pl/learn/artykul/automatyzacja-fakturowania-w-sklepie-internetowym-jak-dziala-czy-warto
- OBSERWACJA (KSeF): Shoper Faktury i Magazyn łączy się z KSeF 2.0 tokenem albo certyfikatem; brak importu faktur
  zakupowych z KSeF. https://www.shoper.pl/learn/?p=58991
- OBSERWACJA: Fakturownia ma aplikację dla Shopera (dokumenty z zamówień) i obsługę KSeF z korektą do zera.
  https://fakturownia.pl/integracje , https://fakturownia.pl/apps/shoper
- HIPOTEZA: model Shopera = sklep jest źródłem danych, a numerację, korekty i KSeF prowadzi program fakturowy.

---

## 8. Duże sklepy w Polsce

### x-kom
- OBSERWACJA: zamówienia internetowe domyślnie z fakturą VAT (w salonie paragon, faktura na żądanie); wg starszej
  pomocy błędu w NIP nie da się poprawić; sklep poprawia drobne literówki (e-mail).
  https://www.x-kom.pl/centrum-pomocy , https://www.x-kom.pl/regulamin
- OBSERWACJA: od 2026-02-01 faktury przez KSeF; NIP trzeba podać przy zamówieniu (przypisanie w KSeF); możliwa
  rezygnacja z e-faktury na rzecz papierowej.
  https://www.x-kom.pl/poradniki/10266-jak-dziala-ksef-oprogramowanie-i-sprzet-do-obslugi-nowego-systemu-faktur.html

### Empik
- OBSERWACJA: bez NIP w zamówieniu = zakup prywatny; po złożeniu nie da się zmienić na fakturę firmową ani usunąć NIP;
  trzeba anulować i złożyć ponownie albo zwrócić. Dane do faktury edytowalne do statusu „skompletowane”. Faktura
  w załączniku e-maila z potwierdzeniem wysyłki z magazynu oraz w Historii zamówień; duplikat przez obsługę; drobne
  błędy → korekta, zmiana na inną firmę niemożliwa.
  https://www.empik.com/pomoc/zmiana-danych-na-fakturze , https://www.empik.com/pomoc/skladanie-zamowienia

### Decathlon.pl
- OBSERWACJA: faktura do każdego zamówienia internetowego, w koncie („Historia zakupów”), dostępna po zaksięgowaniu
  płatności i skompletowaniu zamówienia; sprzedaż dla osób z konta prywatnego rejestrowana na kasie fiskalnej, faktura
  z NIP wymaga konta firmowego; po złożeniu nie można zmienić nabywcy (zwrot i ponowny zakup); karta podarunkowa:
  nota księgowa, nie faktura. Wyniki wyszukiwania stron decathlon.pl (strony częściowo stare):
  https://www.decathlon.pl/lp/i/b2b , https://www.decathlon.pl/lp/i/metody-platnosci
- Uwaga: treść pochodzi ze streszczenia wyników wyszukiwania stron decathlon.pl, nie z pełnego odczytu strony.

### Allegro (marketplace)
- OBSERWACJA: zamówienie w API ma `invoice.required`, `invoice.address`, `invoice.address.company` z `ids`
  (`PL_NIP`, `CZ_ICO`, `CZ_DIC`, `OTHER`) i `vatPayerStatus` (`ACTIVE`, `NON_ACTIVE`, `NOT_APPLICABLE`); NIP dla
  Polski walidowany. https://developer.allegro.pl/news/zamowienia-rozszerzymy-dane-do-faktury-o-numery-fakturowe-i-dodamy-informacje-o-platniku-vat-Xx4rxrok4iz
- OBSERWACJA: sprzedawca dołącza fakturę: `POST /order/checkout-forms/{id}/invoices` (obiekt), `PUT .../invoices/{invoiceId}/file`
  (PDF), `GET .../invoices`; limit 5 faktur na zamówienie.
  https://developer.allegro.pl/news/dodaj-fakture-do-zamowienia-eK8YVjGBAcm
- OBSERWACJA (forum, moderator): kupujący zaznacza „chcę fakturę” i dane firmy; bez NIP w zamówieniu sprzedawca nie
  wystawi później faktury z NIP. https://spolecznosc.allegro.pl/t5/dyskusje-kupuj%C4%85cych/nip-przy-zakupie-na-firm%C4%99/td-p/39265 ,
  https://www.ifirma.pl/blog/najczestsze-pytania-o-faktury-na-allegro-faq-dla-sprzedawcow/

### Media Expert
- Nie zweryfikowano przebiegu w kasie ani miejsca pobrania faktury; pomoc ma sekcję „Paragon i faktura”, a prośbę
  o fakturę na inne dane składa się formularzem. https://www.mediaexpert.pl/s,pomoc

### Kontekst prawny PL (skrót, do osobnej weryfikacji przed specyfikacją)
- OBSERWACJA: KSeF 2.0 udostępniony 2026-02-01 (obowiązek dla największych), 2026-04-01 dla pozostałych (wyjątek dla
  sprzedaży ≤ 10 tys. zł/mies.), 2027-01-01 dla wszystkich. https://ksef.podatki.gov.pl/etapy-wdrozenia-ksef
- OBSERWACJA: do 31.12.2026 można wystawiać faktury z kas rejestrujących (paragon z NIP do 450 zł jako faktura
  uproszczona) bez KSeF (IdoSell, strona KSeF wyżej).
- OBSERWACJA: fakturę do paragonu dla podatnika wystawia się tylko, gdy paragon ma NIP (art. 106b ust. 5, sankcja
  100% VAT z ust. 6); konsument może żądać faktury w 3 miesiące od końca miesiąca dostawy/zapłaty (art. 106b ust. 3).
  https://pro.rp.pl/podatki-ksiegowosc-i-rachunkowosc/art681451-faktura-wystawiona-do-paragonu-watpliwosci ,
  https://ksiegowosc.infor.pl/podatki/vat/faktura/746238,Termin-wystawienia-faktury-VAT-do-paragonu.html
- HIPOTEZA: to tłumaczy, czemu sklepy PL wymagają NIP w kasie i odmawiają zmiany na fakturę firmową po zamówieniu.

---

## 9. Wzorce wspólne (HIPOTEZY na podstawie obserwacji wyżej)

1. Faktura jest osobnym dokumentem ze snapshotem, nie widokiem zamówienia: Magento ma własne pozycje i sumy faktury,
   Shopware renderuje z zamrożonej wersji zamówienia i zapisuje plik, Sufio podkreśla, że order printer renderuje
   bieżące dane. Po wystawieniu dokument się nie zmienia; zmiany idą przez korektę (credit memo / credit note /
   storno / korekta do zera + nowa faktura).
2. Numeracja: osobny licznik per typ dokumentu i per sklep/kanał (Magento `sequence_invoice_{store}`, Shopware number
   range per kanał, IdoSell przedrostek per sklep i kraj). Mechanizmy globalnych platform (auto_increment, Redis)
   gwarantują unikalność, nie zawsze ciągłość.
3. Moment wystawienia konfigurowalny: przy złożeniu (Shopify VAT invoices), przy płatności/capture (Magento,
   Shopware flow „paid”), przy statusie wysyłki (Shoper, IdoSell, Empik, Decathlon: po skompletowaniu). Platformy
   nie gwarantują idempotencji automatu w rdzeniu (Shopware), chronią się ilościami zafakturowanymi (Magento).
4. Korekta zawsze wskazuje fakturę bazową (Shopware `referencedDocumentId`, Magento credit memo wymaga faktury).
5. Dane nabywcy: typ klienta (prywatny/firma), NIP/VAT ID w adresie rozliczeniowym albo na koncie firmowym; sklepy
   PL nie pozwalają dodać NIP po zamówieniu.
6. PDF: albo na żądanie (Magento), albo generowany raz i przechowywany (Shopware, IdoSell z KSeF). Klient pobiera
   z konta i/lub dostaje e-mailem (załącznik albo link).
7. Ciężkie fakturowanie (KSeF, księgowość) często poza sklepem: commercetools → ERP, Shoper → wFirma/Fakturownia,
   Allegro → sprzedawca wgrywa PDF.

## 10. Wnioski dla małego sklepu demo (HIPOTEZY/rekomendacje do decyzji właściciela)

- Agregat `Invoice` niezależny od `Order`: snapshot sprzedawcy, nabywcy (typ, nazwa, NIP, adres rozliczeniowy),
  pozycji (nazwa, ilość, cena, stawka VAT, netto/VAT/brutto), dostawy jako pozycji z własną stawką; niezmienny po
  wystawieniu. Korekta jako osobny dokument z odniesieniem do faktury (różnicowa albo do zera).
- Numeracja ciągła per typ i rok (np. `FV/2026/000123`) z licznika w PostgreSQL aktualizowanego w tej samej transakcji
  co zapis faktury (`UPDATE ... RETURNING` na wierszu licznika, blokada wiersza) — bez `SEQUENCE` i auto_increment,
  które zostawiają luki po rollbacku. Koszt: serializacja wystawiania faktur, akceptowalna przy skali faktur
  (zweryfikować z wymaganiami skali w `docs/vision.md`).
- Moment: automatycznie po potwierdzonej płatności (albo przy wysyłce — decyzja produktowa), idempotentnie: unikalność
  „jedna faktura podstawowa na zamówienie” w bazie, handler zdarzenia odporny na powtórzenia.
- B2B w kasie: przełącznik osoba prywatna/firma, NIP walidowany sumą kontrolną; bez dodawania NIP po zamówieniu
  (zgodne z art. 106b ust. 5 i praktyką Empik/Decathlon/x-kom). VIES/GUS i KSeF poza zakresem demo albo jako
  osobny etap.
- Zaokrąglenia: zdecydować metodę (per pozycja vs od sumy per stawka) jawnie; podatek z cen brutto (B2C).
  Platformy pokazują, że różnice 0,01 zł są realne.
- PDF generowany raz przy wystawieniu i przechowywany (Garage), pobierany z konta klienta przez API; e-mail z linkiem.
- Panel: lista z wyszukiwaniem (numer, NIP, nabywca, data), pobranie PDF, ponowna wysyłka, korekta.
- Integracja: zdarzenie domenowe `InvoiceIssued` przez outbox (jak commercetools Subscriptions: konsument idempotentny).

## 11. Lista źródeł

Shopify
- https://help.shopify.com/manual/checkout-settings/checkout-form-options
- https://changelog.shopify.com/posts/vat-number-validation-available-in-checkout
- https://help.shopify.com/hr/manual/taxes/shopify-tax/vat-validate
- https://help.shopify.com/en/manual/taxes/shopify-tax/vat-invoices
- https://help.shopify.com/en/manual/taxes/shopify-tax/shopify-tax-eu
- https://help.shopify.com/en/manual/fulfillment/managing-orders/printing-orders
- https://help.shopify.com/en/manual/fulfillment/managing-orders/printing-orders/order-printer
- https://help.shopify.com/en/manual/b2b/companies
- https://shopify.dev/docs/api/liquid/objects/company_location
- https://apps.shopify.com/sufio
- https://sufio.com/alternative/shopify-order-printer/

Magento / Adobe Commerce
- https://github.com/magento/magento2/blob/2.4-develop/app/code/Magento/SalesSequence/Model/Sequence.php
- https://github.com/magento/magento2/blob/2.4-develop/app/code/Magento/Sales/Model/ResourceModel/EntityAbstract.php
- https://github.com/magento/magento2/blob/2.4-develop/app/code/Magento/Sales/Model/Order/Invoice.php
- https://github.com/magento/magento2/blob/2.4-develop/app/code/Magento/Sales/Model/Order/Invoice/Total/Tax.php
- https://github.com/magento/magento2/blob/2.4-develop/app/code/Magento/Sales/Model/Order/Pdf/Invoice.php
- https://github.com/magento/magento2/tree/2.4-develop/app/code/Magento/Sales/Controller/Order
- https://experienceleague.adobe.com/en/docs/commerce-admin/stores-sales/order-management/invoices
- https://experienceleague.adobe.com/en/docs/commerce-admin/stores-sales/order-management/credit-memos/credit-memos
- https://experienceleague.adobe.com/en/docs/commerce-operations/configuration-guide/multi-sites/change-increment-id
- https://experienceleague.adobe.com/en/docs/experience-cloud-kcs/kbarticles/ka-30556
- https://experienceleague.adobe.com/en/docs/commerce-admin/config/sales/tax
- https://commerce-docs.github.io/merchdocs-archive/user-guide/v2.3/configuration/sales/tax.html
- https://experienceleague.adobe.com/en/docs/commerce-admin/stores-sales/site-store/taxes/vat
- https://commerce-docs.github.io/merchdocs-archive/user-guide/v2.3/tax/vat-validation-configure.html
- https://experienceleague.adobe.com/en/docs/commerce-admin/b2b/companies/account-company-create
- https://community.magento.com/t5/Magento-2-x-Admin-Configuration/missing-invoice-numbers-since-update-to-Magento-ver-2-3-2/td-p/141322

Shopware 6
- https://github.com/shopware/shopware/tree/trunk/src/Core/Checkout/Document
- https://github.com/shopware/shopware/blob/trunk/src/Core/Checkout/Document/Service/DocumentGenerator.php
- https://github.com/shopware/shopware/blob/trunk/src/Core/Checkout/Document/Renderer/InvoiceRenderer.php
- https://github.com/shopware/shopware/blob/trunk/src/Core/Checkout/Document/Renderer/CreditNoteRenderer.php
- https://github.com/shopware/shopware/blob/trunk/src/Core/Checkout/Document/Renderer/StornoRenderer.php
- https://github.com/shopware/shopware/blob/trunk/src/Core/System/NumberRange/ValueGenerator/Pattern/IncrementStorage/IncrementSqlStorage.php
- https://developer.shopware.com/docs/concepts/commerce/checkout-concept/document/architecture.html
- https://developer.shopware.com/docs/resources/references/adr/2026-03-18-new-document-generation-architecture.html
- https://developer.shopware.com/docs/guides/hosting/performance/number-ranges
- https://developer.shopware.com/docs/resources/references/core-reference/flow-reference.html
- https://docs.shopware.com/en/shopware-6-en/settings/Numberranges
- https://docs.shopware.com/en/shopware-6-en/settings/documents
- https://docs.shopware.com/en/shopware-6-en/tutorials-and-faq/customers-vat-id
- https://docs.shopware.com/en/shopware-6-en/tutorials-and-faq/Calculation-of-the-shopping-cart
- https://docs.shopware.com/en/shopware-6-en/tutorials-and-faq/flow-builder-example-flows
- https://feedback.shopware.com/forums/942607-shopware-6-product-feedback-ideas/suggestions/47591234-missing-option-to-delete-documents
- https://forum.shopware.com/t/automatische-dokumenten-erstellung-ueber-flow-builder-schlaegt-fehl-document-number-has-already-been-allocated/108708
- https://help.pickware.com/en/articles/659301-wie-konfiguriere-ich-meine-stornorechnung
- https://store.shopware.com/en/iwv4282159896396m/create-documents-partial-invoices-credit-memos-and-partial-reversals.html

commercetools
- https://docs.commercetools.com/tutorials/erp-integration
- https://docs.commercetools.com/learning-implement-checkout/custom-checkout/order-creation.md
- https://docs.commercetools.com/api/projects/orders
- https://docs.commercetools.com/api/carts-orders-overview
- https://docs.commercetools.com/api/releases/2017-11-15-release-tax-calculation-mode
- https://docs.commercetools.com/api/releases/2025-06-27-configurable-price-rounding-modes-for-carts
- https://docs.commercetools.com/learning-model-b2b-commerce/configure-b2b-pricing/net-and-gross-prices-and-tax
- https://docs.commercetools.com/api/releases/2021-01-29-custom-fields-for-addresses

IdoSell
- https://pomoc.idosell.com/sprzedaz/dokumenty-sprzedazy-i-rozliczenia/dokumenty-sprzedazy
- https://pomoc.idosell.com/sprzedaz/ksef/ksef-konfiguracja-integracji
- https://www.idosell.com/pl/blog/changelog-idosell-lipiec-2026
- https://www.idosell.com/pl/blog/changelog-idosell-marzec-2026-1235328738
- https://www.idosell.com/pl/blog/kategoria/zmiany-produktowe/prawo-i-compliance
- https://www.ifirma.pl/ecommerce/integracje/idosell/

Shoper
- https://www.shoper.pl/learn/artykul/fim-konfiguracja-integracji-faktury-vat
- https://www.shoper.pl/learn/artykul/automatyzacja-fakturowania-w-sklepie-internetowym-jak-dziala-czy-warto
- https://www.shoper.pl/learn/artykul/jak-aktywowac-integracje-z-wfirma-faktury-vat
- https://www.shoper.pl/learn/artykul/aplikacja-pobranie-danych-firmy-po-nip
- https://www.shoper.pl/learn/tag/nip
- https://www.shoper.pl/learn/?p=58991
- https://fakturownia.pl/integracje
- https://fakturownia.pl/apps/shoper

Sklepy PL i prawo
- https://www.x-kom.pl/centrum-pomocy
- https://www.x-kom.pl/regulamin
- https://www.x-kom.pl/poradniki/10266-jak-dziala-ksef-oprogramowanie-i-sprzet-do-obslugi-nowego-systemu-faktur.html
- https://www.empik.com/pomoc/zmiana-danych-na-fakturze
- https://www.empik.com/pomoc/skladanie-zamowienia
- https://www.decathlon.pl/lp/i/b2b
- https://www.decathlon.pl/lp/i/metody-platnosci
- https://www.mediaexpert.pl/s,pomoc
- https://developer.allegro.pl/news/zamowienia-rozszerzymy-dane-do-faktury-o-numery-fakturowe-i-dodamy-informacje-o-platniku-vat-Xx4rxrok4iz
- https://developer.allegro.pl/news/dodaj-fakture-do-zamowienia-eK8YVjGBAcm
- https://spolecznosc.allegro.pl/t5/dyskusje-kupuj%C4%85cych/nip-przy-zakupie-na-firm%C4%99/td-p/39265
- https://www.ifirma.pl/blog/najczestsze-pytania-o-faktury-na-allegro-faq-dla-sprzedawcow/
- https://ksef.podatki.gov.pl/etapy-wdrozenia-ksef
- https://pro.rp.pl/podatki-ksiegowosc-i-rachunkowosc/art681451-faktura-wystawiona-do-paragonu-watpliwosci
- https://ksiegowosc.infor.pl/podatki/vat/faktura/746238,Termin-wystawienia-faktury-VAT-do-paragonu.html
