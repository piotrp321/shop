# „Powiadom mnie o dostępności”: na co uważać (bezpieczeństwo i nadużycia)

Niczego nie uruchamiałem ani nie zmieniałem. Opieram się na `CLAUDE.md` (główny, `apps/api`, `apps/store`),
`docs/features/hardening/spec.md`, `docs/features/abuse-limits/spec.md`, `config/packages/security.yaml`,
`rate_limiter.yaml` oraz `Ordering\Domain\EmailAddress` i `MailerAcceptsEmail`.

Najważniejsze w skrócie: to pierwsza publiczna trasa, która zapisuje dane osobowe poza kasą, a później wysyła e-maile
na adres podany przez kogokolwiek. Trzy główne ryzyka to sklep jako narzędzie do spamowania cudzych skrzynek,
nieograniczony przyrost tabeli i RODO. Funkcji nie ma w `docs/vision.md`, więc najpierw trzeba napisać specyfikację
w `docs/features/<funkcja>/spec.md` i plan. Decyzje DDD (który context, agregat, persystencja) przedstawiasz
właścicielowi.

## 1. Granica zaufania: API, nie BFF

- Host `api.` jest publiczny (przez Cloudflare), więc endpoint da się wołać z pominięciem sklepu. Projekt świadomie
  nie ma wspólnego sekretu sklep–API (HARDENING D2). Każde zabezpieczenie (limit, walidacja, deduplikacja) musi więc
  działać w API. Zabezpieczenia w BFF to tylko druga warstwa.
- `security.yaml`: wszystko pod `/api/v1` bez wpisu publicznego wymaga `ROLE_CUSTOMER`. Nowy wpis `PUBLIC_ACCESS` ma
  być wąski: dokładna ścieżka, `methods: [POST]` i `\z`/`$`, jak istniejące reguły. Szeroki wzorzec może przypadkiem
  otworzyć inne trasy. Wpis musi stać przed regułą `^/api/v1(/|$)`.

## 2. Limity nadużyć (obowiązkowe według `apps/api/CLAUDE.md`)

- Zasada: „Każda nowa publiczna trasa zapisu bez logowania dostaje limiter (`RateLimit::ROUTE_DEFAULT`, wartości
  `prod`, `dev` i `test`) i test prób obejścia”. W praktyce:
  - nowy limiter w `rate_limiter.yaml` z `lock_factory: rate_limiter.lock_factory` (bez blokady `when@test`);
  - klucz `guest:<adres>` z `ClientIp::of()` i nic innego, bez własnego czytania nagłówków;
  - 429 opisane w OpenAPI;
  - `when@dev` wysoko, bo compose i E2E mają jeden adres.
- Testy obejścia:
  - rotowane `X-Forwarded-For`, `Forwarded` i `X-Real-IP` trafiają w jeden klucz;
  - adresy z jednego prefiksu IPv6 /64 i IPv4-mapped liczą się razem;
  - równoległe żądania nie przekraczają limitu (blokada L1);
  - żądanie odrzucone walidacją też zużywa limit.
- Limiter działa fail open, gdy Redis jest niedostępny (D7). Sam limiter adresu nie wystarczy też przeciw wielu
  adresom (ryzyko resztkowe z abuse-limits). Potrzebny jest więc trwały limit w PostgreSQL, wzorem L6:
  - najwyżej N aktywnych próśb na jeden e-mail;
  - opcjonalnie najwyżej M na wariant albo na adres;
  - liczenie pod blokadą doradczą, żeby równoległe żądania nie przeszły ponad limit. Blokada doradcza to dozwolony
    wyjątek DBAL.
  Wartości zatwierdza właściciel (decyzja otwarta).
- Klucz e-maila do limitu i deduplikacji: normalizacja jak w L6 (odstępy na brzegach, wielkość liter, `+tag`). Według
  listy jakości („Zmiana reguły porównania albo normalizacji”) testy obejmują:
  - ten sam adres wielkimi literami, z odstępami i z `+tag`;
  - dwa różne zapisane adresy, które klucz zrównuje;
  - znak, który usuwa jedna warstwa, a zostawia inna (walidator, VO, indeks unikalny).
  Zapisujesz adres po `Text::normalize`, a klucz osobno. Nie wysyłasz na adres zmieniony normalizacją `+tag`.

## 3. Spam cudzych skrzynek (najważniejsze ryzyko produktowe)

- Funkcja wysyła e-mail na adres, który podał anonim. Bez potwierdzenia sklep stanie się narzędziem do zapisywania
  cudzych adresów na tysiące wariantów i zalewania ich wiadomościami. Do decyzji właściciela:
  - **double opt-in**: e-mail z linkiem potwierdzającym; prośba bez potwierdzenia wygasa i niczego nie wysyła;
  - albo przynajmniej twardy limit wysyłek na adres (np. jeden e-mail na dobę z listą wariantów) i link wypisania.
  Sam e-mail potwierdzający też jest wektorem spamu, więc obowiązuje go limit na e-mail i na adres IP.
- Treść e-maila tylko z danych sklepu (nazwa i adres produktu z Catalog). Żadnego pola wpisanego przez gościa (imię,
  wiadomość): to zamyka wstrzyknięcie treści do wiadomości wysyłanej z domeny sklepu.
- Link potwierdzenia i wypisania niesie losowy token (nie id, nie e-mail). Token jest zapisany jako skrót
  i porównywany przez `hash_equals`, jak tokeny dostępu. Wypisanie nie wymaga logowania i nie zdradza, czy adres był
  zapisany.
- CAPTCHA albo Turnstile to nowa zależność i usługa zewnętrzna, więc tylko po pytaniu (decyzja otwarta). Projekt
  dotąd opiera się na limitach.

## 4. Wyciek informacji i enumeracja

- Odpowiedź ma być taka sama niezależnie od tego, czy e-mail był już zapisany, potwierdzony albo wypisany. Proponuję
  202 albo 200 z neutralnym komunikatem, wzorem neutralnego 409 z L6. Inaczej endpoint pozwala sprawdzić, czy ktoś
  jest klientem sklepu.
- Szkice produktów są ukryte we wszystkich odczytach sklepu. Wariant szkicu i wariant nieistniejący muszą dawać ten
  sam wynik (np. 404), inaczej trasa zdradza istnienie szkiców. Nieznany `variantId` w formacie UUID: 404, a nie
  500 z klucza obcego. Zły format: 422 z naruszeniem pola.
- Decyzja, czy wariant jest niedostępny (czy prośba ma sens), na podstawie Inventory przez port lub zapytanie,
  nigdy na podstawie Elasticsearch. ES to tylko model odczytu.

## 5. Walidacja wejścia (lista jakości, kontrakt API)

- DTO z Symfony Validator, `#[MapRequestPayload]`: zła treść to 422 z `violations` po polsku, nigdy 500.
- Brak wspólnych VO między contextami: nowy context nie importuje `Ordering\Domain\EmailAddress`. Tworzy własny VO
  na `App\Shared\Domain\Text`: znaki niedozwolone (NUL, U+2028), przycinanie, NBSP, limit 254 znaków, `@`. Do tego
  ten sam warunek formatu co Mailer. `MailerAcceptsEmail` jest w `Ordering\UI`, więc albo osobny walidator
  w nowym module, albo świadome przeniesienie: decyzja, którą rozstrzyga Deptrac.
- Strażnicy kontraktu: pole `email` i `variantId` dostają wiersze w `tests/Functional/Shared/InputContract`
  (`*TextRows.php` dla e-maila). Bez nich `ClosedTextFieldListTest` i `ClosedInputListTest` przerwą testy, także
  gdy trasy nie ma w `openapi.json`.
- Duplikat (ten sam wariant i klucz e-maila) jest idempotentny: drugie żądanie zwraca ten sam wynik, a równoległe
  żądania nie kończą się 500. Masz dwie drogi:
  - unikalny indeks i `INSERT … ON CONFLICT DO NOTHING`: to nowy jawny wyjątek DBAL, który trzeba dopisać do listy
    w `apps/api/CLAUDE.md` z powodem;
  - złapanie naruszenia unikalności po `flush` (EntityManager się zamyka, więc tylko gdy na tym operacja się kończy).
  Test współbieżności z osobnymi procesami.
- Limit treści: Caddy przyjmuje do 1 MiB, BFF do 16 KiB. Żadne pole nie jest listą bez limitu.

## 6. BFF sklepu (`apps/store/CLAUDE.md`)

- Te same zabezpieczenia co zapisy koszyka i kasy:
  - `Origin` równy `STORE_URL` i `Content-Type: application/json`, inaczej 403 bez wywołania API (CSRF);
  - wspólny odczyt JSON z limitem 16 KiB (413 przed API);
  - do API tylko pola kontraktu (`email`, `variantId`), wzorem `pickFields`.
- **`forwardingClientIp` (D14)**: bez kopiowania `CF-Connecting-IP` wszystkie prośby w `prod` dzieliłyby jeden
  limit adresu sklepu. Jeden atakujący zablokowałby wtedy funkcję wszystkim. Test Vitest: nagłówek idzie, gdy
  `CLIENT_IP_HEADER` jest ustawiony, a bez zmiennej nie idzie żaden.
- 429 z API daje 429 z `Retry-After` i polskim `detail`, nie 503 („failed”). Pozostałe odpowiedzi
  `private, no-store`.
- Strona produktu jest renderowana z ISR i cache. Formularz to komponent kliencki, a stan „zapisano” nie trafia do
  HTML strony. BFF woła API przez `API_INTERNAL_URL`, nigdy przez Varnish (`API_CATALOG_URL`). Trasy nie dopisujesz
  do listy ścieżek w VCL. E-mail tylko w treści `POST`, nigdy w adresie URL.
- Zalogowany klient: e-mail z sesji, a nie z przeglądarki (wzorem `buyer` w kasie). Może też iść osobna trasa
  `/api/v1/me/...` z kluczem `sub`. Decyzja otwarta.
- Fronty używają wyłącznie wygenerowanego klienta: `make -C apps/api openapi` i `make api-client` w tym samym
  commicie.

## 7. Dane osobowe (RODO) i logi

- RODO (#119) jest blokerem trybu publicznego demo (HARDENING D11, D19). Ta funkcja zbiera e-maile poza zamówieniem,
  więc specyfikacja ustala:
  - cel i komunikat przy polu;
  - retencję: usunięcie po wysłaniu powiadomienia i po czasie dla niepotwierdzonych i niezrealizowanych próśb, np.
    komendą sprzątającą wzorem `cart:purge-expired`;
  - wypisanie;
  - usunięcie na żądanie.
- Bez adresu e-mail i IP w logach i komunikatach wyjątków. Filtry Sentry (`SentryEventFilter`, `filterEvent` sklepu)
  maskują e-maile. Nie loguj ich jednak celowo, a `detail` błędów nie powtarza wejścia użytkownika. Surowego IP nie
  zapisuj w tabeli, a jeśli limit trwały go wymaga, tylko z wygaśnięciem, jak roszczenia L6.
- Panel: jeśli będzie lista próśb, tylko pod voterem z rolą. `ROLE_STAFF` pilnuje `AdminRouteAccessTest`.

## 8. Wysyłka po powrocie towaru (dostępność systemu)

- Wyzwalacz: zdarzenie integracyjne zmiany dostępności (outbox). Subskrybent jest idempotentny, a stan czyta
  zapytaniem, nie ze zdarzenia. Zdarzenia przychodzą wielokrotnie i w dowolnej kolejności.
- Jeden e-mail na prośbę: znacznik wysyłki z lease, wzorem `NotificationSender::sendOnce`
  i `ordering_order_notification`. Inaczej powtórzone zdarzenie albo wahanie stanu 0↔1 wyśle serię e-maili.
- Mailer jest synchroniczny z limitem czasu SMTP. Wariant z tysiącami subskrybentów nie może wysyłać wszystkiego
  w jednym handlerze: potrzebne są partie w osobnych wiadomościach Messengera. Skala z `docs/vision.md` (10M
  produktów) wyklucza ładowanie wszystkich próśb do pamięci.

## 9. Testy wymagane zasadami

- TDD dla logiki domeny i aplikacji (VO e-maila, klucz, reguła limitu, idempotencja): faza RED przed implementacją.
- Testy funkcjonalne:
  - 422 dla złych danych (brak klucza, zły typ, za długi tekst, NUL, NBSP, U+2028);
  - wynik dla wariantu szkicu i wariantu nieistniejącego;
  - neutralna odpowiedź dla duplikatu;
  - limit + 1 żądań daje 429;
  - próby obejścia nagłówkami.
- Integracyjny test współbieżności (procesy, PostgreSQL i Redis).
- Vitest BFF: Origin, Content-Type, 413, nagłówek IP, 429.
- E2E i k6, jeśli ścieżka do nich trafi. `git grep` wołających spoza klientów przy zmianie kontraktu.

## Decyzje otwarte (dla właściciela)

1. Double opt-in czy tylko limit wysyłek i wypisanie.
2. Wartości limitów: limiter adresu, trwały limit na e-mail, wariant i adres; retencja próśb.
3. Kod odpowiedzi dla wariantu nieznanego, szkicu i już dostępnego (404 czy neutralne 202).
4. Context i persystencja (nowy moduł czy część Inventory lub Catalog), w tym ewentualny wyjątek DBAL
   `ON CONFLICT`.
5. Ścieżka zalogowanego klienta (e-mail z sesji, `/me/...`).
6. CAPTCHA (nowa zależność): domyślnie nie.
7. Czy funkcja może działać publicznie przed zamknięciem RODO #119.
