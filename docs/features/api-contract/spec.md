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
- Operacja publiczna ma jawne `security: []`; operacja z tokenem ma `security` ze schematem realmu.
- Schemat obiektu w odpowiedzi ma `additionalProperties: false`, więc nieopisane pole odpowiedzi łamie kontrakt.
  Wyjątki: mapy o dynamicznych kluczach (`additionalProperties` ze schematem wartości) i schemat rozszerzany przez
  `allOf` z więcej niż jednym członem (w OpenAPI 3.0 zamknięcie członu odrzuciłoby pola pozostałych) oraz ogólny
  `Problem`, bo RFC 9457 dopuszcza pola rozszerzeń (typ z własnymi polami ma własny schemat konfliktu). `nullable: true`
  obok `allOf` z jednym `$ref` to zapis „schemat albo null”.

## Pilnowanie

- **Walidacja w testach** (`ContractValidationSubscriber`, tylko w kernelach testowych `test`, `test_messaging` i
  `test_oidc`, bez kosztu w produkcji): każda odpowiedź testu funkcjonalnego na trasę pod `/api/v1` jest sprawdzana z
  dokumentem tej trasy (status, nagłówki, treść). Trasa bez operacji w dokumencie i odpowiedź niezgodna z opisem to
  porażka testu, który ją wysłał. Żądań walidacja nie sprawdza: testy celowo wysyłają wejście niekanoniczne (spacje
  wokół adresu e-mail, powtórzone klucze zapytania, które walidator czyta jako jedną wartość), a wejście pilnują testy
  kontraktu wejścia (`docs/features/api-input-contract/spec.md`). Poza kontraktem: trasy bez `/api/v1` (symulator
  płatności, `/health`), trasy testowe `/api/v1/_test`, żądania bez dopasowanej trasy (404, 405 routera), ścieżka z
  końcowym `/`, której trasa go nie ma, i nieoczekiwany błąd 500 (porażka testu sama w sobie).
- **Strażnik pokrycia** (`ContractCoverageExtension`): po całej suicie `functional` (bez `--filter` i grup) każda
  operacja obu dokumentów musi mieć choć jedną zwalidowaną odpowiedź sukcesu; brak to ostrzeżenie PHPUnit, które
  kończy uruchomienie błędem, z listą operacji. Operacja opisana bez trasy też tu wychodzi.
- **Trasa bez opisu**: `ClosedInputListTest` (suita `unit`, więc i `quick`) wymaga operacji dla każdej trasy
  `/api/v1`.
- **Lint**: `make -C apps/api openapi-lint` (w `check`) uruchamia Redocly CLI z regułami `recommended-strict`
  (`redocly.yaml`, każde naruszenie to błąd) w przypiętym obrazie, bez sieci. Uzasadnione wyjątki pojedynczych miejsc:
  `.redocly.lint-ignore.yaml`.
- **Klienci TS**: `quick` i pełne CI regenerują klientów (`make api-client`) i wymagają braku różnicy.

## Gdzie co biegnie

- `quick`: lint (w `make -C apps/api check`), świeżość klientów TS, `ClosedInputListTest`.
- Pełne CI (`ci.yml`, część `functional`) i `make -C apps/api test`: walidacja odpowiedzi i strażnik pokrycia.
