Krótko: **nie, żadna z tych dwóch zmian nie jest bezpieczna "na ślepo"**. Pierwsza może być możliwa po aktualizacji, ale tylko jeśli test to potwierdzi. Druga łamie decyzję D7 ze specyfikacji, niezależnie od wersji SDK. Niczego nie uruchamiałem i nie zmieniałem plików. Poniżej opieram się na kodzie i testach w `apps/store` oraz na `docs/features/sentry/spec.md`.

## 1. Usunięcie `traceLifecycle: "static"` (`apps/store/src/observability/server.ts`)

Po co ta opcja jest: domyślnie SDK (w lockfile jest `@sentry/nextjs` 11.12.0) wysyła pojedyncze spany strumieniem. Takie spany **omijają `beforeSendTransaction`**, a tam podpięty jest filtr `filterEvent` (`src/observability/filter.ts`, przez `filterOptions`). Filtr maskuje e-maile, JWT, `Bearer`, query string, dane z błędów Postgresa, adresy IP i inne. Bez tej opcji opisy spanów i ich dane mogą trafić do Sentry niezamaskowane. To byłby wyciek danych osobowych i sekretów, a nie tylko inny kształt danych. Przy okazji zmienia się też model "jedna transakcja na żądanie", który zapisuje `apps/store/CLAUDE.md`.

Usunąć ją można tylko wtedy, gdy w nowej wersji SDK:
- domyślnym trybem znów jest jedna transakcja na żądanie, albo
- strumieniowane spany też przechodzą przez filtr (np. przez osobny hook SDK dla spanów, który trzeba by wtedy podpiąć pod `filterEvent`).

Nie zgadujmy tego z changelogu. Rozstrzyga test `src/observability/server-traces.test.ts` ("sends one transaction through the filter…"). Sprawdza on jedną transakcję, **zero pozycji typu `span`** w kopertach i brak podłożonych wartości (`PLANTED`) w tym, co wysłano. Po usunięciu opcji test musi dalej przechodzić bez zmiany asercji. Jeśli SDK zmieni sposób wysyłki, ten test ma zawieść, a nie zostać poluzowany. Przy okazji warto sprawdzić drugi test w tym pliku: sonda `GET /favicon.ico` ma nadal nie dawać transakcji. `ignoreTransactions` może nie działać na strumieniowane spany tak samo jak na transakcje.

Jeśli test przejdzie i opcja zniknie, trzeba też poprawić komentarz w `server.ts` i punkt o `traceLifecycle` w skillu `store-sentry` (`.claude/skills/store-sentry/SKILL.md`, "Serwer"), bo przestaną być prawdziwe.

## 2. Zwykły napis z adresem API zamiast `apiPropagationTargets` (`src/observability/config.ts`)

**To nie jest bezpieczne, a aktualizacja SDK nic tu nie zmienia.** SDK dopasowuje cel tekstowy jako podciąg w dowolnym miejscu adresu. Dlatego `apiPropagationTargets` buduje wyrażenia regularne zakotwiczone na originie (`^<origin>(?:[/?#]|$)`). Z napisem `"http://api"` nagłówki `sentry-trace` i `baggage` dostałyby adresy, które `config.test.ts` jawnie wyklucza, m.in.:
- `http://api.evil.example/` i `http://apikey/` (inny host o tym samym początku nazwy),
- `http://evil.example/?u=http://api/` (adres API w query obcego hosta),
- inny port lub schemat tego samego hosta (`http://api:8080/`, `https://api/`), w zależności od tego, jak napis zostanie zapisany.

Są dwa dodatkowe problemy:
- **Jeden napis to jeden adres.** Spec D7 i `apps/store/CLAUDE.md` wymagają propagacji do obu originów: `API_INTERNAL_URL` (bezpośrednio) i `API_CATALOG_URL` (przez Varnish). Jeśli napis obejmie tylko jeden z nich, trace'y odczytów katalogu przestaną się łączyć z api. Jeśli w napisie zostanie wpisany na stałe konkretny adres, konfiguracja przestanie wynikać ze zmiennych środowiska, a te różnią się między compose, k3d i worf.pl.
- `baggage` niesie identyfikator trace'u, decyzję o próbkowaniu i klucz publiczny DSN. D7 mówi wprost: nigdy do Keycloaka ani Redisa, i tylko do API. Ogólny napis tego nie gwarantuje.

Jeśli chodzi o uproszczenie, to funkcja ma kilka linii i jest pokryta testami pozytywnymi i negatywnymi. Zostawiłbym ją bez zmian. Zmiana na napis wymagałaby zmiany decyzji D7 w specyfikacji, czyli decyzji właściciela, a nie tylko refaktoru.

## Co bym zrobił

1. Zaktualizować `@sentry/nextjs` i przy samej aktualizacji niczego nie zmieniać w konfiguracji. Przejść `make -C apps/store check` i testy sklepu, w szczególności `server-traces.test.ts`, `server.test.ts` (propagacja tylko do API, brak propagacji do Keycloaka, brak kontynuacji przychodzącego trace'u) i `config.test.ts`.
2. Usunięcie `traceLifecycle` zrobić osobnym commitem i tylko wtedy, gdy `server-traces.test.ts` przechodzi bez tej opcji i bez zmiany asercji. W tym samym commicie poprawić komentarz w `server.ts` i skill `store-sentry`.
3. Cele propagacji zostawić jako zakotwiczone wyrażenia regularne.

Otwarta decyzja: jeśli mimo wszystko chcesz luźniejszych celów propagacji, trzeba zmienić D7 w `docs/features/sentry/spec.md` i zasadę w `apps/store/CLAUDE.md` ("Trace'y serwera"). To decyzja dla właściciela, z ryzykiem wysyłania `baggage` do obcych hostów.
