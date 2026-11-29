# Trasa BFF „dodaj do listy życzeń”: jak ją zbudować i przetestować

Niczego nie uruchamiałem i nie zmieniłem żadnego pliku. Opis opieram na kodzie koszyka (`app/api/cart/items/route.ts`, `src/cart/bff.ts`, `src/cart/responses.ts`, `src/cart/json-body.ts`), kasy (`src/checkout/bff.ts`, `src/checkout/client-ip.ts`), historii zamówień (`src/account/orders-bff.ts`) i ich testach.

## 0. Co trzeba zrobić, zanim powstanie trasa

- **Listy życzeń nie ma w `docs/vision.md` ani w `docs/features/`.** Endpointu nie ma też w `apps/api/openapi.json`. Według `CLAUDE.md` to funkcja, nie drobna poprawka. Najpierw potrzebne są spec w `docs/features/wishlist/spec.md`, plan i akceptacja.
- Kolejność prac:
  1. Endpoint w API (np. `POST /api/v1/me/wishlist/items`).
  2. `make -C apps/api openapi`, potem `make api-client`, żeby trasa miała typy z `src/api/schema.d.ts`. Typów odpowiedzi nie piszemy ręcznie.
  3. Dopiero wtedy BFF sklepu.
- Wszystko trafia w jednym PR razem z wygenerowanymi klientami.

## 1. Pliki

| Plik | Rola |
|---|---|
| `app/api/wishlist/items/route.ts` | Cienki handler, jak `app/api/cart/items/route.ts`: tylko kontrole żądania i wywołanie funkcji BFF. |
| `src/wishlist/api.ts` | Wywołanie wygenerowanego klienta (`client.POST("/api/v1/me/wishlist/items", { cache: "no-store", body: { … } })`) i mapowanie na `ApiResult<T>`. Funkcję `result()` z `src/cart/api.ts` (detail, pierwsza `violation`, `retryAfter` przy 429) lepiej wynieść do wspólnego modułu, niż kopiować. |
| `src/wishlist/bff.ts` | `runWishlistAdd(request, deps)`: sesja, token, wywołanie API, mapowanie odpowiedzi. |
| `src/api/client.ts` | `addToWishlist(...)` dla przeglądarki. Tylko ten plik może wołać `fetch` (ESLint `no-restricted-globals`/`no-restricted-properties`). Według `apps/store/CLAUDE.md` to też jedyne miejsce wywołań tras BFF z przeglądarki. |
| `src/wishlist/test-support.ts` (albo reużycie `src/account/test-support.ts`) | Dublery do testów. |

**Zależności.** Wzór to `AccountDeps` z `orders-bff.ts`: `type WishlistDeps = Pick<AuthDeps, "config" | "sessions" | "freshAccessToken" | "api">`. Handler owijamy w `withAuthDeps`, jak `/api/account/orders`. Brak konfiguracji daje wtedy 503 z `private, no-store` zamiast gołego 500 Nexta.

`withCartDeps` też by zadziałał (kasa go używa), ale nazwa i `getCartDeps` należą do koszyka. Wybór zostawiam do decyzji; ja wybrałbym `withAuthDeps`.

## 2. Przebieg handlera (kolejność ma znaczenie)

```ts
// app/api/wishlist/items/route.ts
export const POST = withAuthDeps((request, deps) => runWishlistAdd(request, deps));
```

W `runWishlistAdd`:

1. **Owinięcie klienta API w `forwardingClientIp`.** Tak jak w `runCartCommand` i `runCheckout`: `const deps = { ...raw, api: (t) => forwardingClientIp(raw.api(t), request) }`. Dzięki temu limity API liczą się per klient, a nie per sklep.
2. **CSRF.** `refuseForeignWrite(request, deps.config.storeUrl, true)` z `src/cart/bff.ts`. `Origin` różny od `STORE_URL` albo `Content-Type` inny niż `application/json` daje 403 `{}` bez wywołania API.
3. **Ciało.** `readJsonObject(request)`:
   - powyżej `MAX_JSON_BODY_BYTES` (16 KiB) zwraca gotowe 413 „Treść żądania jest za duża.”;
   - nie-obiekt JSON daje `null`, czyli `invalidBody()`, 422 „Nieprawidłowe dane.”.
4. **Kształt ciała.** Sprawdzamy tylko typy (np. `typeof body.productId === "string"`). Dalej idą wyłącznie pola kontraktu, w stylu `pickFields` z kasy. Nadmiarowe pola przeglądarki są pomijane, jak `extra: "dropped"` w teście koszyka. Identyfikator spoza UUID (`isUuid` z `src/cart/cookies.ts`) może dostać 4xx bez API; którą odpowiedź wybrać, opisuje decyzja D3. Resztę walidacji robi API.
5. **Sesja, jak w `withSession` z `orders-bff.ts`.**
   - brak ciasteczka sesji: 401 bez API;
   - podrobione ciasteczko (`readSignedValue` daje `null`): 401 i `clearSessionCookie`;
   - `freshAccessToken(sessionId)` zwraca `null`: `sessions.delete` i 401 z wyczyszczonym ciasteczkiem;
   - API odpowiada 401: to samo.
6. **Wywołanie API** z tokenem sesji (`deps.api(accessToken)`). Bez scalania koszyka gościa: `mergeGuestCart` należy do operacji koszyka i lista życzeń go nie woła.
7. **Mapowanie odpowiedzi**, jak `toOutcome` w koszyku:
   - 200/201 z danymi API;
   - 404/409/422 z `{ detail }` API, z `violations`, jeśli UI ma je pokazać przy polu;
   - 429 z `{ detail }` i `Retry-After` (`withRetryAfter` z `src/checkout/api.ts`);
   - 401 kończy sesję;
   - 400/415 z API to błąd BFF, więc `console.error` i 503;
   - wyjątek (sieć, Redis, Keycloak) daje `logFailure(...)` i 503, a sesja zostaje.
8. **Nagłówki.** Każda odpowiedź `private, no-store`, przez `json()` albo `noStore()` z `src/auth/responses.ts`.

Kolejność kroków jest celowa: odrzucenia CSRF i ciała nie dotykają Redisa ani API.

**Czego nie robić:**
- nie logować obiektów błędów openid-client (tylko `logFailure`);
- nie logować tokenów ani `sub`;
- nie liczyć niczego na froncie;
- nie zgadywać przyczyny 404 po tekście `detail`.

## 3. Funkcja przeglądarki w `src/api/client.ts`

- Wzór to `callCart`: `fetch(path, { method: "POST", credentials: "same-origin", cache: "no-store", headers: { "Content-Type": "application/json" }, body })`.
- Funkcja nigdy nie odrzuca obietnicy. Wynik jest unią, np. `{ status: "ok", data } | { status: "unauthorized" | "not_found" | "conflict" | "rate_limited" | "failed"; detail? }`.
- Kolejka zapisów i blokada Web Locks (`queueWrite`/`underCartLock`) są w koszyku po to, żeby dwa pierwsze dodania gościa nie utworzyły dwóch koszyków. Lista zalogowanego klienta nie tworzy zasobu po ciasteczku, więc kolejki prawdopodobnie nie potrzebuje. Decyzja D4: zależy od tego, czy endpoint API jest idempotentny.
- Przycisk to Client Component (np. `src/wishlist/AddToWishlistButton.tsx`). HTML strony produktu jest z ISR i nie zależy od sesji, więc stan „zalogowany / na liście” przycisk ładuje w przeglądarce (`/auth/session`), nigdy na serwerze strony.

## 4. Testy (Vitest, jednostkowe, bez usług)

### `app/api/wishlist/items/route.test.ts`

Wzór to `app/api/cart/items/route.test.ts` i `app/api/account/orders/route.test.ts`:
- `vi.mock("@/auth/deps", () => ({ getAuthDeps: vi.fn() }))`;
- w `beforeEach` `mockResolvedValue(setup.deps)` i wyciszenie `console.error`;
- `setup` to dubler z fałszywą siecią API, która zapisuje każde wywołanie (metoda, ścieżka, `authorization`, ciało, `clientIp`) i rzuca „Unexpected API call” przy wywołaniu bez odpowiedzi. Można rozszerzyć `accountTestDeps` o `body` i `clientIp` albo zrobić odpowiednik `cartTestDeps`;
- żądania budujemy jak `cartRequest(...)` z `src/cart/test-support.ts`: domyślne `Origin` = `testConfig.storeUrl` i `Content-Type: application/json`, sesja przez `sessionData()` i `sessionCookie(id)`.

Przypadki:

1. **Kontrole żądania (`it.each`): 403, `private, no-store`, brak `set-cookie`, `calls` puste.** Wejścia:
   - bez `Origin`;
   - obcy origin;
   - ten sam host na innym porcie;
   - bez `Content-Type`;
   - `application/x-www-form-urlencoded`;
   - `text/plain`.

   Do tego `application/json; charset=utf-8` przechodzi.
2. **Ciało: 422 bez API.** Wejścia:
   - nie-JSON;
   - tablica;
   - `null`;
   - brak pola;
   - pole złego typu.

   Do tego id spoza UUID (zależnie od decyzji D3) i nadmiarowe pole, które nie dociera do API (`calls[0].body` równe samemu kontraktowi).
3. **Sesja:**
   - bez ciasteczka: 401 i `calls` puste;
   - podrobione ciasteczko: 401 i wyczyszczone ciasteczko;
   - `freshAccessToken` zwraca `null`: 401, sesja usunięta z magazynu, ciasteczko wyczyszczone, bez API;
   - API odpowiada 401: to samo;
   - błąd odświeżenia tokenu (np. `RefreshUnavailableError`, jak w teście historii) albo 503 API: 503, a sesja zostaje (`sessions.has(id)`).
4. **Sukces.** Jedno wywołanie (metoda, ścieżka i `authorization: "Bearer access-9"`, sprawdzone `toEqual`), odpowiedź API przekazana bez zmian, `private, no-store`, żadnego `set-cookie` (lista nie rusza `store_cart`, także gdy jest w żądaniu).
5. **Odmowy API (`it.each`).** 404/409/422 dają ten sam status z `{ detail }`. 500, 400 (błąd BFF) i błąd sieci (`Promise.reject(new TypeError("fetch failed"))`) dają 503.

### Testy przekrojowe

Dopisujemy nową trasę do istniejących zestawów albo robimy ich odpowiedniki:

- **`app/api/account/routes-unavailable.test.ts`** (albo nowy `app/api/wishlist/routes-unavailable.test.ts`): `getAuthDeps` odrzuca, więc 503, `private, no-store` i brak `set-cookie`.
- **Wzór `app/api/cart/abuse-limits.test.ts`:**
  - `CLIENT_IP_HEADER=CF-Connecting-IP` (`vi.stubEnv`): każde wywołanie API niesie `203.0.113.7`;
  - pusta zmienna: wywołania nie niosą adresu;
  - 429 API: 429 z `detail`, `Retry-After: 120` i `no-store`;
  - limit ciała 16 KiB: 413 po samym `Content-Length` bez czytania strumienia (`pulled === false`), 413 przy strumieniu bez `Content-Length` o bajt za dużym, 413 przy zaniżonym `Content-Length`, liczenie bajtów, nie znaków (`"ł"`), ciało dokładnie równe limitowi przechodzi.

  Najprościej dopisać trasę do mapy `routes` w tym pliku albo wydzielić helper.
- **`src/api/client.test.ts`, nowe `describe`, wzór „the cart calls”:**
  - ścieżka, metoda, nagłówki i `credentials`;
  - mapowanie każdego statusu na wynik;
  - błąd sieci daje `failed`, a obietnica nigdy nie jest odrzucana.
- **Komponent przycisku (Testing Library):**
  - stany ładowania, błędu i braku sesji (prowadzi do logowania);
  - komunikat w `aria-live`;
  - fokus po akcji;
  - działanie z klawiatury.

TDD: logika BFF to logika aplikacji, więc testy powstają przed kodem. Raport podaje komendę i wynik uruchomienia RED (`make -C apps/store test-unit`, testy nie przechodzą) i GREEN. Na końcu `make -C apps/store check` i `make -C apps/store test`, a przy zmianie API także `make -C apps/api check` i jego testy.

## 5. Wołający spoza wygenerowanych klientów

Dodajemy nową trasę, a nie zmieniamy istniejącej, więc nic nie trzeba poprawiać. Jeśli lista życzeń ma wejść do scenariuszy `load/lib/flows.js` albo do testów `e2e/`, dopisuje się je w tym samym zadaniu.

## Decyzje do podjęcia (w specyfikacji)

- **D1. Co zapisujemy:** `productId` czy `variantId`. To wpływa na kontrakt API i na to, co pokazuje przycisk na stronie produktu przed wyborem wariantu.
- **D2. Gość.** Propozycja: 401 i przycisk prowadzi do `/auth/login` z `returnTo` przez `sanitizeReturnTo`. Alternatywa to lista gościa na ciasteczku jak `store_cart`, ale to dużo więcej: podpis, scalanie, kolejka zapisów.
- **D3. Id spoza UUID.** Propozycja: 422 bez API. Analogią jest 404 „Tej pozycji nie ma w koszyku.”, ale przy dodawaniu 404 sugerowałoby brak produktu.
- **D4. Idempotencja ponownego dodania.** Propozycja: 200 z bieżącą listą, nie 409. Wtedy kolejka zapisów w przeglądarce nie jest potrzebna.
- **D5. `withAuthDeps` czy `withCartDeps`.** Propozycja: `withAuthDeps` i `Pick<AuthDeps,…>`.
- **D6. Wspólny moduł `result()`/`ApiResult`.** Wyniesienie z `src/cart/api.ts` to mała refaktoryzacja koszyka; tylko jeśli zgodzimy się ją zrobić w tym PR.
- **D7. Limit długości listy w API** (skala, `docs/vision.md`) i jego 422 z polskim komunikatem.
