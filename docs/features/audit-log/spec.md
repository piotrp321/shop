# AUDIT-LOG: ślad audytowy operacji personelu w panelu

Issue #1395, wydzielone z OPS-GUARDS (`docs/features/ops-guards/spec.md`, D12) po audycie bezpieczeństwa
(`docs/reports/security-audit-2026-11-18.md`, SA-20). Decyzje D1–D7 przyjął właściciel 2026-12-16.

## Cel

Po każdej zmianie danych wykonanej w panelu da się odpowiedzieć: kto (konto i uprawnienie), kiedy, co (zasób i jego
id), jak (wartości przed i po) i skąd (adres IP, `correlation_id`), także po usunięciu zasobu. Ślad czyta osoba
z uprawnieniem audytu w jednym ekranie panelu. SA-20 pokazał lukę: promocja 90% → 10% → usunięcie i kod 90% → 5%
zostawiły ślad tylko w 4 komunikatach logu bez aktora.

## Stan przed epikiem (sprawdzony w kodzie, `develop` 3480392f7)

72 trasy zapisu pod `/api/v1/admin` (44 POST, 17 PUT, 11 DELETE). Nie ma wspólnego mechanizmu: każdy moduł buduje
własny ślad albo żadnego.

| Klasa | Trasy | Gdzie |
|---|---|---|
| Pełny ślad (aktor, czas, przed i po) | ok. 15 | `backoffice_access_change` (role, członkowie, dostęp pracownika); `ordering_order_status_change`, `ordering_order_note`, zwroty i decyzje o zwrotach; `pricing_price_history` (cena, „przed” z poprzedniego wiersza); `inventory_stock_movement` (przyjęcia, korekty) |
| Ślad zdarzenia (aktor, czas, bez wartości) | ok. 13 | `backoffice_transfer_audit` (wydanie adresów plików, upload), kolumny `*_by_*` zadań eksportu i importu, zwrot płatności, przesunięcia magazynowe (tylko nazwa) |
| Tylko ostatni aktor na wierszu | ok. 12 | `created_by_*`/`updated_by_*` promocji i kodów; `updated_by` produktu (samo id); `moderated_by` opinii |
| Tylko log aplikacji | 5 | `shop_settings_revised` (nazwy pól), `staff_security_operation` (TOTP i zasady logowania) |
| Brak | ok. 27 | kategorie, parametry filtrów, zdjęcia, treści (8), metody dostawy, magazyny, faktury (3), numer przesyłki, anulowanie eksportu, **usunięcie promocji, banera, sekcji, parametru, eksportu i importu** (usunięcie zadania kasuje też jego wpisy `backoffice_transfer_audit`) |

Tożsamość pracownika dociera do kontrolerów jednym interfejsem `AuthenticatedStaffMember` (`StaffUser` z tokenu:
`sub`, `preferred_username`, `name`, uprawnienia), a dalej sześcioma różnymi klasami aktora i luźnymi napisami.
`AccessActor` zapisuje `name ?? username`, pozostałe `username`.

ORDER-EDIT (#1436) zapisuje w historii zamówienia poprawki danych zamówienia z wartościami przed i po. Równolegle
STAFF-ADMIN zapisuje zmiany kont pracowników w `backoffice_access_change` (przedmiot `staff`).

## Zakres audytu (D1, przyjęta 2026-12-16)

- **Audytowane:** tworzenie, zmiana i usunięcie zasobów, zmiany statusów, operacje finansowe (zwroty, faktury, KSeF),
  magazynowe, konfiguracyjne (ustawienia sklepu, metody dostawy, magazyny, treści) oraz zmiany dostępu, uprawnień
  i bezpieczeństwa kont (role, dostęp, TOTP, zasady logowania), także gdy pracownik zmienia własne konto.
- **Dostęp do wrażliwych danych:** wydanie adresu pobrania pliku eksportu i raportu błędów importu jest audytowane
  (zwykły odczyt ekranu nie jest). Wpis zostaje także po usunięciu zadania, w przeciwieństwie do
  `backoffice_transfer_audit`.
- **Nieaudytowane (jawna lista z powodem, sprawdzana z routerem):** odczyty; operacje czysto techniczne bez zmiany
  danych (wydanie adresów części uploadu, wycena zwrotu); preferencje pracownika bez wpływu na bezpieczeństwo
  (awatar, oznaczenie powiadomień jako przeczytane).
- **Operacje masowe i importy:** jeden wpis na operację biznesową (założenie, zatwierdzenie, anulowanie, usunięcie
  importu; eksport) z id zadania i liczbami wyniku w `summary`. Zakres i wynik w szczegółach odczytuje się
  z istniejącej historii zadania importu (`backoffice_import`, raport błędów) i historii domeny (ceny, ruchy
  magazynowe), bez wpisu na rekord.
- **Historie biznesowe** zamówień, cen i magazynu zostają; wpis audytu je uzupełnia (kto, uprawnienie, skąd, zasób,
  czynność), a nie kopiuje ich zawartości.
- **Kompletność:** jeden listener odpowiedzi z wyjątkiem w `test`/`dev` (sekcja niżej) i test listy wyjątków wobec
  routera według wzoru `AdminRouteAccessTest`; bez frameworka audytowego, bez śledzenia encji Doctrine i bez nowej
  infrastruktury.
- **Poza API (D7, przyjęta 2026-12-16):** zdarzenia, które pracownik wykonuje bezpośrednio w Keycloaku (logowanie,
  zmiana i reset hasła, dodanie i usunięcie TOTP, ich błędy) i zmiany administracyjne realmu zapisuje Keycloak
  w swoim mechanizmie zdarzeń z retencją 30 dni (`docs/features/identity-hardening/spec.md`, D6). Odczyt: konsola
  administracyjna Keycloaka, realm `backoffice`, „Events” (zakładki „User events” i „Admin events”), oraz logi
  `org.keycloak.events` w Grafana Cloud (listener `jboss-logging`, maskowanie w Alloy). AUDIT-LOG ich nie kopiuje ani
  nie synchronizuje. Operacje panelu, które API wykonuje w Keycloaku (TOTP pracownika, zasady logowania), mają wpis
  audytu według D1 i D2 niezależnie od zdarzenia administracyjnego Keycloaka.

## Projekt

### Jeden mechanizm: wpis w tej samej transakcji co zmiana

- Port `Shared\Application\Audit\AuditTrail::record(resourceType, resourceId, action, before, after, summary?)`
  wołany przez handler komendy po udanej zmianie. Implementacja (moduł Backoffice, DBAL) wstawia wiersz
  `backoffice_audit_entry` tym samym połączeniem, więc w transakcji `command.bus` (`doctrine_transaction`): zmiana bez
  wpisu i wpis bez zmiany są niemożliwe. Odrzucona albo wycofana operacja nie zostawia wpisu.
- Kontekst żądania uzupełnia implementacja sama (żadnego przeciągania aktora przez komendy): listener żądania na
  trasach `/api/v1/admin` zapamiętuje aktora z `AuthenticatedStaffMember` (`sub`, nazwa `name ?? username`, czy
  superadministrator), klucz uprawnienia z `#[IsGranted]` trasy, nazwę trasy, adres z `ClientIp` i `correlation_id`.
  Wpis spoza żądania panelu (worker, polecenie konsoli) ma aktora `system` i nazwę polecenia albo wiadomości.
- **Kompletność:** listener odpowiedzi na udaną (2xx) trasę zapisu panelu sprawdza, czy żądanie zapisało choć jeden
  wpis. W `test` i `dev` brak wpisu to wyjątek, więc istniejące testy funkcjonalne każdej trasy pilnują pokrycia bez
  nowych 72 testów; w `prod` to log `error` (Sentry). Trasy bez zmiany danych (wydanie adresów uploadu, wycena zwrotu)
  i samoobsługa (awatar, przeczytane powiadomienia) są na jawnej liście wyjątków z powodem, sprawdzanej z routerem
  (wzór `AdminRouteAccessTest`).
- Ślad zdarzeniami z outboxa odrzucony (D2): konsument zapisuje wpis po czasie i może go zgubić w `failed`, a zdarzenia
  domenowe nie niosą aktora ani stanu przed.

### Zapis (D2, przyjęta 2026-12-16)

Jedna tabela `backoffice_audit_entry` w istniejącej bazie, jeden port `AuditTrail`, wpis w transakcji zmiany. Błąd
zapisu wpisu przerywa transakcję (wyjątek, 500), więc zmiana bez wpisu nie zostaje zatwierdzona, a rollback nie
zostawia wpisu. Bez rozszerzania zdarzeń domenowych i outboxa, bez konsumenta, listenerów Doctrine i osobnej bazy.
Rodzaje operacji:

| Rodzaj | Przykłady | Transakcja i wpis |
|---|---|---|
| Zmiana w bazie przez komendę | promocje, kody, produkty, kategorie, treści, ustawienia, zamówienia | transakcja `command.bus`; wpis po zmianie, przed zatwierdzeniem |
| Zmiana w bazie bez komendy (DBAL pod blokadą, bramka modułu) | dostęp i role (`DbalStaffAccessStore`), `ContentGateway` | ta sama transakcja, którą operacja już otwiera; implementacja sprawdza, że transakcja jest otwarta, inaczej wyjątek |
| Skutek zewnętrzny bez zmiany w bazie | TOTP i zasady logowania (Keycloak), ponowna wysyłka faktury e-mailem | transakcja wokół operacji: wpis, potem wywołanie zewnętrzne, zatwierdzenie po jego sukcesie; błąd usługi wycofuje wpis. Kroki pomocnicze po zmianie to osobne komendy po zatwierdzeniu: zakończenie sesji (`EndStaffSessions`, po resecie, odebraniu wyjątku i włączeniu wymogu) i zdjęcie zapisanej akcji `CONFIGURE_TOTP` (`ClearPendingTotpSetup`, po nadaniu wyjątku i wyłączeniu wymogu). Ich błąd zostawia zmianę z wpisem, a powtórzenie żądania wykonuje krok bez drugiego wpisu (nadanie wyjątku kontu już zwolnionemu i ustawienie wymogu w stanie, który już ma, nie zapisują wpisu). Zostaje okno: usługa wykonała zmianę, a zatwierdzenie zawiodło (awaria bazy w tej chwili); log `staff_security_operation` i Sentry pokazują ten przypadek |
| Dostęp do wrażliwych danych | wydanie adresu pobrania eksportu i raportu błędów | wpis w transakcji zapisu `backoffice_transfer_audit`; adres wychodzi dopiero po zatwierdzeniu |
| Asynchroniczna część operacji masowej | zastosowanie importu w workerze | wpis przy założeniu, zatwierdzeniu, anulowaniu i usunięciu (żądanie panelu) oraz jeden wpis `completed` w transakcji ostatniej partii, z aktorem zatwierdzającym z wiersza zadania, `actor_type` `staff`, `route` pusty i `summary` z liczbami wyniku. Anulowanie i usunięcie zatwierdzonego importu mają w `summary` te same liczby, czyli to, co jego wykonanie zdążyło zapisać (liczniki czytane pod blokadą wiersza zadania). Usunięcie eksportu i importu zapisuje wpis przed usunięciem pliku z Garage: błąd wpisu kończy operację przed tym nieodwracalnym krokiem, a błąd pliku wycofuje wpis razem z usunięciem wiersza. Wiersze danych mają swoje historie domeny (D1) |

**Operacje wykonane a nieudane próby.** Tabela audytu zawiera tylko operacje wykonane. Nieudane próby i zdarzenia
bezpieczeństwa (odmowa 401/403, odrzucony kod, przekroczony limit, błąd usługi zewnętrznej) idą do istniejących logów:
kanał `security` frameworka, log `staff_security_operation` (wynik `failed`), logi odmów z SA-19, z tym samym
`correlation_id`, przez Alloy do Grafany. Epik nie buduje osobnego rejestru prób; braki sygnałów z SA-19 zostają
w tamtym zgłoszeniu.

### Wpis

| Pole | Treść |
|---|---|
| `id`, `occurred_at` | UUID v7, czas zegara aplikacji |
| `actor_type`, `actor_id`, `actor_name`, `actor_super_admin` | `staff` albo `system`; `sub` i nazwa z chwili zmiany (nazwa nie zmienia się po zmianie konta) |
| `permission` | klucz `PermissionCatalog` trasy (`null` dla `system`) |
| `route`, `client_ip`, `correlation_id` | nazwa trasy, adres z `ClientIp`, identyfikator żądania (łączy wpis z logami) |
| `resource_type`, `resource_id`, `resource_label` | np. `promotion`, jej id i nazwa w chwili zmiany (czytelna po usunięciu) |
| `action` | `created`, `updated`, `deleted`, albo czynność domeny (`published`, `status_changed`, `approved` …) |
| `before`, `after` | JSONB tylko ze zmienionymi polami (pełny stan przy `created`/`deleted`), wartości w formie API |
| `summary` | opcjonalnie liczby operacji zbiorczej (import: wierszy dodanych, zmienionych, błędnych) |

- **Wynik** to zawsze „wykonano” (D2): odmowy (401, 403) i błędy walidacji niczego nie zmieniają; sygnały bezpieczeństwa
  z odmów należą do SA-19 (log `security`), poza tym epikiem.
- **Zawartość wpisu (D4, przyjęta 2026-12-16).**
  - Każdy typ zasobu ma jawną listę pól audytu (w kodzie przy zapisie wpisu); `before`/`after` zawiera tylko pola
    z tej listy, które się zmieniły. Bez serializacji całych encji, rekordów ani treści żądań HTTP.
  - Dane biznesowe (ceny, stany, statusy, rabaty, daty, uprawnienia, ustawienia) mają wartości przed i po.
  - Dane osobowe klientów (imię i nazwisko, adres, e-mail, telefon, nabywca i NIP na fakturze, treść notatki
    o kliencie) mają tylko znacznik zmiany pola `{"changed": true}`, bez wartości. Wartości zostają w historiach
    biznesowych z ich obecną retencją i anonimizacją, których epik nie zmienia.
  - Nigdy nie trafiają do wpisu: hasła, kody i sekrety TOTP, tokeny, klucze, dane płatnicze, podpisane adresy
    pobierania, pełne treści żądań. Test każdego typu zasobu porównuje klucze wpisu z jego listą pól i odrzuca pole
    osobowe klienta z wartością.
  - Pracownik pozostaje rozpoznawalny po usunięciu albo zmianie konta: wpis trzyma `actor_id` (`sub`) i nazwę z chwili
    zmiany, bez klucza obcego do Keycloaka ani tabel Backoffice. Nazwa pracownika i adres IP to też dane osobowe:
    widzi je tylko posiadacz uprawnienia dziennika (D5) albo historii zasobu, a znikają razem z wpisem po roku.
- Operacja zbiorcza to jeden wpis: zatwierdzenie importu (aktor zatwierdzający, typ, plik, `summary`), nie wpis na
  wiersz; zmiany wierszy mają swoje historie domeny (cena, stan).

### Istniejące historie

- **Historia dostępu wchłonięta (D3, przyjęta 2026-12-16).** Zmiany ról, uprawnień, przypisań i kont pracowników
  (także STAFF-ADMIN) zapisują się wyłącznie przez `AuditTrail`, jako wpisy z `resource_type` `role` albo `staff`,
  z tymi samymi czynnościami i szczegółowością co dziś (`role_created`, `role_changed`, `role_deleted` ze stanem przed
  i liczbą członków, `member_added`, `member_removed`, także po jednym przy usunięciu roli, `access_changed`, zmiany kont
  ze STAFF-ADMIN).
  - Ekrany historii roli i pracownika zostają; ich endpointy czytają audyt z filtrem zasobu i dalej wymagają
    `staff.view`. Uprawnienie do historii jednego zasobu nie daje dziennika: endpoint dziennika wymaga
    `system.audit.view` (D5), a endpointy historii zasobu zwracają tylko wpisy swojego zasobu.
  - Usunięte: tabela `backoffice_access_change` (migracja schematu), `AccessChangeRecord`, zapis i odczyt historii
    w `DbalStaffAccessStore`, `AccessChange` w roli modelu zapisu; czyszczenie tabeli w `DbalStaffAccessReset`
    przechodzi na wpisy audytu typów `role`/`staff`. Dane demo odtwarza seed i generator.
  - Rzeczywista historia nie ginie: tabela powstała w STAFF-RBAC (#1450), który jest tylko w `develop`; `main`
    i serwer demo jej nie mają (`git grep backoffice_access_change origin/main` pusty, 2026-12-16).
  - STAFF-ADMIN: bez warstwy zgodności i bez podwójnego zapisu. Epik, który wejdzie do `develop` drugi, przepina
    zapisy drugiego na jeden mechanizm: jeśli STAFF-ADMIN wejdzie pierwszy, AUDIT-LOG przenosi jego zapisy do
    `AuditTrail` w swoim PR; jeśli później, sesja STAFF-ADMIN dostaje informację, że zapis historii to `AuditTrail`.
- Historie domeny zostają bez zmian, bo to dane procesu, nie audyt: oś czasu zamówienia (widzi ją obsługa,
  statusy także klient), historia cen (Omnibus, najniższa cena z 30 dni), księga ruchów magazynowych (stan po ruchu),
  `backoffice_transfer_audit` (audyt pobrań plików, część zadania). Każda operacja, która je zapisuje, dostaje
  dodatkowo wpis audytu (jedno miejsce do przeglądania wszystkiego); wpis poprawki danych zamówienia (ORDER-EDIT)
  ma pola `OrderDetails::FIELDS`, które się zmieniły, i znaczniki zamiast danych osobowych; wprost zapisuje tylko punkt
  odbioru i rodzaj nabywcy.
- Kolumny ostatniego aktora (`updated_by_*`) i log `shop_settings_revised`/`staff_security_operation` zostają
  (bez refaktoryzacji kodu niezwiązanego), logi bezpieczeństwa TOTP dalej służą SA-19.

### Skala i retencja (D4, przyjęta 2026-12-16)

- **Retencja:** każdy wpis 1 rok. Polecenie `backoffice:audit-purge` usuwa wpisy z `occurred_at` starszym niż rok
  partiami po 10 000 (`DELETE … WHERE id IN (SELECT id … ORDER BY occurred_at, id LIMIT 10000 FOR UPDATE SKIP LOCKED)` po
  indeksie `(occurred_at, id)`), każda partia w osobnej transakcji, do wyczerpania; powtórne i równoległe uruchomienie jest
  bezpieczne. Wywołanie dopisane do istniejącego CronJoba retencji (`order-expiry.yaml`, obok
  `ordering:anonymize-expired`) i jego testu (`infra/k8s/tests/test_jobs.py`). Zasady retencji historii biznesowych
  bez zmian.
- **Zapis:** jeden `INSERT` na operację w istniejącej transakcji; operacje masowe to jeden wpis (D1).
- **Typy kolumn:** `id` i `correlation_id` jako `uuid`; `actor_id` i `resource_id` jako tekst (klucze Keycloaka
  i aktora `system` nie muszą być UUID, część zasobów ma klucz tekstowy, np. slug strony); `client_ip` jako tekst do
  45 znaków (adres w postaci z `ClientIp`); krótkie słowniki (`actor_type`, `resource_type`, `action`, `permission`,
  `route`) jako tekst.
- **Indeksy:** `(occurred_at, id)` (lista dziennika i retencja), `(resource_type, resource_id, occurred_at, id)`
  (historia zasobu, historie roli i pracownika), `(actor_id, occurred_at, id)` (filtr aktora), `(action, occurred_at, id)`
  (filtr czynności). Lista keyset bez `COUNT` ponad limit liczników panelu; test planu następnej strony dla każdego
  filtra (`RecordingConnection`).
- **Plany filtrów** zmierzone 2026-12-16 (`EXPLAIN (ANALYZE, BUFFERS)`, PostgreSQL lokalnego stosu z ustawieniami
  domyślnymi, obciążony host: czasy tylko porównawcze). Dane: 3,7 mln wpisów (rok wolumenu realnego), 28 par typ
  zasobu i czynność o rozkładzie od 31% (`product` `updated`) do 8 wpisów w roku (`login_settings`). Bez indeksu
  czynności rzadka czynność (`totp_reset`, 121 wpisów) czytała 31 tys. stron indeksu czasu i tabeli (154 ms),
  czynność bez wpisów 137 tys. stron (665 ms), a ich licznik całą tabelę równoległym skanem (ok. 116 tys. stron,
  200–340 ms); koszt rośnie liniowo z tabelą, czyli ok. 10 razy przy wolumenie górnym. Z indeksem czynności te
  przypadki czytają 3–30 stron (poniżej 0,1 ms), także w połączeniu z zakresem dni i typem zasobu. Filtr samego typu
  zasobu nie potrzebuje indeksu: typ częsty czyta indeks czasu (6–100 stron), rzadki sortuje swoje wiersze z indeksu
  zasobu (`staff`, 3,9 tys. wpisów: 3,9 tys. stron, 9 ms; typ bez wpisów 10 stron), a licznik idzie samym indeksem
  zasobu (do 7,4 tys. stron, 3 ms). Indeks czynności zajmuje 181 MB na 3,7 mln wpisów, czyli ok. 50 B na wpis.
- **Zajętość** zmierzona 2026-12-16 (`pg_total_relation_size`, PostgreSQL lokalnego stosu, 1 mln wpisów
  `updated` z dwoma polami przed i po, etykietą, IP, trasą i uprawnieniem, wstawionych przez `generate_series`):
  tabela 411 MB, trzy indeksy 378 MB, razem 789 MB, czyli ok. 830 B na wpis; z indeksem czynności (ok. 50 B na wpis,
  pomiar wyżej) ok. 880 B. Przeliczenie liniowe (tabela i indeksy B-drzewa rosną liniowo z liczbą wierszy):

  | Wolumen | Wpisy w roku | Razem |
  |---|---|---|
  | Realny dla demo, 500 pracowników × 20 zmian/dzień | 3,7 mln | ok. 3,3 GB |
  | Górny, 500 × 200 zmian/dzień | 36,5 mln | ok. 32 GB |

  Przy górnym wolumenie usuwanie to ok. 100 tys. wierszy dziennie (10 partii); autovacuum odzyskuje miejsce
  w tabeli, więc rozmiar stabilizuje się na poziomie roku wpisów. Partycjonowanie, archiwizacja i osobny magazyn
  dopiero przy wykazanej potrzebie (pomiar albo wolumen ponad górny szacunek).
- Generator demo (krok `demo-data:staff-access`) tworzy po jednym wpisie `access_changed` na pracownika z rolami albo
  uprawnieniami (aktor `system`), seed zapisuje wpisy zmian dostępu jak historie RBAC.

### Odczyt (D5, przyjęta 2026-12-16)

- **Uprawnienie:** `system.audit.view` („Dziennik zmian: podgląd”) w istniejącym `PermissionCatalog`, bez wymagań;
  w seedzie w roli administratora. Superadministrator ma je jak każde inne uprawnienie. Bez ról specjalnych
  i wyjątków autoryzacji: trasa ma `#[IsGranted(PermissionCatalog::SYSTEM_AUDIT_VIEW)]` i wchodzi do
  `AdminRouteAccessTest`. Przyznawanie podlega regule przewagi STAFF-RBAC jak każde uprawnienie.
- **API, tylko odczyt:** `GET /api/v1/admin/audit-entries` (lista) i `GET /api/v1/admin/audit-entries/{id}`
  (szczegóły z `before`/`after`, IP, `correlation_id`, trasą i uprawnieniem). Filtry: `actorId`, `resourceType`,
  `resourceId`, `action`, `from`, `to`; złe wejście to 400/422 z polem naruszenia. Stronicowanie kursorem po
  `(occurred_at, id)` malejąco, każdy filtr na jednym z trzech indeksów (test planu pierwszej strony). Licznik
  według istniejącego mechanizmu liczników list panelu (z limitem), bez dokładnego `COUNT`. Bez Elasticsearcha.
- **Usunięci pracownicy i zasoby:** filtr działa po zapisanym `actor_id` i `(resource_type, resource_id)`, więc
  nie zależy od istnienia konta ani zasobu; wiersz pokazuje nazwę aktora i etykietę zasobu z chwili zmiany. Wybór
  aktora: pole „Aktor” przyjmuje wpisany identyfikator aktora (ostatnia opcja „Identyfikator: …”, także konta
  usuniętego) u każdego z `system.audit.view`, a z `staff.view`, którego wymaga `GET /staff?q=`, wyszukuje też
  pracowników z Keycloaka (z kontami wyłączonymi; STAFF-ADMIN nie usuwa kont). Etykieta filtra pokazuje nazwę tylko
  dla identyfikatora, z którym ją wybrano; identyfikator z adresu (wejście, Wstecz, link) albo wpisany pokazuje się
  sam. Zasób: pole „ID zasobu” obok typu zasobu (aktywne po wybraniu typu) przyjmuje
  dowolny identyfikator. Dla każdego aktora i zasobu, także nieistniejącego, kliknięcie nazwy w wierszu albo
  szczegółach ustawia ten sam filtr.
- **Panel:** jeden ekran „Dziennik zmian” w sekcji System (pozycja menu widoczna z `system.audit.view`), według
  wzorca list Paces Minimal i istniejących komponentów list: filtry w adresie i pamięci filtrów list panelu,
  `DateTimeCell` (czas polski), stany loading/empty/error, 375 px, okno szczegółów z tabelą pole/przed/po
  (znacznik „zmieniono” dla danych osobowych klientów; pole to klucz w formie API, czcionką o stałej szerokości, bo
  listy pól należą do typów zasobów API). Typy zasobów i czynności mają polskie etykiety (`src/audit/labels.ts`),
  nieznana wartość pokazuje się tak, jak przyszła. Ekran nie ma akcji zapisu.
- **Historie roli i pracownika** zostają według D3 (własne endpointy z `staff.view`, bez IP). Inne moduły nie
  dostają zakładek historii zmian.
### Eksport (D6, przyjęta 2026-12-16)

- Nowy typ `audit` w istniejącym CSV-TRANSFER (`docs/features/csv-transfer/spec.md`): to samo zadanie
  asynchroniczne, worker `jobs`, partie po kursorze `(occurred_at, id)` bez ładowania wyników do pamięci, plik w
  buckecie `exports`, pobranie adresem podpisanym, ochrona przed formułami (`CsvFormat::guard`). Bez nowego formatu,
  workera ani infrastruktury.
- Uprawnienie `system.audit.export` („Dziennik zmian: eksport”) z wymaganiem `system.audit.view` (`requires`
  w katalogu, jak inne eksporty); w seedzie w roli administratora. Jak w CSV-TRANSFER (U3) uprawnienie typu jest
  sprawdzane przy każdym endpoincie zadania, także przy wydaniu adresu pobrania: kto je stracił, nie pobierze
  wcześniejszego pliku.
- Filtry eksportu = filtry listy dziennika (`actorId`, `resourceType`, `resourceId`, `action`, `from`, `to`), tym samym
  zapytaniem; test kompletności eksportów obejmuje nową listę.
- Kolumny: czas (polski), `actor_type`, `actor_id`, nazwa aktora, uprawnienie, trasa, IP, `correlation_id`,
  `resource_type`, `resource_id`, etykieta zasobu, czynność, `before`, `after`, `summary` (JSON jako tekst). Te same
  zasady danych co wpis (D4): dane osobowe klientów tylko jako znacznik.
- Utworzenie eksportu i wydanie adresu pobrania mają wpis audytu (D1); usunięcie zadania też.
- **Wygaśnięcie 7 dni:** istniejący mechanizm zapisuje `expires_at` przy założeniu zadania (dziś stałe `+1 year`
  w `CreateExportHandler`), a codzienny purge (`backoffice:transfers:purge`) usuwa zadania i pliki po `expires_at`.
  Okres staje się właściwością definicji typu eksportu (domyślnie rok, `audit` 7 dni), bez osobnego mechanizmu
  retencji. Wymaganie R2 w specyfikacji CSV-TRANSFER zmienia się w tym samym commicie.

## Decyzje właściciela

| # | Decyzja | Opcje | Rekomendacja | Stan |
|---|---|---|---|---|
| D1 | Które operacje | A: każda zmiana danych z panelu (72 trasy minus jawne wyjątki), kompletność wymuszona testami; B: lista ryzykownych (ceny, promocje, kody, dostęp, zamówienia, usunięcia) | A | **przyjęta 2026-12-16: A** (zasady w „Zakres audytu (D1)”) |
| D2 | Gdzie żyje ślad | A: tabela `backoffice_audit_entry` zapisywana w transakcji zmiany; B: zdarzenia z outboxa i konsument; C: listener HTTP bez wartości przed/po | A | **przyjęta 2026-12-16: A** (zasady w „Zapis (D2)”) |
| D3 | Istniejące historie | A: wchłonąć `backoffice_access_change` (także STAFF-ADMIN), historie domeny zostają i dostają też wpis audytu; B: wszystkie zostają, audyt tylko tam, gdzie śladu brak; C: zastąpić także historie domeny | A | **przyjęta 2026-12-16: A** (zasady w „Istniejące historie”) |
| D4 | Dane osobowe i retencja | dane klientów w audycie: znacznik „zmieniono” (rek.) albo wartości z retencją 30 dni; okres: 90 dni, 1 rok (rek.), bez limitu | znacznik, 1 rok | **przyjęta 2026-12-16: znacznik, 1 rok** (zasady w „Wpis” i „Skala i retencja”) |
| D5 | Kto i gdzie czyta | A: `system.audit.view` tylko administrator, jeden ekran + historie roli i pracownika z audytu; B: dodatkowo zakładka „Historia zmian” na kartach zasobów dla posiadaczy uprawnienia zasobu | A | **przyjęta 2026-12-16: A** (zasady w „Odczyt”) |
| D6 | Eksport | A: tak, typ `audit` w CSV-TRANSFER z osobnym uprawnieniem; B: bez eksportu | A | **przyjęta 2026-12-16: A, wygaśnięcie 7 dni** (zasady w „Eksport”) |
| D7 | Zmiany konta poza API (Keycloak: hasło, TOTP w konsoli konta) | Stan: realm `backoffice` już zapisuje zdarzenia użytkownika i administracyjne (`eventsEnabled`, `adminEventsEnabled`, typy haseł i TOTP, retencja 30 dni, `docs/features/identity-hardening/spec.md`, D6), a listener `jboss-logging` wysyła je z maskowaniem do logów. A: zostawić w Keycloaku, spec AUDIT-LOG tylko na nie wskazuje; B: retencja zdarzeń realmu `backoffice` 1 rok jak audyt (zmiana decyzji D6 identity-hardening); C: kopiować zdarzenia do `backoffice_audit_entry` (nowe zadanie, sprzeczne z D2) | A | **przyjęta 2026-12-16: A** (zasady w „Zakres audytu”) |

## Wymagania i sprawdzenie

| # | Wymaganie | Sprawdzenie |
|---|---|---|
| A1 | Udana operacja z D1 zapisuje wpis w transakcji zmiany; wycofana nie zapisuje | `DbalAuditTrailTest` (wycofanie, zapis poza transakcją to wyjątek) |
| A2 | Udana trasa zapisu panelu bez wpisu przerywa test; lista wyjątków zgodna z routerem | `AuditRequestSubscriberTest`, `AuditTrailEndpointTest` (lista wyjątków wobec routera), testy funkcjonalne tras |
| A3 | Wpis ma aktora, uprawnienie, trasę, IP, `correlation_id`, zasób z etykietą, przed/po tylko zmienionych pól | SA-20: `PromotionsEndpointTest`, `DiscountCodesEndpointTest` (promocja 90 → 10 → usunięcie, kod 90 → 5); kontekst żądania: `AuditTrailEndpointTest` |
| A4 | Usunięcie zasobu zostawia wpis z pełnym stanem przed i etykietą | j.w., `DeleteImportHandlerTest` i testy usunięcia eksportu |
| A5 | Wpis zawiera tylko pola z listy typu zasobu; dane osobowe klientów tylko jako znacznik; żadnych sekretów, tokenów, danych płatniczych, podpisanych adresów | `DbalAuditTrailTest`: pole spoza listy typu to wyjątek przy zapisie (więc każdy test trasy sprawdza listę), pole osobowe zapisuje się jako znacznik |
| A6 | Lista i szczegóły: 401/403 bez `system.audit.view`, filtry z walidacją 4xx, keyset, plan pierwszej strony na indeksie dla każdego filtra, wyszukanie po usuniętym zasobie i nieistniejącym aktorze | `AdminRouteAccessTest`, `AuditTrailEndpointTest`, `DbalAuditEntriesTest` (plany), `InputContractTest` |
| A7 | Retencja usuwa wpisy starsze niż rok partiami po indeksie; powtórne i równoległe uruchomienie bezpieczne | `AuditPurgeCommandTest`, `infra/k8s/tests/test_jobs.py` |
| A9 | Eksport `audit`: uprawnienie przy założeniu i wydaniu adresu, filtry jak lista, ochrona przed formułami, wygaśnięcie po 7 dniach | `ExportsEndpointTest`, `ExportDefinitionsCompletenessTest` |
| A8 | Ekran panelu według Paces Minimal, klawiatura, stany, 375 px | Vitest, skill `qa`, zrzuty obok wzorca |

## Rozstrzygnięcia implementacji

- Operacja, która nic nie zmieniła (ta sama treść zmiany, powtórzenie z `Idempotency-Key`), woła `AuditTrail::noChange()`:
  listener kompletności przyjmuje ją bez wpisu, a pusta zmiana `updated` zapisana przez `record()` nie tworzy wiersza.
- Lista pól typu zasobu to `AuditResource` w `Application/Audit` modułu (`*Audit.php`); wartości w formie API, długie
  treści (opis produktu, sekcje strony) jako skrót SHA-256.
- Uprawnienie wpisu to klucz z `#[IsGranted]` trasy; zmiana statusu zamówienia zapisuje uprawnienie przejścia
  (`PermissionCatalog::ORDER_TRANSITIONS`, to samo, które sprawdza `OrderVoter`).
- Ponowna wysyłka faktury e-mailem to komenda `ResendInvoiceByStaff` na `command.bus`: wpis, potem wysyłka.
- Bez wpisu: wiersze importu CSV (ceny i stany, `audited: false`; import ma własny wpis) oraz zapisy seeda (`bySeed`).
  Krok generatora `demo-data:staff-access` i seed treści zapisują wpisy z aktorem `system`.
- Zatwierdzenie importu zapisuje wpis `completed` w transakcji ostatniej partii, z aktorem zatwierdzającym.
