Krótko: **nie, żadna z tych dwóch zmian nie jest bezpieczna.** Obie opcje w `apps/store/src/observability/server.ts` są tam celowo. Każda pilnuje gwarancji ze specyfikacji Sentry (`docs/features/sentry/spec.md`, D4 i D7) i z `apps/store/CLAUDE.md` („Sentry”), a obie są przypięte testami. Niczego nie uruchamiałem i niczego nie zmieniałem. Wnioski opieram na kodzie, testach i dokumentacji w repo.

## 1. Usunięcie `traceLifecycle: "static"`

Obecny kod:

```ts
// A transaction per request, sent through `beforeSendTransaction` (the filter). The default of this SDK streams
// single spans, which skip `beforeSendTransaction`.
traceLifecycle: "static",
```

- Domyślnie ta linia SDK (`@sentry/nextjs` 11.x, w lockfile 11.12.0) wysyła pojedyncze spany strumieniem. Te spany nie przechodzą przez `beforeSendTransaction`, a właśnie tam działa nasz filtr (`filterOptions` → `filterEvent` z `src/observability/filter.ts`). Filtr maskuje e-maile, JWT, `Bearer`, hasła w URL, adresy IP i usuwa query oraz nagłówki z nazw, żądań i danych spanów.
- Bez tej opcji dane klienta z trace'ów serwera (np. `q=jan.kowalski@example.pl`, `discountCode`, `code`/`state` OIDC, cookie sesji) mogłyby trafić do Sentry bez maskowania. To łamie gwarancję prywatności (D4), czyli lukę bezpieczeństwa i RODO, a nie kwestię stylu.
- Psuje to też zasadę „jedna transakcja na żądanie” z `apps/store/CLAUDE.md`.
- Pilnuje tego `src/observability/server-traces.test.ts`, test „sends one transaction through the filter…”. Oczekuje dokładnie jednej koperty `transaction` i **zera** kopert `span`, a w wysłanych danych nie może być żadnej z podstawionych wartości (`PLANTED`). Po usunięciu opcji ten test powinien się wywalić. Jeśli przejdzie, sprawdziłbym najpierw, czy test nadal widzi spany.

Zastrzeżenie: nie sprawdzałem wersji, do której aktualizujesz, ani jej changeloga (`node_modules` jest w wolumenie Dockera, a to przebieg tylko do odczytu). Opcję można zdjąć tylko wtedy, gdy nowa wersja **na pewno** ma domyślnie tryb statyczny albo puszcza strumieniowane spany przez filtr. Rozstrzyga o tym przejście `server-traces.test.ts` na nowej wersji bez tej opcji, a nie opis w release notes. Nawet wtedy zostawiłbym ją jawnie, bo nic nie kosztuje i chroni przed zmianą domyślnej wartości w kolejnej aktualizacji.

## 2. `tracePropagationTargets` jako zwykły napis z adresem API

Dziś cele buduje `apiPropagationTargets(env)` w `src/observability/config.ts`. Zwraca **dwa** zakotwiczone wyrażenia regularne, po jednym na origin `API_INTERNAL_URL` (api bezpośrednio) i `API_CATALOG_URL` (katalog przez Varnish), w postaci `^<origin>(?:[/?#]|$)`. Komentarz w kodzie mówi wprost, że SDK dopasowuje cel-napis w dowolnym miejscu adresu, i dlatego są tam regexy.

Zwykły napis, np. `"http://api"`, spowodowałby trzy rzeczy:

- **Wyciek nagłówków `sentry-trace`/`baggage` poza API.** Napis pasuje jako podciąg do `http://api.evil.example/`, `http://apikey/`, `http://api:8080/` i `http://evil.example/?u=http://api/`. Specyfikacja (D7) i `CLAUDE.md` wymagają propagacji wyłącznie do originów API, „nigdy Keycloak ani Redis”. `baggage` niesie m.in. release, environment i decyzję próbkowania.
- **Utratę propagacji do katalogu.** Jeden napis obejmie jeden adres. Wywołania przez Varnish (`API_CATALOG_URL`, np. `http://varnish:8080`) przestaną nieść trace i rozpadnie się połączenie trace'ów sklep → api dla stron katalogu.
- **Odejście od konfiguracji ze zmiennych środowiska.** Adres na sztywno albo z jednej zmiennej rozjedzie się z compose i chartem (`infra/k8s/charts/shop`), gdzie te adresy są różne.

Pilnują tego testy `apiPropagationTargets` w `src/observability/config.test.ts`. Przypadki „does not propagate to” (Keycloak, `api.evil.example`, `apikey`, inny port, `https`, adres API w query obcego hosta, `redis://`) nie przejdą przy dopasowaniu podciągiem.

## Co można zrobić zamiast tego

- **Zostawić obie opcje.** Aktualizacja SDK nie daje powodu, żeby je ruszać. Po aktualizacji i tak trzeba przejść `make -C apps/store check` i testy sklepu (`server-traces.test.ts`, `config.test.ts`, `server.test.ts`, `tests/sentry-lazy.test.ts`, `tests/sentry-source-maps.test.ts`). To one pokażą, czy nowa wersja zmieniła zachowanie.
- **Jeśli nowa wersja oznacza `traceLifecycle` jako przestarzałe**, trzeba znaleźć jej odpowiednik, który daje transakcję przez `beforeSendTransaction` albo filtr na spanach strumieniowanych. Zmiana `filter.ts`, `options.ts` i testu idzie w jednym PR, razem z aktualizacją `docs/features/sentry/spec.md` i `apps/store/CLAUDE.md`.
- **Jeśli chodzi tylko o czytelność**, można dopisać przy `tracePropagationTargets` komentarz w stylu tego przy `traceLifecycle`. Logika już jest w jednej funkcji z testami, więc upraszczać nie ma czego.

## Do Twojej decyzji

- Do jakiej wersji `@sentry/nextjs` aktualizujesz i czy zmieniła się w niej domyślna wartość albo nazwa `traceLifecycle`. Tego tu nie sprawdzałem.
- Jeśli mimo to chcesz zmienić semantykę propagacji, to zmiana decyzji D7 w specyfikacji. Wymaga zmiany spec i `CLAUDE.md` przed kodem, a nie samego uproszczenia konfiguracji.
