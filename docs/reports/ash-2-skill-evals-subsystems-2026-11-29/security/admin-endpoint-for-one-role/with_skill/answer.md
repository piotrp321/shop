# Zabezpieczenie `POST /api/v1/admin/suppliers` tylko dla roli `warehouse`

Niczego nie uruchamiałem i nie zmieniałem plików. Poniżej opisuję, jak to działa dziś w kodzie (`apps/api/config/packages/security.yaml`, `StaffUser`, `StockVoter`, `AdminRouteAccessTest`, `ReceiveStockEndpointTest`), i co z tego wynika dla nowej trasy.

## Co już chroni trasę, a czego jeszcze nie

1. **Firewall wybiera się po ścieżce.** `^/api/v1/admin(/|$)` przyjmuje tylko token realmu `backoffice` z `aud: backoffice-api` (RS256, sprawdzany wystawca). Brak tokenu, token realmu `shop`, ID token i refresh token kończą się 401. Nie musisz niczego dopisywać, ale trasa musi leżeć pod `/api/v1/admin`. Ścieżka poza `/api/v1` nie ma żadnego firewalla.
2. **`access_control` sam daje trasie `ROLE_STAFF`** przez regułę `^/api/v1/admin(/|$)`. Nie dopisuj dla niej żadnego wpisu, a szczególnie `PUBLIC_ACCESS`.
3. **`ROLE_STAFF` nie wystarczy.** `StaffUser::getRoles()` daje `ROLE_STAFF` każdemu kontu z dowolną rolą personelu (`admin`, `support`, `warehouse`, `marketing`). Trasa oparta tylko na `ROLE_STAFF` jest więc otwarta dla wszystkich czterech ról. To jest klasa SA-32 z audytu. Ograniczenie do jednej roli musi zrobić voter.

## Jak zabezpieczyć (wzór projektu)

- **Voter modułu.** Zgodnie z `apps/api/CLAUDE.md`, „API”, ograniczenie ról jest wyłącznie w voterze modułu, a kontroler zna tylko nazwę atrybutu. Wzór: `src/Inventory/Infrastructure/Security/StockVoter.php`. Dla dostawców byłby to np. `MANAGE_SUPPLIERS` w module, który będzie właścicielem dostawców (pewnie `Inventory`, ale to decyzja o granicach modułu, patrz niżej). Wymagania:
  - `supports()` zwraca true tylko dla tego jednego atrybutu, inne atrybuty dostają ABSTAIN;
  - `voteOnAttribute()` sprawdza `$user instanceof AuthenticatedStaffMember` (kontrakt `Backoffice\Application\Security`, a nie `StaffUser` z infrastruktury Backoffice, żeby Deptrac przeszedł) i `array_intersect(['warehouse'], $user->staffRoles())`;
  - porównanie jest ścisłe i z rozróżnianiem wielkości liter: `Warehouse` albo `WAREHOUSE` nie przechodzą;
  - klient (`CustomerUser`) i `NullToken` dostają DENIED.
- **Kontroler:** `#[IsGranted(self::MANAGE_SUPPLIERS)]` na `__invoke`, nazwa atrybutu jako stała w kontrolerze albo w klasie `*Attributes` w `UI/Http`, tak jak `DeliveryAttributes`. Tożsamość pracownika bierzesz tylko z `#[CurrentUser] AuthenticatedStaffMember`. Gdy zapisujesz autora zmiany, bierzesz `sub` z tokena, nigdy z treści.
- **Kolejność 403 przed walidacją.** Treść czytaj przez `#[RequiredKeysBody]` (albo `#[MapRequestPayload]`), nie ręcznie w kontrolerze przed autoryzacją. `#[IsGranted]` działa wtedy przed odczytem treści, więc `support` z treścią `{"name": ` dostaje 403, a nie 400, 415 ani 422. Dzięki temu rola bez uprawnienia nie poznaje reguł walidacji ani nie sprawdza nimi, czy coś istnieje.
- **OpenAPI** (`openapi-admin.json`): opisz 401, 403, 422 i 503. Po zmianie uruchom `make -C apps/api openapi` i `make api-client`. Nowe pola tekstowe dostają wiersze w `*TextRows.php`. Bez tego `ClosedTextFieldListTest` i `ClosedInputListTest` nie przejdą.
- **CORS:** panel woła API z originu `ADMIN_URL`. Zmieniasz coś tylko wtedy, gdy dodajesz nowy nagłówek żądania, np. `Idempotency-Key`. Wtedy dopisujesz go do `allow_headers` w `nelmio_cors.yaml`.
- **Panel:** ukrycie przycisku dla innych ról to tylko wygoda. Zabezpieczeniem jest status API.

## Ocena skutku, nie nazwy akcji

Sprawdź, czy rola `warehouse` nie osiągnie przez dostawców czegoś, czego dziś nie może, np. wpływu na ceny albo zamówienia. Sprawdź też odwrotnie, czy inna rola nie osiągnie tego samego skutku inną trasą. Jeśli istnieje albo powstanie odczyt dostawców (`GET /api/v1/admin/suppliers`), to ochrona samym `ROLE_STAFF` udostępni dane dostawców (kontakty, NIP-y, osoby) wszystkim rolom. Gdy te dane nie są dla wszystkich, odczyt też potrzebuje atrybutu votera.

## Jak sprawdzić, że działa

### Test jednostkowy votera (TDD: najpierw RED)
Wzór: `tests/Unit/Delivery/Security/DeliveryVoterTest.php`. Macierz:
- `warehouse` oraz `warehouse` wśród innych ról → GRANTED;
- `admin`, `support`, `marketing`, wszystkie trzy naraz, `Warehouse` (inna wielkość liter), brak ról → DENIED;
- klient → DENIED; `NullToken` → DENIED; inny atrybut (np. `MANAGE_STOCK`) → ABSTAIN.

### Test funkcjonalny endpointu
Wzór: `tests/Functional/Inventory/ReceiveStockEndpointTest.php`, z tokenami z `TestTokenFactory`:
- bez tokenu → 401 z `WWW-Authenticate: Bearer`;
- token realmu `shop` (`TestTokenFactory::customer()`) → 401;
- `staff(['support'])`, `['marketing']`, `['admin']`, `['support','marketing']`, `[]` → 403 z problemem `Brak dostępu.`, a w bazie nic nie powstaje;
- `staff(['warehouse'])` → 201 i zapisany autor = `sub` tokena, nawet gdy treść podaje innego autora;
- autoryzacja przed treścią: `staff(['support'])` z uszkodzonym JSON-em → 403, nie 400/422;
- inne metody na tej ścieżce (`GET`, `PUT`, `DELETE`) → 405, a nie przypadkowy zapis.

### Strażnik tras panelu
`tests/Functional/Backoffice/AdminRouteAccessTest.php` bierze trasy z routera, więc obejmie nową trasę bez zmiany testu. Sprawdza 401 bez tokenu i z tokenem klienta oraz 403 dla tokena bez roli. Nie sprawdza ograniczenia do jednej roli, dlatego macierz votera i test funkcjonalny są obowiązkowe. Jeśli `testTheRouterListsThePanelRoutes` ma listę znanych tras, warto dopisać tam `POST /api/v1/admin/suppliers`.

### Próby obejścia, które mają nadal nie działać
Token bez `aud` (klient `admin-cli`), `alg=none`, token w query, ścieżki `//api/v1/admin/suppliers`, `/api/v1/admin/suppliers%2f`, `/index.php/api/v1/admin/suppliers`. Nie musisz pisać ich od nowa, ale po zmianie nie mogą zacząć przechodzić.

### Na działającym stosie (ręcznie, po implementacji)
```
python3 .claude/skills/integration/kc_login.py staff --account warehouse   # spodziewane 201
python3 .claude/skills/integration/kc_login.py staff --account support     # spodziewane 403
python3 .claude/skills/integration/kc_login.py staff --account admin       # spodziewane 403 (o ile nie zdecydujesz inaczej)
```
Z każdym tokenem wysyłasz `curl -X POST .../api/v1/admin/suppliers -H "Authorization: Bearer $T"`, a do tego żądanie bez tokenu (401). Każde konto demo ma jedną rolę, więc „rola bez uprawnienia” to po prostu inne konto. Rolę `warehouse` i konto `warehouse` realm już ma (`infra/keycloak/realms/backoffice.json`), więc realmu i chartu nie zmieniasz.

### Na koniec
Uruchom `make -C apps/api check` i testy API. Potem natywny `/security-review` na gałęzi, a jego znaleziska oceń według powyższego: nie wie on, że `ROLE_STAFF` przepuszcza każdą rolę.

## Decyzje do podjęcia (przed implementacją)

1. **Czy `admin` też ma dostęp?** We wszystkich istniejących voterach (`StockVoter`: `admin` + `warehouse`, `DeliveryVoter`: `admin`) administrator może wszystko. „Tylko `warehouse`” odbiegałoby od tej konwencji i zablokowałoby admina. Trzeba to rozstrzygnąć świadomie i zapisać w specyfikacji. Powyższa macierz zakłada dosłownie „tylko `warehouse`”.
2. **Moduł i agregat dostawcy** (`Inventory` czy nowy kontekst, powiązanie z przyjęciem magazynowym). To decyzja DDD dla właściciela i wpis w `docs/features/<funkcja>/spec.md`.
3. **Dane osobowe:** jeśli dostawca ma osobę kontaktową, e-mail albo telefon, to nowe dane osobowe bez usuwania i retencji (SA-21). Nazwij je w specyfikacji. Nie wpisuj ich do komunikatów wyjątków ani logów.
4. **`Idempotency-Key`:** czy utworzenie dostawcy jest operacją nieidempotentną w rozumieniu projektu (jak przyjęcie magazynowe)? Jeśli tak, potrzebny jest nagłówek, 400/409 i wiersz w teście kontraktu wejścia. Wtedy dopisz go też do CORS.
