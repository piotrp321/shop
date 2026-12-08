---
name: store-bff
description: "BFF sklepu (route handlery Next.js): koszyk, kasa, rozpoczęcie płatności, logowanie OIDC i sesja, historia zamówień konta. Wzorce `withCartDeps`/`withAuthDeps`, dublery testowe i fałszywe zegary, kolejka zapisów koszyka z Web Locks, `placeOrder`, znacznik kupującego, limit logowania. Użyj przy zmianie `app/api/*`, `app/auth/*`, `src/cart`, `src/checkout`, `src/auth`, `src/account` i ich testów."
---

# BFF sklepu: koszyk, kasa, logowanie, konto

Zasady bezpieczeństwa i kontrakt odpowiedzi (Origin i `Content-Type`, `private, no-store`, tokeny tylko w Redisie,
pola kontraktu, `buyer` nigdy do API, przyczyna 409 tylko z `type`) są w `apps/store/CLAUDE.md` („Koszyk”, „Kasa”,
„Logowanie”, „Konto: historia zamówień”). Przypadki i komunikaty: `docs/features/cart/spec.md`,
`docs/features/checkout/spec.md`, `docs/features/payment/spec.md`, `docs/features/hardening/spec.md`,
`docs/features/order-management/spec.md`. Tu są wzorce, z których korzysta nowy kod.

## Szkielet route handlera

- Trasy koszyka i kasy owija `withCartDeps` (`src/cart/responses.ts`); zależności daje `getCartDeps()`
  (`src/cart/deps.ts`), a ich brak to 503 z `no-store`. `getCartDeps()` bierze z zależności logowania sesje,
  `freshAccessToken`, klienta API i konfigurację.
- Trasy `/auth/*` i `/api/account/*` owija `withAuthDeps` (`src/auth/responses.ts`) z zależnościami `getAuthDeps()`
  (`src/auth/deps.ts`: Redis, OIDC, klient API, licznik logowania).
- Route handler jest cienki; logika jest w funkcji obszaru: koszyk `runCartCommand` (`src/cart/bff.ts`), kasa
  `runCheckout` (`src/checkout/bff.ts`), płatność `runPaymentStart` i `runPaymentStatus`, historia zamówień
  `src/account/orders-bff.ts`. Nową trasę pisz tak samo, żeby testy wołały funkcję z dublerami.
- `forwardingClientIp` (zasada: `apps/store/CLAUDE.md`, „Kasa”) owija klienta API w `runCheckout`, `runPaymentStart`,
  `runPaymentStatus` i `runCartCommand`. Bez `CLIENT_IP_HEADER` (compose, testy) albo bez nagłówka w żądaniu nic nie
  jest dodawane, a API liczy limity po adresie serwera sklepu; nowy BFF bez tego opakowania zachowuje się tak samo.

## Dublery w testach

- API koszyka i kasy podmienia dubler z `src/cart/test-support.ts`, zależności logowania dublery z
  `src/auth/test-support.ts`; domyślny klient API tego dublera odrzuca każde wywołanie, więc test, który nie ustawił
  odpowiedzi, od razu pokazuje nieoczekiwane wywołanie API.
- Licznik logowania w testach to `memoryLoginRateLimiter` w miejscu `loginRateLimiter` z `AuthDeps`.
- Testy czasu na stronie potwierdzenia (odświeżanie co 2 s przez 30 s) używają `vi.useFakeTimers`; przejście do
  bramki płatności (`window.location.assign`) jest za `navigateTo`, które testy podmieniają.
- Kolejka zapisów koszyka: testy ustawiają `navigator` przez `vi.stubGlobal`, bo Node ma własne `navigator.locks`.

## Zapisy koszyka z przeglądarki

- `addCartItem`, `changeCartItemQuantity`, `removeCartItem` (`src/api/client.ts`) idą przez kolejkę modułu
  `queueWrite`: następny zapis karty startuje po zakończeniu poprzedniego, także po błędzie.
- Każdy zapis z kolejki trzyma blokadę Web Locks API `store-cart-write` (`navigator.locks.request`, `exclusive`), gdy
  przeglądarka ją ma. Dzięki temu równoczesne pierwsze dodania gościa bez `store_cart` z kilku kart nie zakładają
  kilku koszyków. Odrzucony `request` daje `failed` bez wysłania żądania.
- Po zmianie komponent ogłasza `itemCount` z odpowiedzi zdarzeniem (`src/cart/events.ts`), na które reaguje licznik.

## Kasa

- Przeglądarka woła BFF przez `placeOrder(input, idempotencyKey)` z `src/api/client.ts`. Wynik: `ok` z numerem
  i `redirectUrl`, `invalid` z `violations`, `conflict`, `not_found`, `unauthorized`, `rate_limited`, `failed`. Nowy
  typ problemu API dopisz do mapy typów w `src/checkout/problems.ts`.
- Rozpoczęcie płatności po złożeniu idzie tym samym `Idempotency-Key`: gość z `Order-Access-Token`, klient przez
  `/me/...` z tokenem sesji. 409 `PaymentIdempotencyKeyReused` (klient zmienił dostawcę przy ponowieniu z tym samym
  kluczem złożenia) to też błąd rozpoczęcia płatności, czyli `redirectUrl: null`.

## Logowanie i sesja

- Znacznik kupującego `buyer` z `GET /auth/session` liczy `buyerTag` (`src/auth/buyer.ts`): HMAC-SHA256 z `sub`
  kluczem wyprowadzonym z `STORE_SESSION_SECRET` przez HKDF-SHA256 (info `checkout-buyer`), base64url, z `sub` tej
  samej sesji, z której pochodzą `name` i `email` (zapisane z `id_token` przy logowaniu i odświeżeniu tokenu; sesja bez nich pyta
  `/api/v1/me`).
- Licznik limitu `GET /auth/login` jest w `AuthDeps` jako `loginRateLimiter`.

## Historia zamówień konta

- `GET /api/account/orders?after=` i `GET /api/account/orders/[orderId]`: sesja z ciasteczka, `freshAccessToken`,
  potem `GET /api/v1/me/orders` albo `/api/v1/me/orders/{orderId}`. Strony `/konto/zamowienia` (`OrdersPage`)
  i `/konto/zamowienia/[orderId]` (`OrderDetailPage`) ładują dane w przeglądarce przez `loadCustomerOrders`
  i `loadCustomerOrder` z `src/api/client.ts`.
- Faktury zamówienia: `GET /api/account/orders/[orderId]/invoices` (lista, id spoza UUID to pusta lista) i
  `GET /api/account/invoices/[invoiceId]/pdf` (`runInvoicePdf`: plik z API, `parseAs: "arrayBuffer"`, nazwa pliku tylko
  z liter, cyfr i myślników, 429 z `Retry-After`). Sekcja `OrderInvoices` pobiera PDF przez `fetch` i zapisuje go
  linkiem z `download`, żeby błąd (limit, 404, koniec sesji) pokazać przy dokumencie zamiast surowej odpowiedzi.
- Zamówienie gościa: `GET /api/orders/[orderId]` (`runGuestOrderRead`, bez sesji) przekazuje nagłówek
  `Order-Access-Token` do `GET /api/v1/orders/{orderId}`. Strona `/zamowienie/[orderId]` (`GuestOrderPage`) czyta
  token z fragmentu adresu i woła BFF przez `loadGuestOrder`; treść pokazuje wspólny `OrderContent`.
