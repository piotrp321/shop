# Kontrakt API (OpenAPI)

Zakres: `apps/api/openapi.json`, `apps/api/openapi-admin.json`, `apps/api/redocly.yaml`,
`apps/api/.redocly.lint-ignore.yaml`, `apps/api/tests/Support/Contract`, klienci TS sklepu i panelu.

## Źródło prawdy

- Dwa niezależne dokumenty OpenAPI 3.0.3, utrzymywane ręcznie w repo: `openapi.json` (sklep, `/api/v1` bez
  `/api/v1/admin`) i `openapi-admin.json` (panel, `/api/v1/admin`). Kod API nie ma atrybutów ani konfiguracji
  OpenAPI; nic nie generuje dokumentów z kodu.
- Zmiana endpointu, parametru, nagłówka, treści żądania albo odpowiedzi (także nowe pole, kod statusu, typ problemu
  w `enum`) zmienia dokument w tym samym commicie, razem z `make api-client` (klienci TS sklepu i panelu generowani
  wyłącznie z „swojego” dokumentu).
- Format: JSON z wcięciem 4 spacji, znaki Unicode bez ucieczek, nowa linia na końcu.
- Operacja publiczna ma jawne `security: []`; operacja z tokenem ma `security` ze schematem realmu (`shop` albo
  `backoffice`) i odpowiedź 401.
- Schemat obiektu w odpowiedzi ma `additionalProperties: false`, więc nieopisane pole odpowiedzi łamie kontrakt.
  Wyjątki: mapy o dynamicznych kluczach (`additionalProperties` ze schematem wartości), człon `allOf` z więcej niż
  jednym członem i komponent będący gdziekolwiek takim członem (w OpenAPI 3.0 zamknięcie członu odrzuciłoby pola
  pozostałych) oraz ogólny `Problem`, bo RFC 9457 dopuszcza pola rozszerzeń (typ z własnymi polami ma własny schemat
  konfliktu).
- „Schemat albo null” według OpenAPI 3.0.3 (`nullable` działa tylko obok `type`): `anyOf: [schemat, {type: <typ
  schematu>, nullable: true, enum: [null]}]`; `enum` pola z `nullable: true` zawiera `null`.

## Pilnowanie

- **Walidacja w testach** (`ContractValidationSubscriber`, tylko w kernelach testowych `test`, `test_messaging` i
  `test_oidc`, bez kosztu w produkcji): każda odpowiedź testu funkcjonalnego na trasę pod `/api/v1` jest sprawdzana z
  dokumentem tej trasy (status, nagłówki, treść). Trasa bez operacji w dokumencie i odpowiedź niezgodna z opisem to
  porażka testu, który ją wysłał. Poza kontraktem: trasy bez `/api/v1` (symulator płatności, `/health`), trasy testowe
  `/api/v1/_test`, żądania bez dopasowanej trasy (404, 405 routera), ścieżka z końcowym `/`, której trasa go nie ma,
  i nieoczekiwany błąd 500 (porażka testu sama w sobie).
- **Walidacja żądań**: żądanie, na które API odpowiedziało sukcesem (status poniżej 400), musi być zgodne
  z dokumentem (parametry ścieżki i zapytania, nagłówki, `security`, treść), więc dokument surowszy od API (węższy
  limit, format, brak typu treści) jest porażką. Zapytanie jest czytane z surowego `QUERY_STRING` jak w API
  (powtórzony klucz parametru typu `array` to lista wartości, inny parametr bierze ostatnią), a żądanie z plikami jest
  `multipart/form-data` (klient testowy nie ustawia nagłówka). Odpowiedzi 4xx żądania nie sprawdzają: testy negatywne
  wysyłają wejście sprzeczne z dokumentem. Test, który celowo wysyła wejście niekanoniczne przyjmowane przez API po
  normalizacji (spacje i białe znaki Unicode na brzegach, separator inny niż spacja w `Authorization`, identyfikator
  spoza UUID traktowany jak nieznany), woła przed żądaniem `ApiContract::acceptNonCanonicalInput('powód')`; zgoda
  obowiązuje do końca tego testu.
- **Strażnik pokrycia** (`ContractCoverageExtension`): po całej suicie `functional` (bez `--filter` i grup) każda
  operacja obu dokumentów musi mieć choć jedną zwalidowaną odpowiedź sukcesu; brak to ostrzeżenie PHPUnit, które
  kończy uruchomienie błędem, z listą operacji. Operacja opisana bez trasy też tu wychodzi.
- **Trasa bez opisu**: `ClosedInputListTest` (suita `unit`, więc i `quick`) wymaga operacji dla każdej trasy
  `/api/v1`.
- **Strażnicy dokumentu** (`tests/Functional/Shared/Contract`, suita `unit`): każdy ma test na zmienionej kopii
  dokumentu, który dowodzi, że rozjazd jest wykrywany.
  - `InputConstraintsContractTest`: każda właściwość z ograniczeniem klasy `#[MapQueryString]` i
    `#[MapRequestPayload]` (`#[RequiredKeysBody]`) kontrolera jest parametrem albo polem operacji, a `Range`,
    `Positive`, `PositiveOrZero`, `Length`, `Count`, `Choice` (także w `Sequentially`, `Compound` i `All`) dają te same
    `minimum`/`maximum` (granica wyłączna liczby całkowitej jako włączna), `minLength`/`maxLength`,
    `minItems`/`maxItems` i `enum` co schemat (np. `perPage` z `maximum` innym niż `Range`). Reguły bez słowa
    kluczowego (reguła tekstów, suma kontrolna) zostają w opisie; drugi kierunek (dokument surowszy) łapie walidacja
    żądań.
  - `SecurityContractTest`: `security` każdej operacji jest równe temu, czego wymaga Symfony: `access_control` z
    `PUBLIC_ACCESS` i kontroler bez `#[IsGranted]` to `security: []`, każda inna operacja wymaga schematu swojego
    dokumentu i opisuje 401.
  - `ClosedResponseSchemasTest`: każdy obiekt z `properties` osiągalny z odpowiedzi ma `additionalProperties: false`,
    poza wyjątkami z sekcji „Źródło prawdy” (lista komponentów otwartych z powodem: `EXCEPTIONS` w teście).
- **Lint**: `make -C apps/api openapi-lint` (w `check`) uruchamia Redocly CLI z regułami `recommended-strict`
  (`redocly.yaml`, każde naruszenie to błąd) w przypiętym obrazie, bez sieci. Uzasadnione wyjątki pojedynczych miejsc:
  `.redocly.lint-ignore.yaml`.
- **Klienci TS**: `quick` i pełne CI regenerują klientów (`make api-client`) i wymagają braku różnicy.

## Gdzie co biegnie

- `quick`: lint (w `make -C apps/api check`), świeżość klientów TS, `ClosedInputListTest` i strażnicy dokumentu.
- Pełne CI (`ci.yml`, część `functional`) i `make -C apps/api test`: walidacja odpowiedzi i żądań oraz strażnik
  pokrycia.
