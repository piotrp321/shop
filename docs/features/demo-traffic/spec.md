# DEMO-TRAFFIC: symulator ruchu sklepu demo

Dane demo powstają raz, generatorem (`docs/features/demo-data/spec.md`), z historią 3 lat przed chwilą odniesienia.
Bez symulatora sklep po niej stoi: raport sprzedaży „ostatnie 30 dni” pokazuje −100% wobec poprzedniego okresu,
a zamówienia, zgłoszenia i zwroty pieniędzy z chwili odniesienia czekają bez końca. Symulator prowadzi sklep dalej jak
prawdziwy: składa zamówienia klientów i gości, płaci za nie, a w imieniu pracowników wysyła, dostarcza, rozpatruje
zgłoszenia, rozlicza zwroty pieniędzy, przyjmuje zwroty i dostawy na stan i moderuje opinie. Każdą czynność wykonuje
komendą aplikacji na szynie, tak jak sklep i panel, więc stany, faktury, e-maile, modele odczytu, indeks wyszukiwarki,
cache stron i dziennik zmian zmieniają się tą samą ścieżką co przy ludziach.

Zakres: `apps/api/src/DemoTraffic`, port `DemoOrderFlag` (Ordering), blokada poczty
(`Shared/Infrastructure/Mail`), `apps/api/deptrac.yaml`, `infra/k8s` (CronJob `demo-traffic`, `MAIL_DROP_RESERVED_DOMAINS`),
generator (`DiscountCodePlan`, `OrderGenerator`), `docs/features/demo-data/spec.md`, `docs/features/privacy/spec.md`.

## Decyzje właściciela (2026-12-18)

- **D1. Ruch przez prawdziwe komendy (opcja B), nie dogenerowanie COPY (opcja A).** Mniej kodu i żadnej kopii logiki
  domeny; skutki uboczne idą prawdziwą ścieżką. Koszt: przerwa w działaniu symulatora zostawia lukę w danych, jak
  awaria prawdziwego sklepu.
- **D2. Nowy moduł `DemoTraffic`** w `apps/api/src`, płaski jak `PaymentSimulator`, z dostępem do komend wielu
  modułów (nowa granica w Deptracu).
- **D3. Zamówienia i zgłoszenia symulatora mają `demo = true`.** Bez tego retencja 30 dni (`docs/features/privacy/spec.md`)
  anonimizowałaby je jak dane prawdziwych osób.
- **D4. Żaden e-mail nie idzie na zastrzeżone domeny** `example.com`, `example.net`, `example.org` (RFC 2606,
  z poddomenami). Kontakty generatora i symulatora mają takie adresy; bez blokady potwierdzenia i statusy zamówień szłyby
  przez Brevo.
- **D5. Chwila odniesienia przy najbliższym generowaniu na serwerze to dzień generowania** (zmiana
  `demoData.anchor` w `infra/k8s/environments/prod/values.yaml` w PR przed generowaniem; generowanie wymaga osobnej
  zgody z profilem; ta sama wartość daje chwilę odniesienia tempa w CronJobie, W1). Do tego czasu symulator na serwerze nie ma ruchu do naśladowania (W1) i dokańcza tylko to, co ma
  termin.

## Wymagania

- **W1. Rytm.** `bin/console demo-traffic:run --window=300 --anchor=<demoData.anchor>` co 5 minut (CronJob) składa
  tyle zamówień, ile wylosuje rozkład Poissona ze średnią równą liczbie zamówień generatora w tym samym 5-minutowym
  oknie tygodnia w czterech ostatnich pełnych tygodniach przed chwilą odniesienia, w której kończy się wygenerowana
  historia (średnia z czterech; tygodnie liczone wstecz od teraz, od pierwszego, który kończy się przed chwilą
  odniesienia). Zamówienie symulatora ma klucz idempotencji z prefiksem `demo-traffic:`, więc zamówienie generatora to
  zamówienie demo bez tego prefiksu (identyfikatory obu to UUID v7). Chwilę odniesienia CronJob dostaje z chartu
  (`demoData.anchor`, wymagane przy `demoTraffic.enabled`), bo odczyt ostatniego zamówienia generatora z bazy szedłby
  przez wszystkie zamówienia symulatora od generowania; bez `--anchor` przebieg nie losuje zamówień, wykonuje tylko
  kroki. Rytm dnia i tygodnia oraz skala profilu
  (`small`, `medium`, `server`) przechodzą z danych; ruch trwa na poziomie ostatnich tygodni generatora (bez wzrostu
  i sezonu kolejnych miesięcy). Zamówienia symulatora i prawdziwych odwiedzających się nie liczą: tempo z własnego
  wyniku traciłoby na stałe każde odrzucone zamówienie i pominięty przebieg i wygasało. Pominięty przebieg nie jest nadrabiany: jego okno ruchu przepada
  (bez stanu w bazie). Limit `--max-orders` (200) i `--max-steps` (500 każdego rodzaju) chroni przed seryjnym
  nadrabianiem; `--orders=N` wymusza liczbę zamówień przy sprawdzeniu ręcznym.
- **W2. Zamówienie.** Około 60% składa klient, 40% gość; kupujący to powracający klient albo gość wcześniejszego
  zamówienia demo z ostatnich 2 lat historii (losowa chwila, pierwsze zamówienie po niej): jego kontakt, adres, metoda dostawy
  i dane do faktury. Tylko zamówienie z adresem e-mail domen zastrzeżonych (D4) i niezmienione w panelu (bez wpisu
  w `ordering_order_details_change`): dane wpisane przez kogoś do zamówienia demo mogą być prawdziwe, więc ich nie
  kopiuje ani na nie nie pisze. Klient tylko wygenerowany (UUID v5) i tylko z pustym koszykiem: koszyka, w którym ktoś coś zostawił,
  symulator nie przejmuje. 1–4 linie (udziały 60/25/10/5) po 1–3 sztuki (80/15/5); 80% wariantów z linii zamówień
  ostatnich 30 dni historii (popularne sprzedają się częściej), 20% z całego katalogu. Historia kończy się w chwili
  odniesienia (bez `--anchor`: teraz), także przy wyborze tekstów (W4, W6): między nią a pierwszym zamówieniem symulatora
  mogą być tygodnie bez zamówień i każda wylosowana w nich chwila wskazywałaby to samo zamówienie.
  Około 10% z kodem rabatowym ważnym teraz;
  kod, którego koszyk nie przyjmuje, kupujący pomija. Metoda dostawy z wcześniejszego zamówienia, gdy koszyk ją
  oferuje, inaczej losowa z dostępnych (kurier tylko z adresem); punkt odbioru losowy, a zamówienie do punktu bez danych
  do faktury dostaje dane osoby prywatnej z adresu kupującego. Ścieżka: koszyk (`CreateGuestCart`, `AddCartItem`),
  odczyt koszyka (`GetCart`) z kodem, `PlaceOrder` z sumą i liniami z tego odczytu i losowym kluczem idempotencji,
  `demo = true` (D3), `StartPayment` (przelew albo karta po połowie). Koszyk, zamówienie i flaga idą w jednej
  transakcji: odmowa nie zostawia towaru w koszyku klienta, a przerwany przebieg nie zostawia zamówienia bez flagi. Każdy kupujący ma własny adres klienta
  (`demo-traffic:<e-mail>`), więc limit niezapłaconych zamówień liczy go osobno.
- **W3. Płatność.** Klient płaci na stronie symulatora płatności (`DecideTransaction`) od 1 do 25 minut po starcie
  płatności (termin płatności to 30 minut). Około 4% nie płaci: zamówienie wygasa prawdziwą ścieżką
  (`ExpireUnpaidOrder`, `ordering:expire-overdue`). W każdej chwili część zamówień czeka na płatność. Płatności po
  terminie symulator nie robi: transakcja symulatora wygasa razem z terminem.
- **W4. Obsługa.** Czy i kiedy krok nastąpi, wynika ze skrótu identyfikatora i celu kroku (bez stanu w bazie, każdy
  przebieg widzi tę samą decyzję); krok wykonuje pierwszy przebieg po terminie, komendą panelu albo sklepu, z wersją
  z odczytu, jako wygenerowany pracownik (UUID v5), który obsługiwał ostatnie zamówienia demo; prawdziwe konto, które
  zmieniło zamówienie demo w panelu, nigdy. Żaden krok nie dotyczy zamówienia demo z adresem spoza domen zastrzeżonych
  (D4) albo zmienionego w panelu (wpis w `ordering_order_details_change`): jego dane mogą być prawdziwe, a e-maile
  o krokach idą asynchronicznie na adres zamówienia z chwili wysyłki. Zmiana w panelu po kroku, a przed wysyłką jego
  e-maila (sekundy kolejki) kieruje ten e-mail na nowy adres jak w prawdziwym sklepie; poczty prawdziwych klientów
  blokada nie dotyczy:
  - wysyłka 2 godziny–3 dni po opłaceniu, z planem kompletacji panelu (`GetPickingPlan`) i numerem przesyłki; około 2%
    opłaconych anuluje pracownik zamiast wysyłki, z notatką anulowania (domena jej wymaga); dostarczenie 1–4 dni po wysyłce;
  - około 10% dostarczonych zamówień dostaje zgłoszenie klienta 1–14 dni po dostarczeniu (tylko dostawy z ostatnich
    13 dni, bo odstąpienie trwa 14 dni): 85% odstąpień, 15% reklamacji, 30% na jedną sztukę pierwszej linii, reszta na
    całe zamówienie; powód z listy powodów rodzaju, opis z wcześniejszego zgłoszenia demo z tym powodem (reklamacja
    bez wzorca dostaje stały opis powodu, bo opis jest wymagany); zgłoszenie dostaje `demo = true` w tej samej
    transakcji;
  - decyzja od godziny do 4 dni po zgłoszeniu: odrzucone 40% reklamacji i 5% odstąpień (powód z wcześniejszego
    odrzucenia demo tego rodzaju, a gdy dane go nie mają, stały powód rodzaju), reszta przyjęta; decyzje obejmują
    zgłoszenia z ostatnich 60 dni;
  - rozliczenie zwrotu pieniędzy od godziny do 10 dni po przyjęciu; przyjęcie odstąpienia na stan pierwszego magazynu
    od 2 godzin do 4 dni po przyjęciu (95%);
  - zwrot po anulowaniu przez pracownika i płatność do zwrotu rozliczone od godziny do 10 dni później.
  Te same reguły dokańczają zamówienia wygenerowane z ostatnich tygodni (opłacone, wysłane, otwarte zgłoszenia,
  nierozliczone zwroty), więc w pierwszym przebiegu po generowaniu zaległe kroki wykonują się naraz.
- **W5. Magazyn.** Wariant, który kupujący wybrał w przebiegu (także gdy zamówienie zostało odrzucone), ze stanem do
  sprzedaży najwyżej 2 sztuk, także zerowym, dostaje dostawę 20–60 sztuk
  do pierwszego magazynu (`ReceiveStock` pracownika, klucz przyjęcia `demo-traffic:<wariant>:<godzina>`, więc
  najwyżej jedna na godzinę), żeby popularne produkty nie znikały ze sklepu.
- **W6. Opinie.** Około 20% par klient–produkt z dostarczonych zamówień wygenerowanych klientów dostaje opinię 1–21 dni
  po dostarczeniu (`WriteReview`, oceny 5–1 w udziałach generatora, autor „Imię N.”, treść z wcześniejszej opinii demo
  z tą oceną), moderowaną od 10 minut do 2 dni później (`ModerateReview`, 96% zatwierdzonych). Moderuje tylko opinie
  wygenerowanych klientów.
- **W7. Bezpieczeństwo działania.** Jeden przebieg naraz (`concurrencyPolicy: Forbid` i blokada doradcza sesji;
  drugi przebieg kończy się bez działania). Każda czynność osobno: odmowa reguły sklepu (konflikt wersji, brak stanu,
  zmieniona suma, zajęty koszyk) to wynik `refused` (podsumowanie przebiegu
  podaje liczbę odmów według powodu), inny błąd `failed` z logiem błędu (Sentry); żadna nie przerywa
  pozostałych, a menedżer encji jest czyszczony po każdej (zamknięty przez błąd bazy jest wymieniany). Ponowienie
  przebiegu nie dubluje czynności: odczyt terminu sprawdza status, a zgłoszenie ma klucz idempotencji z identyfikatora
  zamówienia; flagę dostaje tylko zgłoszenie złożone przez symulator, nigdy inne zgłoszenie tego zamówienia. Symulator
  czyta i zmienia wyłącznie dane z `demo = true` (zamówienia, zgłoszenia) i opinie wygenerowanych
  klientów; danych prawdziwych odwiedzających nie dotyka.
- **W8. Wyłącznik.** CronJob `demo-traffic` istnieje tylko z `demoTraffic.enabled` (profil `prod`); compose nie ma
  odpowiednika (jak `order-expiry`), lokalnie przebieg uruchamia się ręcznie:
  `docker compose exec api bin/console demo-traffic:run --orders=20`. Przebieg z choć jedną czynnością `failed` kończy
  się kodem błędu (każdy błąd jest już w logu), więc nieudany Job zgłasza alert `CronJobFailed`; odmowy reguł sklepu
  (`refused`) są wynikiem ruchu i Joba nie psują.
  Na czas okna pomiarowego `make -C infra/k8s demo-traffic ON=0` zawiesza CronJob i czeka na koniec trwającego Joba,
  a `ON=1` go wznawia. Wdrożenie zachowuje to ustawienie: Argo CD ignoruje `/spec/suspend`.
  `make -C infra/k8s measure` odmawia startu, dopóki symulator nie jest zawieszony, a `make -C infra/k8s status`
  pokazuje zawieszenie pozostawione po oknie.
- **W9. Poczta (D4).** `ReservedDomainRecipients` (słuchacz `MessageEvent` Mailera) usuwa z koperty adresy domen
  zastrzeżonych i ich poddomen, a wiadomość bez odbiorcy odrzuca. Działa tylko z `MAIL_DROP_RESERVED_DOMAINS=1`, które
  chart ustawia razem z Brevo (`orderMail: brevo`); Mailpit lokalnie i w testach E2E dostaje wszystko.
- **W10. Generowanie i seed.** Symulator nie zmienia danych w czasie generowania ani seeda: `bin/generate-demo`
  i `bin/seed-demo` (bez `--generator`, z nim blokadę trzyma `bin/generate-demo`) przed pierwszą zmianą danych
  uruchamiają w tle `demo-traffic:hold` (wspólny `bin/demo-traffic-hold.sh`), która czeka na koniec trwającego
  przebiegu, bierze jego blokadę doradczą i trzyma ją, póki odpowiada jej połączenie (każdy przebieg w tym czasie
  kończy się bez działania). Skrypt sprawdza przed i po każdym kroku (`bin/generate-demo` także co 0,2 s w czasie
  części i przy krokach w tle; `bin/seed-demo --generator` między seedami, z numerem procesu blokady
  `bin/generate-demo` w `DEMO_TRAFFIC_HOLD_PID`), że proces blokady działa; gdy się skończył, blokady już nie ma i skrypt kończy się
  błędem. Blokadę zwalnia na końcu, po zatrzymaniu własnych procesów (części i kroków w tle).

## Odczyty i skala

Każdy odczyt terminów idzie indeksem statusu i czasu złożenia (`ordering_order_status_placed_at_id_idx`,
`ordering_return_request_status_submitted_idx`, `payment_payment_refund_pending_idx`,
`review_product_review_status_submitted_idx`) i jest ograniczony do ostatnich 1–60 dni, więc nie rośnie z historią,
tylko z dziennym ruchem. Wybór kupującego, wariantu i tekstów to losowa chwila i pierwszy wiersz po niej po indeksie
czasu. Tempo (W1) to cztery zliczenia 5-minutowych okien po `ordering_order_placed_at_id_idx` (filtr flagi i klucza na
wierszach okna). Warunek „niezmienione” (W4) to adres zamówienia i `NOT EXISTS` po `ordering_order_details_change_order_id_idx`
na wierszach już wybranych indeksem statusu.

Pomiar (2026-12-18, lokalny PostgreSQL, 900 tys. dostarczonych zamówień demo z 60 dni, czyli 15 tys. dziennie, więcej
niż profil `server`; odczyt całego okna bez limitu): zgłoszenia 0,4 s, opinie 1,9 s (para klient–produkt z dostaw
22 dni, sortowanie `DISTINCT ON`), każdy inny odczyt poniżej 5 ms. Przebieg co 5 minut kosztuje więc około 2 s jednego
rdzenia bazy.
