# Trasa BFF „dodaj do listy życzeń”: budowa i testy na wzór koszyka i kasy

Niczego nie uruchamiałem i nie zmieniałem plików. Odpowiedź opiera się na skillu `store-bff`, `apps/store/CLAUDE.md`
(„Koszyk”, „Kasa”, „Konto: historia zamówień”) oraz kodzie `src/cart/bff.ts`, `src/cart/responses.ts`,
`src/auth/responses.ts`, `src/account/orders-bff.ts`, `src/checkout/client-ip.ts`, `src/api/client.ts` i testach
`app/api/cart/items/route.test.ts`, `app/api/account/**`.

## 0. Zanim powstanie kod

- W repo nie ma jeszcze listy życzeń: brak specyfikacji w `docs/features/` i brak endpointu w `apps/api/openapi.json`
  (`git grep -i wishlist` trafia tylko w raporty audytów). To nowa funkcja, więc najpierw spec
  (`docs/features/wishlist/spec.md`) i plan do akceptacji. Model w API (agregat, unikalność pary klient–produkt czy
  klient–wariant, limit pozycji) to decyzja DDD dla właściciela.
- Endpoint API (np. `POST /api/v1/me/wishlist/items`), potem `make -C apps/api openapi` i `make api-client`. BFF woła
  API tylko wygenerowanym klientem (`api.POST("/api/v1/me/wishlist/items", …)`), bez ręcznych typów odpowiedzi.

## 1. Który szkielet: `withAuthDeps`, nie `withCartDeps`

Lista życzeń jest tylko dla zalogowanego klienta i nie ma wersji gościa, ciasteczka `store_cart` ani scalania. Bliżej
jej więc do BFF konta (`/api/account/*`) niż do koszyka:

- trasa: `app/api/account/wishlist/items/route.ts` (albo `app/api/wishlist/items/route.ts`, do ustalenia w spec),
  owinięta `withAuthDeps` (`src/auth/responses.ts`). Zależności daje `getAuthDeps()`: sesje, `freshAccessToken`,
  klient API, konfiguracja. Gdy ich nie ma, wrapper sam odpowiada 503 z `private, no-store`.
- `withCartDeps` ma sens tylko wtedy, gdy zapis dotyka koszyka (np. „przenieś do koszyka”). Wtedy logika idzie przez
  `runCartCommand`, nie obok niego.

Route handler jest cienki, a logika siedzi w funkcji obszaru, którą testy wołają z dublerami. Przykład:

```ts
// app/api/account/wishlist/items/route.ts
export const POST = withAuthDeps(async (request, deps) => {
  const refused = refuseForeignWrite(request, deps.config.storeUrl, true);
  if (refused) return refused;
  const body = await readJsonObject(request);
  if (body instanceof Response) return body;               // 413 ponad MAX_JSON_BODY_BYTES
  if (!body || typeof body.variantId !== "string") return invalidBody(); // 422 „Nieprawidłowe dane.”
  return runWishlistAdd(request, deps, body.variantId);    // src/account/wishlist-bff.ts
});
```

## 2. Zabezpieczenia zapisu (te same co koszyk i kasa)

- CSRF: `refuseForeignWrite(request, storeUrl, true)` z `src/cart/bff.ts`. Wymaga `Origin` równego `STORE_URL`
  i `Content-Type: application/json` (z dopuszczonym `; charset=…`). Inaczej 403 bez wywołania API i bez ciasteczek.
  Funkcji używaj tej samej, nie kopiuj jej: dziś leży w `src/cart/bff.ts`, a przy drugim użyciu spoza koszyka warto ją
  przenieść do wspólnego modułu, np. obok `json-body.ts`. To osobny refaktor, opisz go w planie.
- Treść żądania: `readJsonObject` (limit `MAX_JSON_BODY_BYTES` = 16 KiB → 413 „Treść żądania jest za duża.”). Treść,
  która nie jest obiektem JSON, albo pole złego typu dają 422 „Nieprawidłowe dane.” bez API.
- `variantId` (albo `productId`) spoza UUID: odrzuć przed API (`isUuid` z `src/cart/cookies.ts`), tak jak
  `/api/cart/items/[variantId]` i `runOrderRead`. Kod i komunikat (404 czy 422) ustala spec.
- Do API przekazuj tylko pola kontraktu i nigdy nie dodawaj identyfikatora klienta z treści: klient wynika wyłącznie
  z tokenu sesji (`/me/...`), tak jak pole `buyer` w kasie nigdy nie trafia do API.
- Adres klienta: owiń klienta API w `forwardingClientIp(deps.api(token), request)` (`src/checkout/client-ip.ts`), tak
  jak `runCartCommand`, `runCheckout` i płatność. Bez tego limity API dla tej trasy liczą się po adresie serwera
  sklepu. Skill opisuje to jako zachowanie, nie wymóg, więc w spec trzeba zdecydować, czy zapis ma limit po kliencie.
  Moja rekomendacja: owinąć.

## 3. Sesja i odpowiedzi (`runWishlistAdd`)

Wzór to `withSession` z `src/account/orders-bff.ts` plus `runForCustomer` z koszyka:

| Sytuacja | Odpowiedź |
|---|---|
| brak ciasteczka sesji | 401 `{}`, API nie jest wołane |
| niepodpisane albo obco podpisane ciasteczko | 401 i wyczyszczone ciasteczko (`clearSessionCookie`) |
| `freshAccessToken` zwraca `null` | usunięcie sesji z Redisa, wyczyszczone ciasteczko, 401 |
| API odpowiada 401 | jak wyżej |
| `RefreshUnavailableError`, błąd Redisa, sieci albo 5xx API, 200 z nieoczekiwaną treścią | 503 `{}`, sesja zostaje, `logFailure` bez tokenu |
| 404/409/422 z API (nieznany wariant, duplikat, limit) | ten status z `{ detail }` API |
| 429 z API | 429 z `detail` i `Retry-After` (`withRetryAfter` z `src/checkout/api.ts`) |
| 400/415 z API | 503 i wpis w logu (to błąd BFF, nie przeglądarki) |
| sukces | 200/201 z danymi API bez zmian |

Każda odpowiedź idzie z `private, no-store` (helper `json()` z `src/auth/responses.ts` robi to sam). Treść nie zawiera
tokenu ani id sesji. Przyczynę 409 wyznacza tylko `type` problemu, nigdy tekst `detail`. Jeśli przeglądarka ma
rozróżniać np. „już na liście” od „lista pełna”, dodaj mapę typów jak `src/checkout/problems.ts`, sprawdzaną
kompilatorem względem schematu. Czy powtórne dodanie to 200 (idempotentnie) czy 409, rozstrzyga spec. Rekomenduję
idempotentne 200, bo podwójne kliknięcie i dwie karty to zwykłe użycie.

## 4. Strona przeglądarki

- Nowa funkcja w `src/api/client.ts`, np. `addToWishlist(variantId)`, na wzór `callCart`/`callAccount`:
  `credentials: "same-origin"`, `cache: "no-store"`, `Content-Type: application/json`. Funkcja nigdy nie odrzuca
  obietnicy i zwraca wynik dyskryminowany (`ok`, `unauthorized`, `not_found`, `conflict`, `invalid`,
  `rate_limited`, `failed`).
- Kolejki `queueWrite` i blokady Web Locks `store-cart-write` nie trzeba: chronią przed założeniem kilku koszyków
  gościa. Zapis zalogowanego klienta do listy, idempotentny w API, ich nie potrzebuje, o ile spec przyjmie idempotencję.
- `unauthorized` w komponencie: stan wylogowania (`session-events.ts`, `SignedOut`) zamiast cichego błędu. Statusy
  w `aria-live`, focus po akcji i błędzie, ekran 375 px (lista jakości). Front niczego nie liczy.

## 5. Testy (TDD: najpierw RED)

Dublery: `accountTestDeps()` z `src/account/test-support.ts` (sesje w pamięci z `src/auth/test-support.ts`, klient API
na fałszywej sieci, który zapisuje każde żądanie i rzuca „Unexpected API call” przy nieustawionej odpowiedzi). Dzisiejsze
`answer` obsługuje tylko `GET`, więc trzeba dopisać wariant z metodą i zapisem `body` oraz `cf-connecting-ip`, jak
`answer(method, path, …)` i `ApiCall` w `src/cart/test-support.ts`. Jest też druga droga: użyć `cartTestDeps()`, które
już to ma, i `cartRequest()` (ustawia `Origin` i `Content-Type`, pozwala je nadpisać `null`). Wybór między nimi to
szczegół, ale bez kopiowania trzeciego dublera.

`vi.mock("@/auth/deps", () => ({ getAuthDeps: vi.fn() }))` i `mockResolvedValue(setup.deps)`, jak
w `app/api/account/orders/route.test.ts`. Przypadki w `app/api/account/wishlist/items/route.test.ts`:

1. **Sprawdzenia żądania** (`it.each`, wzór: `app/api/cart/items/route.test.ts`, „request checks”): bez `Origin`,
   z obcego `Origin`, ten sam host na innym porcie, bez `Content-Type`, `application/x-www-form-urlencoded`,
   `text/plain` → 403, `private, no-store`, brak `set-cookie`, `calls` puste. Dodatkowo `application/json; charset=utf-8`
   przechodzi.
2. **Treść**: nie-JSON, tablica, `null`, brak pola, zły typ → 422 bez API. Treść ponad 16 KiB (z `Content-Length`
   i bez niego) → 413 bez API. `variantId` spoza UUID (`"..%2Fme"`, NUL, wielkie litery, jeśli spec tak ustali) → bez API.
3. **Sukces**: jedno wywołanie API z `Bearer <token sesji>`, właściwą ścieżką i treścią zawierającą tylko pola
   kontraktu (dodatkowe pola przeglądarki, np. `customerId`, nie przechodzą). Odpowiedź API bez zmian,
   `private, no-store`.
4. **Sesja**: bez ciasteczka 401 bez API. Ciasteczko niepodpisane albo podpisane innym sekretem: 401 i wyczyszczone.
   `freshAccessToken` → `null`: 401, sesja usunięta, ciasteczko wyczyszczone. API 401: to samo.
   `RefreshUnavailableError`: 503, sesja zostaje.
5. **Błędy API**: 404/409/422 przechodzą z `detail`. 429 z `Retry-After`. 500, 503, nieoczekiwana treść 200 i błąd sieci
   (`Promise.reject(new TypeError("fetch failed"))`) → 503 `{}`, sesja zostaje, brak `set-cookie`.
6. **Brak wycieku**: treść odpowiedzi nie zawiera tokenu dostępu, odświeżania ani id sesji.
7. **Adres klienta**: z `vi.stubEnv("CLIENT_IP_HEADER", "CF-Connecting-IP")` nagłówek trafia do API, a bez zmiennej
   nie trafia (wzór: `app/api/cart/abuse-limits.test.ts`). Najprościej dopisać nową trasę do tamtego zestawu
   i do zestawu limitu treści.
8. **Brak zależności**: dopisz trasę do testu 503 z `no-store` bez zależności
   (`app/api/account/routes-unavailable.test.ts`).
9. **Funkcja przeglądarki** `addToWishlist`: test mapowania statusów na wyniki i braku odrzucenia przy błędzie sieci.
   Komponent przycisku: stany ładowania, błędu i wylogowania, focus, `aria-live`. Test wstrzymuje odpowiedź, zmienia
   stan (drugie kliknięcie) i dopiero wtedy ją zwalnia.

Raport zadania zawiera komendę i wynik uruchomienia RED (przed implementacją) i GREEN, np.
`make -C apps/store test` z filtrem na plik. Na końcu `make -C apps/store check` i testy API
(`make -C apps/api check`, testy endpointu). Po zmianie kontraktu `git grep` ścieżki endpointu w `e2e/`, `load/`
i `infra/k8s/smoke/`.

## Otwarte decyzje do specyfikacji

1. Model i endpoint w API (produkt czy wariant, unikalność, limit pozycji, idempotentne 200 czy 409 przy duplikacie).
2. Ścieżka BFF: `/api/account/wishlist/...` czy `/api/wishlist/...`.
3. Czy zapis ma limit API po adresie klienta (`forwardingClientIp`). Rekomenduję tak.
4. Czy przenieść `refuseForeignWrite` i `readJsonObject` z `src/cart/bff.ts` do modułu wspólnego.
5. Zachowanie przycisku dla gościa: przekierowanie do `/auth/login` z `returnTo` czy ukrycie.
