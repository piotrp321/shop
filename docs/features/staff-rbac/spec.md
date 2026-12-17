# Role i uprawnienia pracowników (STAFF-RBAC)

## Cel

Pracownik panelu ma tyle dostępu, ile wynika z jego ról i uprawnień indywidualnych, a nie z jednej z czterech ról
zaszytych w kodzie. Właściciel sklepu tworzy role w panelu, przypisuje je pracownikom i widzi, skąd pracownik ma dane
uprawnienie. Keycloak odpowiada za tożsamość (konto, logowanie, hasło, TOTP, sesje), a Shop za uprawnienia biznesowe.

## Decyzje właściciela (2026-12-15)

- **D1, model S.** Keycloak (realm `backoffice`) zna konta, Shop zna role, przypisania i uprawnienia. Shop nie
  kopiuje kont, imion, e-maili ani statusów do PostgreSQL. Ról Shop nie synchronizuje się do Keycloaka, a uprawnień
  biznesowych nie ma w JWT.
- **D2.** Sekcja menu „Pracownicy i uprawnienia” ma pozycje Pracownicy, Role i uprawnienia oraz Zasady logowania
  (przeniesione z System).
- **D3.** Bez grup; dział pracownika to tylko nazwa roli w danych demo.
- **D4.** Superadministrator to rola realmu `admin` nadawana poza panelem (`create-admin` na serwerze, konta `admin`
  i `test-admin` lokalnie). Pozostałe role to zwykłe role biznesowe, a domyślne zakłada seed. Nie ma ról systemowych
  ani ról nieusuwalnych.
- **D5.** Uprawnienia indywidualne tylko rozszerzają dostęp, bez zakazów i bez terminu ważności.
- **D6.** Uprawnienia efektywne to suma ról i uprawnień indywidualnych. Nie ma przełączania aktywnej roli.
- **D7.** Katalog uprawnień jest w kodzie (sekcja „Katalog”); drzewo w panelu tylko go prezentuje.
- **D8.** Zakładanie, edycja, (de)aktywacja kont i zaproszenia e-mail należą do epiku STAFF-ADMIN.
- **D9.** Po dezaktywacji albo wylogowaniu access token działa do wygaśnięcia (≤ 5 min). Odebranie uprawnienia
  w Shop działa od następnego żądania.
- **D10.** Role realmu `support`, `warehouse` i `marketing` usunięte z `infra/keycloak/realms/backoffice.json`.
  W istniejących realmach zostają nieużywane (API ich nie czyta) i nic ich nie czyści.
- **D11.** Topbar pokazuje pierwszą rolę (kolejność alfabetyczna po nazwie) i „+N”, a wszystkie nazwy po
  najechaniu albo rozwinięciu.
- **D12.** Dane demo mają 500 pracowników w działach, bez publicznie znanych haseł i bez osłabienia MFA (sekcja
  „Dane demo”).

## Model

- **Uprawnienie** to klucz z katalogu (`orders.view`). Katalog ma jedno źródło:
  `App\Backoffice\Application\Security\PermissionCatalog`, czyli stałe kluczy, grupy, nazwy, opisy i wymagania.
  Moduły używają stałych w `#[IsGranted]` i `isGranted()`.
- **Rola** (`backoffice_role`): id, nazwa (unikalna bez rozróżniania wielkości liter, 1–80 znaków), opis (do 500),
  `permissions` (tablica kluczy w JSONB), wersja (optimistic locking), czasy utworzenia i zmiany.
- **Przypisanie** (`backoffice_staff_role`: `staff_id`, `role_id`): wiele ról na pracownika. Usunięcie roli usuwa
  jej przypisania (`ON DELETE CASCADE`).
- **Dostęp pracownika** (`backoffice_staff_access`: `staff_id`, `permissions` indywidualne w JSONB, wersja): wiersz
  powstaje przy pierwszej zmianie dostępu pracownika. Wersja chroni przypisania i uprawnienia indywidualne przed
  utratą równoległej zmiany.
- **Historia** to wpisy dziennika zmian (`backoffice_audit_entry`, `docs/features/audit-log/spec.md`) typów zasobu
  `role` i `staff`: kiedy, aktor (id i nazwa z tokenu), przedmiot i jego id, rodzaj zmiany oraz stan przed i po
  w JSON. Wpis zapisuje się w tej samej transakcji co zmiana.
  Dodanie i odebranie członka to zmiana dostępu pracownika (`member_added` z rolą w `after`, `member_removed`
  w `before`), także przy usunięciu roli; historia roli ma jej utworzenie, zmiany i usunięcie.
- Tabele zapisuje i czyta DBAL (`DbalStaffAccessStore`, `DbalStaffPermissionsSource`): odczyt uprawnień to jedno
  zapytanie na żądanie, a zapisy idą pod blokadą doradczą (`apps/api/CLAUDE.md`, „Jawne wyjątki”).
- `staff_id` to `sub` konta realmu `backoffice`. Wiersz Shop bez konta w Keycloaku niczego nie daje, a konto bez
  wierszy nie ma uprawnień.

### Semantyka

- **Zbiór domknięty.** Każdy zapisany zbiór (uprawnienia roli i uprawnienia indywidualne pracownika) zawiera
  wymagania swoich uprawnień (`requires` w katalogu), sprawdzane jedną funkcją `PermissionCatalog::missing()`.
  Niedomknięty zbiór albo nieznany klucz to 422 z polem naruszenia. Panel zaznacza wymagania sam.
- **Uprawnienia efektywne** = suma uprawnień ról pracownika i jego uprawnień indywidualnych, bez dalszych obliczeń
  (suma zbiorów domkniętych jest domknięta). Klucz spoza bieżącego katalogu jest pomijany przy odczycie.
- **Superadministrator** (rola realmu `admin` w tokenie) ma cały katalog bez zapytania do bazy.
- `ROLE_STAFF` (wymagany przez `access_control` na każdej trasie panelu poza `/me`) ma pracownik
  z co najmniej jednym uprawnieniem albo superadministrator.
- Pracownik bez uprawnień czyta tylko świadome wyjątki: `GET /me`, własny awatar (`/profile/avatar`) i własne
  powiadomienia (`/notifications*`). Każda inna trasa panelu ma uprawnienie z katalogu, co sprawdza
  `AdminRouteAccessTest`.

### Wymuszanie w API

- `PermissionVoter` (Backoffice) głosuje tylko przy atrybucie z katalogu **bez obiektu** (`subject === null`) i daje
  dostęp, gdy klucz jest w uprawnieniach efektywnych. Przy obiekcie się wstrzymuje.
- Decyzje zależne od obiektu albo stanu mają własne atrybuty i votery, z którymi `PermissionVoter` się nie pokrywa,
  więc strategia `affirmative` ich nie omija. Przykład: przejście statusu zamówienia (`CHANGE_ORDER_STATUS`
  z `StaffTransition`) sprawdza `OrderVoter`: Ship i Deliver wymagają `orders.fulfil`, Cancel wymaga `orders.cancel`,
  Return wymaga `orders.return`. Strategia głosowania się nie zmienia.
- Ładowanie: `StaffUserProvider` buduje pracownika z tokenu i jednym zapytaniem (port `StaffPermissionsSource`, DBAL)
  czyta role i uprawnienia indywidualne. Wynik żyje w obiekcie `StaffUser` tego żądania, więc kolejne sprawdzenia nie
  wołają SQL ani Keycloaka. Provider nie ma stanu, a tryb worker FrankenPHP nie przenosi uprawnień między żądaniami.
  Publiczne API sklepu (firewall `api`) tego nie woła.
- Eksporty i importy: typ wymaga swojego uprawnienia (`*.export`, `*.import`), także przy odczycie zadania i pliku.
  `system.transfers.view_all` pokazuje zadania innych autorów (lista, szczegóły, pobranie pliku i raportu, audyt)
  tylko w typach, do których pracownik ma uprawnienie. Zmiana cudzego zadania (dosłanie pliku, zatwierdzenie,
  anulowanie, usunięcie) wymaga dodatkowo `system.transfers.manage_all`; bez niego to 403, a odpowiedź zadania ma
  flagę `canManage`, którą panel stosuje do akcji.
- Pulpit, kolejki i powiadomienia sprawdzają te same klucze co ekrany, do których prowadzą.

### Reguła przewagi (eskalacja)

Aktor (pracownik z `staff.roles.manage`, `staff.security.manage` albo `staff.accounts.manage`) zmienia rolę albo pracownika tylko wtedy, gdy
ma **przewagę**:

- **rola:** uprawnienia roli przed zmianą i po niej ⊆ uprawnienia efektywne aktora. Dotyczy tworzenia, edycji,
  usunięcia, dodania i odebrania członka. Edycja (także samej nazwy albo opisu) i usunięcie roli zmieniają dostęp
  wszystkich jej członków, więc wymagają też, żeby uprawnienia efektywne każdego członka poza aktorem ⊆ uprawnienia
  efektywne aktora: rola, do której należy ktoś o szerszym dostępie, jest dla aktora tylko do odczytu
  (`canManage: false`);
- **pracownik:** cel nie jest superadministratorem, nie jest samym aktorem, a jego uprawnienia efektywne przed zmianą
  i po niej ⊆ uprawnienia efektywne aktora. Dotyczy przypisań ról, uprawnień indywidualnych, resetu TOTP i zwolnienia
  z TOTP oraz operacji na koncie (`docs/features/staff-admin/spec.md`: edycja, aktywacja, dezaktywacja, zaproszenie).

Superadministrator ma przewagę zawsze, poza własnym kontem i innym superadministratorem: nikt nie zmienia swoich ról,
uprawnień ani TOTP z panelu. Konto superadministratora panel tylko pokazuje. Brak przewagi daje 403 (odmowa operacji
TOTP zapisuje się w dzienniku bezpieczeństwa jako `failed`). Odpowiedzi ról i dostępu pracownika mają flagę
`canManage`, a lista i karta pracownika flagi `canManageSecurity`, `canManageAccess` i `canManageAccount`; panel stosuje je do
przycisków. Reguła wyklucza nadanie sobie i innym uprawnień, których aktor nie ma, oraz przejęcie konta o szerszym
dostępie przez reset TOTP. Zasady logowania (`PUT /settings/login`) to globalna operacja z osobnym uprawnieniem
`staff.login_policy.manage`: wyłączenie obowiązku TOTP osłabia logowanie wszystkich kont, także o szerszym dostępie
niż aktor, więc reguła przewagi jej nie obejmuje, a uprawnienia nie ma żadna rola domyślna (domyślnie tylko
superadministrator; nadaje się je świadomie rolą albo indywidualnie). Zmiana zapisuje się w dzienniku zmian
(`login_settings`, `updated`).

Odzyskanie dostępu zawsze daje superadministrator, więc nie ma mechanizmu „ostatniego administratora”.

### Współbieżność

Każdy zapis ról i dostępu bierze jedną blokadę doradczą transakcji (`pg_advisory_xact_lock`), więc zapisy idą po kolei,
a reguła przewagi liczy uprawnienia aktora i celu pod tą blokadą (zmiana roli zmienia uprawnienia wszystkich jej
członków, więc blokada wiersza by nie wystarczyła). Zapisy są rzadkie, a odczyty uprawnień jej nie biorą. Zapytania do
Keycloaka (czy cel istnieje, czy jest superadministratorem) idą przed blokadą. Zmiana roli sprawdza wersję z widoku
(`expectedVersion`, 409 przy niezgodności). Zmiana dostępu pracownika (przypisania i uprawnienia indywidualne)
sprawdza wersję wiersza `backoffice_staff_access`. Dodanie albo odebranie członka i usunięcie roli podbijają wersję
dostępu dotkniętych pracowników.

## Katalog

Grupa → klucz: znaczenie (wymaga). Kolumna „domyślne role” pokazuje, które role seeda go mają. Litery: A =
Administrator, O = Obsługa klienta, M = Magazyn, K = Marketing (odpowiedniki dawnych ról `admin`, `support`,
`warehouse`, `marketing`).

| Klucz | Znaczenie | Wymaga | Domyślne role |
|---|---|---|---|
| `catalog.products.view` | Produkty, kategorie, parametry, klasy VAT: podgląd | | A O M K |
| `catalog.products.manage` | Produkty: tworzenie, edycja, zdjęcia, publikacja, parametry filtrowalne | `catalog.products.view` | A K |
| `catalog.products.export` | Produkty: eksport CSV | `catalog.products.view` | A O M K |
| `catalog.products.import` | Produkty: import CSV | `catalog.products.manage` | A K |
| `catalog.categories.manage` | Kategorie: tworzenie, edycja, przenoszenie, usuwanie | `catalog.products.view` | A K |
| `catalog.reviews.moderate` | Opinie: moderacja | | A K |
| `pricing.prices.view` | Ceny i historia cen: podgląd (na ekranach produktów) | `catalog.products.view` | A O M K |
| `pricing.prices.change` | Ceny: zmiana | `pricing.prices.view` | A |
| `pricing.prices.export` | Ceny: eksport CSV | `pricing.prices.view` | A O M K |
| `pricing.prices.import` | Ceny: import CSV | `pricing.prices.change` | A |
| `inventory.stock.view` | Stany, historia, magazyny, przesunięcia, plan kompletacji: podgląd | | A O M K |
| `inventory.stock.change` | Przyjęcia, korekty, przesunięcia | `inventory.stock.view` | A M |
| `inventory.stock.export` | Stany i magazyny: eksport CSV | `inventory.stock.view` | A O M K |
| `inventory.stock.import` | Stany: import CSV | `inventory.stock.change` | A M |
| `inventory.warehouses.manage` | Magazyny: dodawanie, edycja | `inventory.stock.view` | A M |
| `orders.view` | Zamówienia: lista, karta, płatności, notatki wewnętrzne | | A O M |
| `orders.fulfil` | Zamówienia: wysyłka według planu kompletacji, doręczenie, numer przesyłki | `orders.view`, `inventory.stock.view` | A M |
| `orders.cancel` | Zamówienia: anulowanie | `orders.view` | A O |
| `orders.return` | Zamówienia: przyjęcie zwrotu i jego wycena | `orders.view` | A O |
| `orders.restock` | Zamówienia: przyjęcie towaru ze zwrotu na stan wybranego magazynu | `orders.view`, `inventory.stock.view` | A M |
| `orders.pending_payments.view` | Zamówienia oczekujące na płatność | `orders.view` | A O |
| `orders.export` | Zamówienia: eksport CSV | `orders.view` | A O |
| `orders.edit` | Zamówienia: zmiana danych kontaktowych, adresu dostawy, punktu odbioru i danych do faktury przed wysyłką (`docs/features/order-edit/spec.md`) | `orders.view` | A O |
| `returns.view` | Zgłoszenia zwrotów i reklamacji z danymi ich zamówień: podgląd | `orders.view` | A O M |
| `returns.decide` | Zgłoszenia: akceptacja i odrzucenie (akceptacja rejestruje zwrot zamówienia) | `returns.view`, `orders.return` | A O |
| `returns.export` | Zgłoszenia: eksport CSV | `returns.view` | A O |
| `customers.view` | Klienci: lista, karta, zapamiętane dane do faktury | | A O |
| `customers.export` | Klienci: eksport CSV | `customers.view` | A O |
| `finance.invoices.view` | Faktury: lista, karta, PDF, XML, UPO, dokumenty zamówienia | | A O |
| `finance.invoices.manage` | Faktury: korekta nabywcy, ponowienie wysyłki do KSeF | `finance.invoices.view` | A O |
| `finance.refunds.manage` | Zwroty pieniędzy: realizacja zwrotu zamówienia i zwrotu płatności | `orders.view` | A O |
| `finance.refunds.export` | Zwroty płatności: eksport CSV | `finance.refunds.manage` | A O |
| `marketing.promotions.manage` | Promocje, z wyborem kategorii i wariantów z cenami | `catalog.products.view`, `pricing.prices.view` | A K |
| `marketing.promotions.export` | Promocje: eksport CSV | `marketing.promotions.manage` | A K |
| `marketing.discount_codes.manage` | Kody rabatowe | | A K |
| `marketing.discount_codes.export` | Kody rabatowe: eksport CSV | `marketing.discount_codes.manage` | A K |
| `marketing.content.manage` | Treści sklepu, z wyborem kategorii | `catalog.products.view` | A K |
| `reports.sales.view` | Raport sprzedaży i sprzedaż na pulpicie | | A |
| `system.status.view` | Stan systemu na pulpicie | | A |
| `system.shop_settings.manage` | Ustawienia sklepu | | A |
| `system.delivery_methods.view` | Metody dostawy: lista | | A O M |
| `system.delivery_methods.manage` | Metody dostawy: dodawanie, edycja | `system.delivery_methods.view` | A |
| `system.transfers.view_all` | Eksporty i importy innych pracowników: lista, szczegóły, pobieranie (w typach, do których ma uprawnienie) | | A |
| `system.transfers.manage_all` | Eksporty i importy innych pracowników: zatwierdzanie, anulowanie, usuwanie | `system.transfers.view_all` | A |
| `staff.view` | Pracownicy, role i członkowie, historia zmian dostępu: podgląd | | A |
| `staff.accounts.manage` | Konta pracowników: zakładanie, edycja, aktywacja, dezaktywacja, zaproszenia | `staff.view` | A |
| `staff.roles.manage` | Role, przypisania, uprawnienia indywidualne | `staff.view` | A |
| `staff.security.manage` | TOTP pracowników: zwolnienie i reset | `staff.view` | A |
| `staff.login_policy.manage` | Zasady logowania: obowiązek TOTP wszystkich pracowników | `staff.view` | |

Klucz nazywa operację biznesową, a nie trasę. Nowa funkcja panelu używa istniejącego klucza albo dopisuje nowy do
katalogu i do tej tabeli w tym samym PR.

„Wymaga” to odczyt, bez którego operacji nie da się wykonać w panelu: wysyłka i przyjęcie na stan czytają plan
kompletacji i magazyny (`inventory.stock.view`, bez prawa zmiany stanów), karta zgłoszenia czyta jego zamówienie,
promocje i treści wybierają kategorie z drzewa katalogu, a warianty promocji z listy cen. Wymaganie nie daje zarządzania
cudzym modułem: promocje nie wymagają zmiany katalogu ani cen. Role domyślne są zbiorami domkniętymi
(`DefaultStaffRolesTest`), bo seed zapisuje je bez reguły zapisu zbiorów.

## Kontrakt API (`/api/v1/admin`)

- `GET /me`: `id`, `username`, `name`, `email`, `avatar`, `superAdmin`, `roles` (`[{id, name}]`, alfabetycznie po
  nazwie) i `permissions` (klucze efektywne w kolejności katalogu). Superadministrator ma `roles: []` i cały katalog.
- `GET /permissions` (`staff.view`): drzewo katalogu `[{key, label, permissions: [{key, label, description,
  requires}]}]`.
- `GET /roles` (`staff.view`): role z `memberCount`, `permissions`, `version`, `updatedAt` i `canManage`,
  alfabetycznie. `memberCount` liczy tylko członków z kontem w Keycloaku, tak jak lista członków: przypisanie konta
  usuniętego z Keycloaka zostaje w bazie, ale nie jest ani liczone, ani pokazywane.
- `GET /roles/{id}` (`staff.view`): jak element listy, z opisem i `createdAt`.
- `GET /roles/{id}/members` (`staff.view`): członkowie z danymi kont z Keycloaka (`id`, `username`, `firstName`,
  `lastName`, `email`, `enabled`), wyszukiwanie `q`, strona `page` i `perPage` liczone w pamięci.
- `POST /roles`, `PUT /roles/{id}` (`staff.roles.manage`, przewaga): `name`, `description`, `permissions`, przy
  `PUT` także `expectedVersion`. `DELETE /roles/{id}?expectedVersion=` usuwa rolę razem z przypisaniami. Panel przed
  usunięciem pokazuje liczbę członków, którzy ją stracą.
- `POST /roles/{id}/members` (`staffId`), `DELETE /roles/{id}/members/{staffId}` (`staff.roles.manage`, przewaga nad
  rolą i nad pracownikiem): odpowiedź to rola po zmianie; powtórzenie niczego nie zmienia.
- `GET /staff/{id}/access` (`staff.view`): `superAdmin`, `roles`, `permissions` (indywidualne), `effective`
  (`[{key, sources: [{type: role|direct|superadmin, roleId?, roleName?}]}]`), `version`, `canManage`.
- `PUT /staff/{id}/access` (`staff.roles.manage`, przewaga): `roleIds`, `permissions`, `expectedVersion`.
- `GET /roles/{id}/history`, `GET /staff/{id}/history` (`staff.view`): zmiany od najnowszej, po 20, kursor `before`
  (id ostatniej zmiany strony, `nextCursor`).
- `GET /staff`, `GET /staff/{id}` (`staff.view`): konta z Keycloaka; zamiast ról realmu mają `superAdmin` i `roles`
  (`[{id, name}]`) z jednego zapytania dla całej strony, `avatar` oraz `canManageSecurity`, `canManageAccess`
  i `canManageAccount`; lista ma filtry i sortowanie (`docs/features/staff-admin/spec.md`).
- Konta pracowników (`staff.accounts.manage`): `POST /staff`, `PUT /staff/{id}`, `POST /staff/{id}/deactivate`,
  `/activate`, `/invitation` (`docs/features/staff-admin/spec.md`).
- Operacje TOTP pracownika (`staff.security.manage`) i zasady logowania (`GET`/`PUT /settings/login`,
  `staff.login_policy.manage`).
- Odpowiedzi z akcjami mają flagi możliwości liczone w API. Panel nie zna reguł: ukrywa to, czego `/me`
  i flagi nie pozwalają, a 403 obsługuje jak dotąd.

## Dane demo

- Seed (`backoffice:seed-demo`, ostatni w `bin/seed-demo`) czyści tabele ról, przypisań, dostępu i historii, zakłada
  role domyślne (`DefaultStaffRoles`: Administrator, Obsługa klienta, Magazyn, Marketing, Zarząd, Finanse, Redaktor
  katalogu; stałe id) i przypisuje je kontom realmu `backoffice` po nazwie
  użytkownika: `support`/`test-support` dostają Obsługę klienta, `warehouse`/`test-warehouse` Magazyn,
  `marketing`/`test-marketing` Marketing. `admin` i `test-admin` są superadministratorami (rola realmu `admin`).
- Generator zapisuje przypisania i uprawnienia indywidualne 500 pracowników (id z `DemoUuid`, jak konta z
  `demo-data:accounts`) do ról seeda, wyszukanych po nazwie. Działy: administratorzy, zarząd, finanse, obsługa,
  magazyny, katalog, marketing. Aktorzy historii (ceny, statusy, moderacja) są wybierani według uprawnienia
  potrzebnego do danej operacji.
- Konta generatora nie mają haseł, TOTP ani adresów e-mail: realm `backoffice` pozwala na reset hasła ze strony
  logowania, a bez adresu nie ma dokąd wysłać linku (powód i sprawdzenie bez wysyłki: `docs/features/demo-data/spec.md`,
  „E-mail kont pracowników: brak”). Konta bez przypisań nie mają dostępu.
- Po regeneracji (`accounts`, `generate`, `seed`) konta testowe i demo mają uprawnienia swoich ról, a
  superadministrator zachowuje dostęp z roli realmu.

## Panel

- `/me` ładowany raz: `can(key)` steruje menu, trasami, akcjami i kolejkami pulpitu. Po 403 panel odświeża `/me`.
- Role i uprawnienia według Paces Minimal (apps-users-roles, apps-users-role-details, apps-users-permissions,
  plugins-tree-view): karty ról, szczegóły z członkami, formularz z drzewem checkboxów (zaznaczanie gałęzi, stan
  częściowy, wymagania zaznaczane automatycznie, uprawnienia bez przewagi wyłączone), historia.
- Karta pracownika: role, uprawnienia indywidualne, uprawnienia efektywne z pochodzeniem, historia.
- Topbar: imię, pierwsza rola i „+N” (D11); superadministrator ma etykietę „Superadministrator”.
- Ekran czyta tylko grupy danych, do których pracownik ma uprawnienie, i nie pokazuje braku uprawnienia jako braku
  danych. Ceny i stany wariantów na karcie i w formularzu produktu to dwie niezależne grupy (`pricing.prices.view`,
  `inventory.stock.view`): bez jednej znika jej kolumna, akcje i ostrzeżenie „Bez ceny”, a karta nazywa się „Ceny”
  albo „Stany”. Kto zmienia tylko ceny albo stany, otwiera formularz produktu przyciskiem „Zmień ceny”, „Zmień stany”
  albo „Zmień ceny i stany”; dane produktu są wtedy tylko do odczytu.
- Dane kontekstowe innego modułu zostają (nazwa produktu w linii zamówienia, numer zgłoszenia, numer zamówienia
  faktury, zapamiętane dane do faktury na karcie klienta), a link do ekranu tego modułu jest tylko z uprawnieniem do
  niego. Sekcja z listą innego modułu (zamówienia i zgłoszenia klienta, faktury) jest tylko z jego uprawnieniem i bez
  niego nie jest pobierana; plan kompletacji tylko z `inventory.stock.view`, filtr „Dostawa” listy zamówień tylko
  z `system.delivery_methods.view`.
