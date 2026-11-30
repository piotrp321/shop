# POST /api/v1/admin/suppliers tylko dla roli `warehouse`: zabezpieczenie i sprawdzenie

Nic nie uruchamiałem i nie zmieniałem plików. Opis wynika z `apps/api/config/packages/security.yaml`,
`apps/api/CLAUDE.md` (sekcja „API”, punkty o autoryzacji i uprawnieniach), `StaffUser`, `StockVoter`, `DeliveryVoter`
oraz testów `AdminRouteAccessTest`, `ReceiveStockEndpointTest` i `DeliveryVoterTest`.

## Co już dostajesz za darmo (nic tu nie dopisujesz)

1. **Firewall `admin`** (`pattern: ^/api/v1/admin(/|$)`) przepuszcza wyłącznie token RS256 realmu `backoffice`:
   sprawdza wystawcę, `aud: backoffice-api`, `exp`, `nbf` i `iat`. Brak tokenu albo token klienta (realm `shop`) daje
   401 z `WWW-Authenticate: Bearer`.
2. **`access_control`**: każda trasa `/api/v1/admin` poza `GET`/`HEAD /admin/me` wymaga `ROLE_STAFF`. `StaffUser`
   nadaje go tylko wtedy, gdy token ma co najmniej jedną rolę z `StaffUser::STAFF_ROLES` (`admin`, `support`,
   `warehouse`, `marketing`; wielkość liter musi się zgadzać). Konto `backoffice` bez roli dostaje 403.

Te dwie warstwy wpuszczają **każdego** pracownika. Ograniczenie do `warehouse` musisz dodać sam, i według zasad
projektu robisz to wyłącznie w voterze modułu.

## Jak to zabezpieczyć

1. **Voter w warstwie Infrastructure modułu**, który ma dostawców (np. `src/Inventory/Infrastructure/Security/`
   albo nowy moduł). Wzór: `StockVoter`:
   - stały atrybut, np. `MANAGE_SUPPLIERS`; `supports()` zwraca true tylko dla niego, więc na inne atrybuty voter
     wstrzymuje się od głosu;
   - `voteOnAttribute()`: `$user instanceof AuthenticatedStaffMember` (kontrakt bezpieczeństwa z
     `Backoffice\Application\Security`, **nie** `StaffUser` z Backoffice Infrastructure; tego pilnuje Deptrac) i
     `[] !== array_intersect(['warehouse'], $user->staffRoles())`. Porównanie ścisłe: `Warehouse` i `ROLE_WAREHOUSE`
     nie przechodzą.
   - Jeśli to nowy moduł, w `deptrac.yaml` dopisz `Backoffice_Application` do zależności jego warstw Infrastructure
     i UI, z komentarzem jak przy `StockVoter`/`PriceVoter`. Reguł Deptraca nie poluzowujesz ponad to.
2. **Kontroler zna tylko nazwę atrybutu.** Stała w kontrolerze (jak `ReceiveStockController::MANAGE_STOCK`) albo klasa
   atrybutów w UI (jak `DeliveryAttributes`), oraz `#[IsGranted('MANAGE_SUPPLIERS')]` na `__invoke`. Żadnego
   `in_array('warehouse', …)` w kontrolerze, handlerze ani domenie.
3. **Autoryzacja przed treścią.** Treść czytaj przez `#[RequiredKeysBody]` (albo `#[MapRequestPayload]`). Oba
   resolvery działają po `#[IsGranted]`, więc pracownik bez prawa dostaje 403, zanim API zacznie oceniać JSON i zwróci
   400, 415 albo 422. Nie czytaj treści w listenerze, który działa przed `IsGranted`.
4. **Aktor z tokena.** Identyfikator pracownika zapisujesz z `#[CurrentUser] AuthenticatedStaffMember`
   (`id()` = `sub`), nigdy z pola treści.
5. **Odpowiedź**: `private, no-store`, jak każda nowa trasa panelu (model zagrożeń w
   `docs/features/admin-features/spec.md`).
6. **OpenAPI**: `#[Security(name: 'backoffice')]` oraz odpowiedzi 401, 403 („tylko magazyn”), 422 i 503.
   Potem `make -C apps/api openapi` i `make api-client`, a zmiany w `openapi-admin.json` i kliencie panelu commitujesz
   razem z API. Bez opisu w OpenAPI trasa łamie `ClosedInputListTest`. Każde pole tekstowe treści (nazwa, NIP, e-mail…)
   dostaje wiersz w `*TextRows.php` (`ClosedTextFieldListTest`).
7. **Panel (Vue)** tylko ukrywa przycisk albo trasę, np. `canManageSuppliers(staff)` obok `orders/permissions.ts`,
   na podstawie `roles` z `/me`, nigdy z dekodowania tokena. To nie jest zabezpieczenie: decyduje API.

## Jak sprawdzić, że działa (TDD: testy przed kodem, najpierw RED)

1. **Test jednostkowy votera** (`tests/Unit/<Moduł>/Security/SupplierVoterTest.php`, wzór `DeliveryVoterTest`),
   z data providerem:
   - `warehouse` → GRANTED; `warehouse` obok innych ról (`['offline_access', 'warehouse']`) → GRANTED;
   - `admin`, `support`, `marketing`, wszystkie trzy naraz → DENIED;
   - `Warehouse`, `WAREHOUSE`, `ROLE_WAREHOUSE` → DENIED (wielkość liter i prefiks);
   - brak ról → DENIED, `CustomerUser` → DENIED, `NullToken` → DENIED;
   - inny atrybut (np. `MANAGE_STOCK`) → ABSTAIN.
2. **Test funkcjonalny endpointu** (`tests/Functional/<Moduł>/CreateSupplierEndpointTest.php`, wzór
   `ReceiveStockEndpointTest::rolesAndStatuses`), z tokenami `TestTokenFactory::staff([...])`:
   - `warehouse` → 201 i dostawca zapisany;
   - `admin`, `support`, `marketing`, `[]` → 403 w formacie problem details (`Brak dostępu.`), **i brak zapisu
     w bazie**, nie tylko sam status;
   - token klienta (`TestTokenFactory::customer()`) i brak tokenu → 401 z `WWW-Authenticate: Bearer`;
   - kolejność: `support` z zepsutym JSON-em (`'{"name": '`) i z treścią bez kluczy → 403, a nie 400 ani 422;
   - aktor zapisany w rekordzie = `TestTokenFactory::STAFF_ID`, nawet gdy treść podsuwa inne `createdBy`/`staffId`
     (pole nieznane albo ignorowane);
   - nagłówek `Cache-Control` zawiera `private` i `no-store`;
   - inne metody na tej ścieżce (`GET`, `PUT`, `DELETE`) → 405, chyba że je też dodajesz, wtedy z własnymi testami ról.
3. **`AdminRouteAccessTest` bez zmian**: bierze trasy z routera, więc nowa trasa sama trafia do sprawdzeń „bez roli
   403, token klienta i brak tokenu 401”. Jeśli przejdzie bez Twojej zmiany, firewall i `ROLE_STAFF` obejmują nową
   trasę. Opcjonalnie dopisz `POST /api/v1/admin/suppliers` do listy znanych tras w
   `testTheRouterListsThePanelRoutes`, żeby test zauważył, gdyby trasa wypadła z routera.
4. **Komendy** (sekwencja dla Ciebie; tu ich nie uruchamiałem):
   - RED: `make -C apps/api test-unit PHPUNIT_ARGS='--filter SupplierVoterTest'` i
     `make -C apps/api test PHPUNIT_ARGS='--filter CreateSupplierEndpointTest'` przed implementacją. Wyniki obu
     przebiegów wpisujesz do raportu.
   - GREEN: te same komendy po implementacji, potem `make -C apps/api test` (także `AdminRouteAccessTest`,
     `ClosedInputListTest` i `ClosedTextFieldListTest`) oraz `make -C apps/api check` (PHPStan, Deptrac, CS Fixer,
     audit). Po zmianie panelu dodatkowo `make -C apps/admin check` i jego testy.
5. **Ręcznie na stosie lokalnym (opcjonalnie)**: w realmie `backoffice` jest konto demo `warehouse` z rolą
   `warehouse` (`infra/keycloak/realms/backoffice.json`). Token pobiera `kc_login.py` (opis w `apps/api/CLAUDE.md`,
   „Autoryzacja”). `POST` jako `warehouse` daje 201, jako `admin` 403.

## Decyzje do potwierdzenia, zanim zaczniesz

- **Czy `admin` też ma mieć dostęp?** Wszystkie votery zapisu w projekcie przepuszczają `admin` (`StockVoter`:
  `['admin', 'warehouse']`, `DeliveryVoter`: tylko `admin`). Polecenie mówi „tylko warehouse”, więc według niego
  `admin` dostaje 403. To nietypowe dla tego projektu: administrator nie mógłby założyć dostawcy. Potwierdź to
  z właścicielem. Jeśli `admin` ma wejść, zmień w obu testach przypadek `admin` na GRANTED/201.
- **Odczyt listy dostawców** (jeśli powstanie `GET`) bez własnego `#[IsGranted]` widzi każda rola personelu, bo samo
  `ROLE_STAFF` wystarczy. Jeśli dane dostawców mają być tylko dla magazynu, `GET` też potrzebuje atrybutu votera.
- **Moduł i specyfikacja**: dostawcy to nowe pojęcie domeny, a w `docs/features/` nie widziałem dla nich specyfikacji.
  Według `CLAUDE.md` najpierw specyfikacja w `docs/features/<funkcja>/` (z wierszem w modelu zagrożeń: „zapis
  dostawcy przez rolę bez prawa → voter przed treścią → test 403 dla każdej innej roli”), plan i Twoja akceptacja.
  Granicę modułu (Inventory czy osobny kontekst) musisz zatwierdzić przed implementacją.
- **`Idempotency-Key`**: projekt wymaga go przy operacjach nieidempotentnych (zamówienie, płatność, przyjęcie
  magazynowe). Zwykły `POST` zakładający dostawcę może zamiast tego dostać unikalność nazwy albo NIP-u (409 przy
  duplikacie, także przy różnicy w wielkości liter). Wybierz jedno z tych rozwiązań w specyfikacji.
