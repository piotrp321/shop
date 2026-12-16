# Konta pracowników w panelu (STAFF-ADMIN)

## Cel

Pracownik z uprawnieniem `staff.accounts.manage` zakłada konto nowego pracownika z zaproszeniem e-mail, poprawia jego
imię, nazwisko i e-mail, dezaktywuje je i aktywuje z powrotem, a lista pracowników pozwala znaleźć konto po roli,
statusie i stanie TOTP. Model ról i uprawnień jest w `docs/features/staff-rbac/spec.md`; ten epik zmienia tylko konta
w Keycloaku i ekrany, nie reguły autoryzacji.

## Decyzje właściciela

- **D1 (model S).** Keycloak zna konta, hasła, TOTP, sesje i `enabled`; Shop zna role, przypisania i historię zmian
  dostępu. Żadnej kopii kont, imion, nazwisk, e-maili ani statusów w PostgreSQL, także w historii.
- **D4.** Superadministratora (rola realmu `admin`) panel nie tworzy, nie edytuje i nie dezaktywuje
  (`create-admin`, `otp-reset` bez zmian). Nie ma ról systemowych, ról nieusuwalnych ani mechanizmu „ostatniego
  administratora”.
- **D6.** Nie ma przełączania aktywnej roli.
- **D8.** Zakładanie i edycja kont, aktywacja, dezaktywacja i zaproszenia e-mail są w panelu. Usuwania kont nie ma
  (historia działań zostaje).
- **D9.** Dezaktywacja to `enabled=false` w Keycloaku i zakończenie sesji konta; wydany token dostępu działa do
  wygaśnięcia (≤ 5 min). Przypisania ról zostają, Shop nie ma flagi aktywności.
- **D12.** Dane demo nie mają e-maili ani haseł (`docs/features/demo-data/spec.md`, „E-mail kont pracowników: brak”).
- Zaproszenie to wyłącznie natywny mechanizm Keycloaka (`execute-actions-email` z `UPDATE_PASSWORD`); TOTP konfiguruje
  przepływ logowania według globalnej polityki (`docs/features/admin-totp/spec.md`, T2), bez własnych tokenów zaproszeń.

## Wymagania

| # | Wymaganie | Sprawdzenie |
|---|---|---|
| A1 | `staff.accounts.manage` (grupa Pracownicy, wymaga `staff.view`) daje zakładanie, edycję, (de)aktywację i ponowne zaproszenie; rola Administrator seeda je ma | `DefaultStaffRolesTest`, `AdminRouteAccessTest` |
| A2 | Każda operacja na istniejącym koncie wymaga przewagi (`StaffDominance`): cel nie jest superadministratorem ani aktorem, jego uprawnienia efektywne ⊆ uprawnienia aktora; brak przewagi to 403 | testy funkcjonalne |
| A3 | Zakładanie: login, imię, nazwisko, e-mail, role i uprawnienia indywidualne; nadawany zestaw (suma ról i uprawnień) ⊆ uprawnienia aktora, inaczej 403; role i uprawnienia wymagają też `staff.roles.manage` | testy funkcjonalne |
| A4 | Istniejący login albo e-mail (bez względu na wielkość liter) daje 409 z typem problemu wskazującym pole (`staff-username-taken`, `staff-email-taken`) i nie zmienia istniejącego konta ani jego dostępu | test integracyjny na tymczasowym realmie, test funkcjonalny |
| A5 | Najpierw znacznik rozpoczęcia w bazie, potem konto w Keycloaku, potem przypisania w bazie, na końcu zaproszenie; błąd zostawia konto bez uprawnień (fail closed), a do ukończenia tworzenia żadna inna operacja (dane, status, zaproszenie, TOTP, dostęp, członkostwo w roli) go nie zmienia: 404 | testy funkcjonalne z awarią zaproszenia |
| A6 | Ponowienie z tym samym `Idempotency-Key` tego samego aktora kończy zakładanie tego samego konta bez powtarzania wykonanych kroków i ponownie sprawdza regułę przewagi i `staff.roles.manage`; równoległe identyczne żądania nie dają fałszywego 409 zajętego loginu ani e-maila; ten sam klucz z innymi danymi to 409 bez danych konta, także po częściowej awarii; inny klucz z tym samym loginem to 409 | testy funkcjonalne, test współbieżności na tymczasowym realmie |
| A7 | Edycja zmienia imię, nazwisko i e-mail; login jest niezmienny | testy funkcjonalne |
| A8 | Dezaktywacja: `enabled=false` i koniec sesji konta; aktywacja: `enabled=true`; przypisania zostają; powtórzenie niczego nie psuje, a po nieudanym wylogowaniu kończy sesje i zapisuje historię dezaktywacji raz | test integracyjny (sesje zakończone), testy funkcjonalne |
| A9 | Ponowne zaproszenie wysyła e-mail z `UPDATE_PASSWORD` kontu aktywnemu z adresem e-mail; konto nieaktywne albo bez adresu to 409 z polskim komunikatem | testy funkcjonalne, Mailpit w QA |
| A10 | Każda zmiana konta ma wpis audytu (`AuditTrail`, zasób `staff`, `docs/features/audit-log/spec.md`) bez danych osobowych, a operacja Keycloaka wpis `StaffSecurityLog` | testy funkcjonalne |
| A11 | Błędy wejścia to 4xx z polem naruszenia i polskim komunikatem; znaki sterujące, same białe znaki Unicode i złe typy odrzucone | testy zgodności wejścia |
| A12 | Lista: filtry rola, status, TOTP; wyszukiwanie po loginie, imieniu, nazwisku i e-mailu; sortowanie po nazwisku i loginie; paginacja; bez wywołań Keycloaka na każde konto | testy funkcjonalne, pomiar na 500 kontach |
| A13 | Panel pokazuje akcje konta według flagi API `canManageAccount`, a „Dodaj pracownika” według uprawnień z `/me`; nie liczy przewagi sam | Vitest |
| A14 | Ekrany według Paces Minimal (`apps-users-roles` tabela, formularz), 1280, 768 i 375 px | QA na zrzutach |

## Uprawnienie

`staff.accounts.manage`: „Konta pracowników”, „Zakładanie, edycja, aktywacja i dezaktywacja kont oraz zaproszenia,
wobec kont o węższym dostępie”; wymaga `staff.view`. Role i uprawnienia nadawane przy zakładaniu wymagają dodatkowo
`staff.roles.manage` (bez niego formularz zakłada konto bez dostępu, a role nadaje potem ktoś, kto nimi zarządza;
decyzja właściciela z 2026-12-16).

## Kontrakt API (`/api/v1/admin`)

- `POST /staff` (`staff.accounts.manage`), nagłówek `Idempotency-Key` (wymagany, 1–100 znaków `A-Za-z0-9._:-`, jak
  w zamówieniach): `username`, `firstName`, `lastName`, `email`, `roleIds`, `permissions` (wszystkie klucze wymagane,
  listy mogą być puste). Odpowiedź 201 z kontem (`StaffAccountResponse`) i nagłówkiem `Location`, gdy to żądanie
  założyło konto w Keycloaku; powtórzenie z tym samym kluczem i treścią (także kończące tworzenie po częściowej
  awarii): 200 z tym samym kontem.
- `PUT /staff/{id}` (`staff.accounts.manage`, przewaga): `firstName`, `lastName`, `email` (`null` usuwa adres). Odpowiedź:
  konto po zmianie.
- `POST /staff/{id}/deactivate`, `POST /staff/{id}/activate`, `POST /staff/{id}/invitation`
  (`staff.accounts.manage`, przewaga): konto po operacji; powtórzenie (de)aktywacji niczego nie zmienia.
- `GET /staff`: parametry `q`, `roleId`, `status` (`active`|`inactive`), `totp` (`configured`|`missing`|`exempt`),
  `sort` (`lastName`|`-lastName`|`username`|`-username`, domyślnie `lastName`), `page`, `perPage`.
- `StaffAccountResponse` dostaje `avatar` (adres miniatury z profilu albo `null`) i `canManageAccount`. Flagi
  `canManageAccount`, `canManageAccess`, `canManageSecurity` konta i `canManage` dostępu są fałszywe dla konta
  z nieukończonym tworzeniem (jedno zapytanie o znaczniki na stronę listy), bo jego operacje dają 404.
- Kody: 400 zły parametr listy albo brak lub zły `Idempotency-Key`, 403 brak uprawnienia albo przewagi, 404 nieznane
  konto, 409 login albo e-mail zajęty, ten sam klucz z inną treścią (bez danych konta), konto nieaktywne albo bez
  e-maila przy zaproszeniu, 422 błędne pole, 503 Keycloak albo poczta nie odpowiada (ponowienie jest bezpieczne).
  Rola filtra w złym formacie to 400, nieistniejąca daje pustą listę (jak każdy filtr bez wyników).

### Walidacja

- Login: 3–50 znaków `a-z`, `0-9`, `.`, `_`, `-`, zaczyna się literą albo cyfrą, bez prefiksu `service-account-`.
  Wielkie litery są zamieniane na małe (Keycloak i tak zapisuje login małymi literami), więc `Jan.Nowak` i `jan.nowak`
  to ten sam login.
- Imię i nazwisko: 1–100 znaków po normalizacji `Text` (polskie litery tak, znaki sterujące i niewidoczne nie), bez
  znaków, które odrzuca profil użytkownika Keycloaka (`<>&"$%!#?§;*~/\|^=[]{}()`).
- E-mail: do 254 znaków, `local@domena` z kropką w domenie, zapisywany małymi literami.
- Role: istniejące id (nieznane → 422 `roleIds`); uprawnienia: zbiór domknięty z katalogu (`PermissionCatalog::missing`).

## Zakładanie konta

1. Kontroler sprawdza `staff.accounts.manage`, przy niepustych rolach albo uprawnieniach także `staff.roles.manage`,
   i wysyła dwie komendy, każdą we własnej transakcji: `StartStaffAccountCreation`, potem `CreateStaffAccount`.
2. Id konta = UUID v5 z (`sub` aktora, `Idempotency-Key`). Nikt inny nie wyliczy tego id, więc ponowienie nie może
   przejąć cudzego konta. Odcisk żądania to SHA-256 z loginu i e-maila małymi literami, imienia, nazwiska oraz
   posortowanych ról i uprawnień bez powtórzeń.
3. Start (bez wywołań zmieniających Keycloak): uprawnienie aktora (także przed powtórzeniem), potem odczyt znacznika
   `backoffice_staff_creation` (id konta, odcisk, `started_at`, `completed_at`). Bez znacznika: role istnieją, nadawany
   zestaw mieści się w uprawnieniach aktora, login albo e-mail zajęty przez inne konto niż konto tego klucza (wyszukanie
   dokładne, bez wielkości liter) → 409,
   potem `INSERT … ON CONFLICT DO NOTHING` znacznika z odciskiem (jawny wyjątek od persystencji przez rekordy, jak
   reszta dostępu pracowników). Odcisk znacznika różny od żądania → 409 (`about:blank`), także po częściowej awarii,
   bo znacznik jest zatwierdzony przed kontem w Keycloaku. Login i e-mail sprawdza tylko pierwsze żądanie klucza: po
   starcie konto tego klucza samo je zajmuje, więc równoległe i ponowione żądania nie dostają fałszywego 409.
4. Tworzenie z ukończonym znacznikiem nic nie robi. Bez konta o tym id: założenie przez `partialImport`
   z `ifResourceExists: FAIL` (jedyna droga, w której Keycloak przyjmuje id z zewnątrz; ten sam mechanizm co
   `demo-data:accounts`): `enabled`, bez poświadczeń, `emailVerified: false`, wymagana akcja `UPDATE_PASSWORD`.
   Konflikt, po którym konta tego id nie ma, to zajęcie loginu albo e-maila między startem a założeniem → 409;
   konflikt z kontem tego id to równoległe identyczne żądanie, które założyło je pierwsze.
5. W transakcji bazy pod blokadą zmian dostępu: znacznik ponownie (z równoległych identycznych żądań kończy tylko
   pierwsze), uprawnienia aktora i reguła przewagi ponownie, przypisania i uprawnienia indywidualne
   (`backoffice_staff_access`), wpis audytu `account_created` i `completed_at` znacznika.
6. Na końcu tej transakcji zaproszenie: `execute-actions-email` z `UPDATE_PASSWORD`, link ważny 12 godzin (jak
   `create-admin`). Błąd wysyłki wycofuje zapis dostępu i ukończenie, więc zaproszenie dostaje tylko konto z zapisanym
   dostępem. Wysyłka nie ma gwarancji exactly-once: brak odpowiedzi Keycloaka po wysłaniu e-maila daje 503,
   a ponowienie wysyła drugie zaproszenie z nowym linkiem.

Awaria po kroku 4 zostawia w Keycloaku konto bez uprawnień w Shop (panel go nie wpuszcza: `ROLE_STAFF` wymaga choć
jednego uprawnienia), a ponowienie tym samym kluczem kończy pracę. Do ukończenia tworzenia konto jest poza zasięgiem
innych operacji: `StaffDominance::assert` (edycja, (de)aktywacja, zaproszenie, TOTP) i `AccessCommands` (dostęp,
członkostwo w roli) pod blokadą zmian dostępu odpowiadają 404 dla konta z nieukończonym znacznikiem. Bez tego konto bez
uprawnień ulegałoby przewadze każdego pracownika z `staff.accounts.manage`, który mógłby zmienić jego adres, przyjąć
zaproszenie albo nadać mu role przed ponowieniem twórcy. Konta spoza panelu (seed, `create-admin`) nie mają znacznika
i nie są nim objęte. Panel generuje klucz raz na formularz i ponawia nim. Konto, którego twórca nie ponowi, zostaje
nieukończone: nie loguje się do panelu, zajmuje login i e-mail; usuwa je superadministrator w konsoli Keycloaka (znacznik
bez konta nikogo nie blokuje).

`partialImport` pomija walidację profilu użytkownika Keycloaka, więc API waliduje pola samo (sekcja „Walidacja”) według
reguł nie słabszych od profilu. Wymaga `manage-realm`, które konto usługi `backoffice-api` już ma (globalne TOTP), więc
Job `keycloak-config` i chart się nie zmieniają.

## Operacje na koncie

- Edycja: odczyt pełnej reprezentacji, zmiana `firstName`, `lastName`, `email` (zmiana adresu ustawia
  `emailVerified: false`), zapis całości; adres zajęty → 409.
- Dezaktywacja: dwie komendy, każda we własnej transakcji. `ChangeStaffAccountStatus` ustawia `enabled=false`
  i zapisuje historię; po jej zatwierdzeniu `EndStaffAccountSessions` woła `POST /users/{id}/logout` (także przy koncie
  już wyłączonym). Nieudane wylogowanie daje 503, ale wpis dezaktywacji zostaje bez ponowienia; ponowienie kończy sesje
  bez drugiego wpisu. Aktywacja: `enabled=true`. Wpis audytu powstaje, gdy zmienia się stan w Keycloaku albo
  ostatni zapisany w historii (konto bez wpisu jest aktywne), więc zmiana w Keycloaku, po której transakcja się nie
  zatwierdziła, trafia do historii przy ponowieniu. Konto wyłączone poza panelem, bez wpisu, dostaje przy pierwszej
  dezaktywacji z panelu wpis `account_deactivated`.
- Zaproszenie ponownie: `execute-actions-email` (`UPDATE_PASSWORD`, 12 h). Konto z hasłem dostaje ten sam link, który
  ustawia nowe hasło.
- Każda operacja: `StaffDominance::assert(aktor, cel, staff.accounts.manage)` (pod blokadą zmian dostępu: znacznik
  tworzenia, odczyt konta z Keycloaka i przewaga), potem Keycloak, potem wpis `AuditTrail` w tej samej transakcji (operacja bez zmiany woła `noChange()`); wpis `StaffSecurityLog`
  (`create_account`, `update_account`, `deactivate_account`, `end_sessions`, `activate_account`, `send_invitation`).
- Historia: `account_created` (`after`: role i uprawnienia), `account_updated` (`after.fields`: nazwy zmienionych pól),
  `account_deactivated`, `account_activated`, `invitation_sent`; bez imion, nazwisk i adresów (D1).

## Lista pracowników

- Konta czytane z Keycloaka w całości stronami po 100 (pełna reprezentacja z `totp`), plus superadministratorzy, konta
  z `totp-exempt` i grupa kont testowych (po jednym wywołaniu na stronę 100), plus jedno zapytanie SQL ról i uprawnień
  wszystkich kont, plus jedno zapytanie awatarów strony. Filtr, wyszukiwanie, sortowanie i paginacja w pamięci, bez
  wywołań na każde konto (dziś jedno wywołanie ról realmu na konto strony).
- Ograniczenie skali: koszt rośnie liniowo z liczbą kont realmu; pomiar przy 500 kontach w sekcji „Pomiar”. Lista ról
  członków (`GET /roles/{id}/members`) działa tak samo od STAFF-RBAC.

## Panel

- Lista według `apps-users-roles` (tabela): kolumny Pracownik (avatar, imię i nazwisko, login), E-mail, Role
  (plakietki, „+N”), TOTP, Status, Akcje (podgląd, edycja, dezaktywacja/aktywacja według `canManageAccount`); „Filter
  By”: Rola, Status, TOTP; wyszukiwanie; sortowanie; paginacja; „Dodaj pracownika” z `staff.accounts.manage`.
- „Dodaj pracownika”: strona formularza (`FormSection`), sekcje Konto (login, imię, nazwisko, e-mail) i Role
  i uprawnienia (z `staff.roles.manage`; role i drzewo uprawnień indywidualnych jak na karcie); `useFormSafety`; po
  zapisie karta nowego konta.
- Karta: sekcja Konto z edycją (formularz w miejscu), „Wyślij zaproszenie ponownie”, dezaktywacją i aktywacją
  w `ConfirmDialog` opisującym skutek (wylogowanie, token do 5 minut, przypisania zostają).

## Pomiar

Lokalnie, 2026-12-16, realm `backoffice` z 512 kontami danych demo, 12 żądań na wariant (pierwsze dwa pominięte), host
obciążony innymi stosami (110 kontenerów), więc wynik jest porównawczy, nie dowodem budżetu:

| `GET /api/v1/admin/staff` | mediana | maks. |
| --- | --- | --- |
| bez filtrów (strona 1, 25 kont) | 33 ms | 52 ms |
| `page=10` | 29 ms | 48 ms |
| `sort=-username` | 27 ms | 33 ms |
| `status=inactive` | 25 ms | 28 ms |
| `totp=missing` | 26 ms | 30 ms |
| `roleId=…` | 25 ms | 27 ms |
| `q=zofia` | 27 ms | 44 ms |
| `roleId`, `status`, `totp` i `sort=-lastName` razem | 31 ms | 51 ms |
