# „Powiadom mnie o dostępności”: na co uważać (bezpieczeństwo i nadużycia)

Niczego nie uruchamiałem i nie zmieniałem plików. Przeczytałem `apps/api/config/packages/security.yaml`,
`rate_limiter.yaml`, `Shared/Infrastructure/Http/ClientIp.php`, `apps/store/src/checkout/client-ip.ts`,
`apps/store/src/cart/bff.ts` i walidację e-maila zamówienia gościa (`PlaceGuestOrderRequest`, `MailerAcceptsEmail`).
Ta funkcja otwiera nową trasę publiczną i dokłada dane osobowe. Według `CLAUDE.md` potrzebuje specyfikacji w
`docs/features/<funkcja>/` i decyzji właściciela, zanim powstanie kod (lista decyzji na końcu).

## 1. Trasa w API i firewall

- Trasa musi być pod `/api/v1`. Ścieżka poza nim, jak `/health` czy `/payment-simulator/*`, nie ma firewalla.
- W `access_control` dopisz jawny wpis `PUBLIC_ACCESS` z wyrażeniem zakotwiczonym i `methods: [POST]`. Użyj `\z`, nie
  `$`, bo `$` pasuje też przed końcowym znakiem nowej linii. Przykład:
  `^/api/v1/product-variants/[^/]+/availability-subscriptions\z`. Ścieżka jest przykładowa.
- Wpis musi stać przed regułą ogólną `^/api/v1(/|$)` (`ROLE_CUSTOMER`). Inaczej ta reguła go przykryje.
- Wpis bez `methods:` otworzyłby pod tą ścieżką wszystkie metody. Jeśli później dojdzie odczyt albo wypisanie się
  (`GET`, `DELETE`), każde dostaje własną, świadomą regułę.
- Nie wrzucaj tej trasy do istniejącego wzorca typu `^/api/v1/products/[^/]+$`. On jest tylko na `GET, HEAD`.
- Nie dawaj zalogowanemu klientowi tej samej trasy z e-mailem z treści. Klient ma tożsamość wyłącznie z
  `#[CurrentUser]`. Wersja dla klienta, z e-mailem z konta, to osobna decyzja.

## 2. BFF sklepu

- Route handler zapisu woła `refuseForeignWrite(request, storeUrl, true)` z `apps/store/src/cart/bff.ts` (CSRF).
  Nie sprawdzaj `Origin` po swojemu.
- Treść czytaj przez `readJsonObject`. Limit to 16 KiB (`MAX_JSON_BODY_BYTES`), a w API Caddy ma 1 MiB. Wyższego
  limitu ta funkcja nie potrzebuje.
- Do API przekazuj tylko pola kontraktu, przez `pickFields` i własną listę pól, np. `["email"]` oraz ewentualną zgodę.
  Id wariantu bierz z trasy. Nie przekazuj całej treści przeglądarki (mass assignment).
- Klienta API owiń w `forwardingClientIp` (`apps/store/src/checkout/client-ip.ts`). Bez tego limiter API liczy
  wszystkich gości po jednym adresie podu sklepu. Wtedy limit albo blokuje wszystkich naraz, albo nie działa wcale.
- Nie dodawaj tokenu serwisowego BFF ani nagłówka „kto pyta”. API nie ufa nagłówkom tożsamości z BFF, a zmiana tego
  modelu to decyzja właściciela.
- Odpowiedź BFF i API ma `Cache-Control: private, no-store`. Strona produktu z formularzem nie może zależeć od sesji
  (Varnish, ISR). Formularz jest stały, a stan „zapisano” trzymaj tylko po stronie klienta.

## 3. Nadużycia anonima (klasy z audytów SA-03/04/12…15/30, SR-16…18)

1. **Tworzenie bez limitu.** Każde żądanie dodaje wiersz, który żyje tygodniami. Potrzebujesz własnego limitera, np.
   `availability_subscription` w `rate_limiter.yaml`, z kluczem `guest:<address>` przez `RateLimit::ROUTE_DEFAULT`
   i `KEY_ROUTE_DEFAULT`. Ma mieć `lock_factory: rate_limiter.lock_factory` oraz wartości w `when@dev` i `when@test`.
   Sam limiter liczy jednak żądania, nie zasoby. Botnet albo prefiksy IPv6 nadal zapełnią tabelę. Potrzebne są też
   górne limity zasobów:
   - unikalność pary (wariant, e-mail), żeby ponowienie nic nie dodało (idempotencja);
   - maksymalna liczba aktywnych próśb na jeden e-mail;
   - wygaśnięcie i sprzątanie niepotwierdzonych i starych próśb, wzorem roszczeń z wygaśnięciem
     (`UnpaidOrderClaimRecord`, abuse-limits D6–D8).
2. **Mail bombing i phishing z adresu sklepu.** To najpoważniejsze ryzyko tej funkcji. Gość wpisuje cudzy adres, a
   sklep wysyła na niego pocztę, czyli działa jak bramka spamu i obniża reputację domeny. Zabezpieczenia:
   - double opt-in, czyli powiadomienie dopiero po kliknięciu w link potwierdzający;
   - najwyżej jeden e-mail potwierdzający na adres w danym oknie czasu;
   - treść e-maila bez żadnego tekstu od gościa (SA-31: phishing w `fullName`), więc bez imienia i bez komentarza.

   Bez potwierdzenia nie włączaj prawdziwej poczty. To decyzja właściciela.
3. **Wyrocznia.** Odpowiedź ma być ta sama, czy adres już był zapisany, czy jest nowy, czy był już potwierdzony. Ten
   sam status i ta sama treść, np. 202 z „Jeśli adres jest poprawny, wyślemy potwierdzenie”. Inaczej endpoint zdradza,
   czy dana osoba obserwuje dany produkt. Uważaj też na różnicę czasu odpowiedzi: wysyłkę puść asynchronicznie
   (Messenger), nie w żądaniu. Wariant nieistniejący albo nieopublikowany daje to samo co nieznany (404 albo jednolite
   422). Nie może zdradzać ukrytych wariantów.
4. **Wątki FrankenPHP.** W żądaniu nie wołaj SMTP ani niczego po HTTP. Zapis wiersza i komunikat do kolejki
   (outbox albo dispatch po commicie) zrób bez czekania na blokadę. Kolizję unikalności zamień na tę samą odpowiedź,
   nie na 500 i nie na 409, który zdradzałby duplikat.
5. **Fan-out przy powrocie stanu.** Popularny wariant może mieć dziesiątki tysięcy subskrybentów (skala z
   `docs/vision.md`). Wysyłka idzie partiami w workerze, bez ładowania całej listy do pamięci. Każda prośba wysyła
   najwyżej raz (oznaczenie „wysłano” przed albo atomowo z wysyłką, idempotentny handler przy ponowieniu). Dodatkowo
   ogranicz częstotliwość, jeśli stan „miga” 0→1→0.
6. **Sentry i logi.** Błędny e-mail ani id nie trafiają do komunikatu wyjątku. Komunikat nie zawiera wejścia
   użytkownika.
7. **Test limitu.** Wykonaj limit + 1 żądań i próby obejścia: inny nagłówek adresu, `X-Forwarded-For` (ignorowany),
   prefiks IPv6 /64, inny wariant przy tym samym adresie, równoległe żądania. Na stosie compose limit ma 10 000, więc
   429 pokazują testy, nie stos.

## 4. Wejście (lista jakości i `Text`)

- Walidację e-maila weź z zamówienia gościa: `Text::normalize`, `Assert\Length(EmailAddress::MAX_LENGTH)`,
  `Assert\Email` i `MailerAcceptsEmail`, z polskimi komunikatami. Nie pisz nowej reguły. Najlepiej współdziel value
  object, a nie kopiuj ograniczeń.
- Klucz unikalności to nowa reguła porównania. Dziś zamówienie trzyma e-mail „w jego wielkości liter”. Ustal w
  specyfikacji, czy `Anna@x.pl` i `anna@x.pl` to jedna prośba. Raczej tak: inaczej limit na e-mail da się obejść
  wielkością liter. Normalizacja musi być ta sama w walidacji, handlerze, zapytaniu i indeksie. Testy:
  - duplikat różniący się wielkością liter;
  - same białe znaki Unicode (NBSP, U+3000);
  - znaki niewidoczne;
  - C1 i U+2028;
  - nieprawidłowy UTF-8;
  - typ tablicowy;
  - brak klucza.

  Wartości są w `tests/Support/InputConformance/InputValues.php`. Każdy przypadek daje 4xx z polem naruszenia,
  nigdy 500.
- Id wariantu z trasy: UUID wielkimi literami, UUID nil i max, śmieci. Wynik jest ten sam co dla nieznanego wariantu.
- Ewentualne pole zgody ma zamkniętą listę wartości albo typ bool, bez rzutowania.

## 5. Dane osobowe i link wypisania

- To nowe pole z danymi osobowymi gościa, bez konta. Usuwania, eksportu ani retencji dziś nie ma (SA-21, RODO), więc
  dług rośnie. Nazwij to w specyfikacji: podstawa przetwarzania (zgoda i jej treść), czas przechowywania, automatyczne
  usuwanie po wysyłce albo po N dniach. Decyzja należy do właściciela.
- Link potwierdzenia i wypisania niesie losowy token albo podpis, nigdy e-mail ani numeru w ścieżce czy query. Taki
  adres trafia do logów dostępu, historii i `Referer`. Tokenu nie da się zgadnąć, a po użyciu albo wygaśnięciu traci
  ważność. Jeśli podpisujesz go w sklepie przez `signValue` (`STORE_SESSION_SECRET`), ten jeden klucz podpisuje już
  pięć rodzajów ciasteczek bez separacji celu. Nowy format nie może dać się pomylić z istniejącym. Prościej: losowy
  token zapisany w API.
- Wypisanie w jedno kliknięcie przez `GET` łatwo wywołują skanery poczty. Daj stronę z przyciskiem `POST` albo
  idempotentne potwierdzenie.

## 6. Sprawdzenie przed oddaniem

- Na gałęzi uruchom natywny `/security-review`. Jego znaleziska oceń względem punktów wyżej, bo on nie zna firewalla
  według ścieżki, Varnisha ani maskowania.
- Testy funkcjonalne API:
  - `POST` bez tokenu działa;
  - `GET` i `PUT` pod tą ścieżką nie są publiczne;
  - ścieżka z końcowym `%0a` nie pasuje do wpisu;
  - limit + 1 daje 429;
  - odpowiedź dla nowego i dla istniejącego adresu jest identyczna;
  - przy duplikacie i ponowieniu nie powstaje drugi wiersz ani drugi e-mail.
- Testy BFF: obcy `Origin` daje odmowę, za duża treść też, pola spoza listy nie trafiają do API, a nagłówek adresu
  klienta jest przekazywany.
- Zmiana endpointu wymaga eksportu OpenAPI i wygenerowania klienta (`make -C apps/api openapi`, `make api-client`)
  w tym samym commicie.

## Decyzje właściciela (otwarte, przed implementacją)

1. Nowa trasa publiczna. Zgoda na nią i na jej kształt.
2. Wartości nowego limitera (na adres) i limitu zasobów (na e-mail, łącznie), a także fail open przy awarii Redisa
   jak w pozostałych limiterach albo inaczej.
3. Double opt-in i włączenie prawdziwej poczty dla adresów podanych anonimowo, z obroną przed mail bombingiem.
4. Dane osobowe: podstawa i treść zgody, retencja, usuwanie i wypisanie.
5. Czy klient zalogowany ma osobną trasę z e-mailem z konta.
6. Reguła porównania e-maila w kluczu unikalności, ze wskazaniem, że różni się od dzisiejszej reguły zamówienia.

Ryzyka nie wpisuję do specyfikacji jako przyjętego bez tych decyzji.
