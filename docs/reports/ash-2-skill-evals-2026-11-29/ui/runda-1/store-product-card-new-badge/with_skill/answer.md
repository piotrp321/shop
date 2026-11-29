Niczego nie zmieniałem ani nie uruchamiałem, tylko czytałem kod. Najważniejszy wniosek: to nie jest sama zmiana kafelka. Sklep nie ma dziś skąd wziąć informacji, że produkt jest nowy. `ProductListItem` w `apps/api/openapi.json` ma tylko `id`, `name`, `slug`, `shortDescription` i `image`. Data `firstPublishedAt` jest w domenie (`Product.php`) i w bazie (`first_published_at`), ale nie ma jej w dokumencie Elasticsearch (`ProductDocument.php`), z którego API buduje listing. Zmiana obejmuje więc API, indeks, kontrakt i front, dlatego zgodnie z `CLAUDE.md` zaczyna się od specyfikacji i planu, nie od kodu.

## Jak to zrobić

1. **Specyfikacja przed kodem.** Dopisz wymaganie do `docs/features/search/spec.md` (listing i kafelek). Możesz też założyć osobny `docs/features/<funkcja>/spec.md`. Zaproponuj plan i poczekaj na akceptację. Wcześniej przeczytaj `docs/vision.md`, bo zasady skali dotyczą indeksu.
2. **Regułę liczy API, nie front.** „Ostatnie 14 dni” to logika biznesowa. Front nie może porównywać dat w przeglądarce ani na serwerze Next. Do `ProductListItem` dochodzi wymagane pole, na przykład `isNew: boolean`, zamiast samej daty. API liczy je przy odpowiedzi z `firstPublishedAt` i zegara aplikacji (port zegara, nie `new \DateTimeImmutable()` w handlerze), więc plakietka znika sama, bez przebudowy indeksu. Jeśli w indeksie zapiszesz gotową flagę, po 14 dniach będzie nieaktualna.
3. **Indeks wyszukiwania.** Dodaj `firstPublishedAt` do `ProductDocument`, mapowania i budowania dokumentu. To zmiana modelu odczytu ES, więc obecny indeks trzeba przebudować. Na worf.pl (10M produktów) przebudowa trwa dłużej niż obecny limit 6 h (PERF-2B). Plan musi to opisać, a przebudowę i wdrożenie uruchamia się tylko za zgodą właściciela.
4. **TDD w API.** Najpierw testy, które nie przechodzą, potem implementacja. Sprawdź granice: dokładnie 14 dni, 14 dni minus sekunda, 14 dni plus sekunda, `firstPublishedAt = null` oraz produkt opublikowany, wycofany i opublikowany ponownie (`firstPublishedAt` się nie zmienia). Zegar w testach ma być ustawiony na stałe. Raport zawiera komendy i wyniki obu uruchomień.
5. **Kontrakt.** Uruchom `make -C apps/api openapi` i `make api-client`. Wygenerowany `schema.d.ts` commitujesz razem ze zmianą API. Przez `git grep` znajdź wołających spoza klienta (`ProductListItem`, `/api/v1/products`, nazwa pola w `load/`, `e2e/`, `infra/k8s/smoke/`, fixtures sklepu `src/catalog/fixtures.ts`) i popraw ich w tym samym zadaniu, bo pole jest wymagane.
6. **Front: `apps/store/src/catalog/ProductTile.tsx`.**
   - Użyj istniejącego `Badge` z `src/components/ui/badge.tsx`, tak jak „Promocja” w `PromotionNotice.tsx`. Nie twórz nowego komponentu.
   - Kolor tylko z wariantów i tokenów semantycznych (`src/styles/tokens.css`), bez wartości arbitralnych i palety Tailwinda (pilnuje tego ESLint). Wariant `default` (pomarańczowy akcent) ma już „Promocja”, a kierunek „Granit” dopuszcza jeden akcent. Prawdopodobnie lepszy będzie `secondary` albo `outline`. Nowy token może wskazywać tylko istniejącą paletę.
   - Tekst „Nowość” po polsku niesie znaczenie, kolor tylko je podkreśla. Plakietka jest elementem nieinteraktywnym w treści kafelka, więc czytnik ekranu ją przeczyta.
   - Kafelek zostaje Server Componentem: plakietka nie potrzebuje stanu ani JS. Nie zależy od sesji, więc HTML listingu nadal jest wspólny dla wszystkich.
   - Dodaj `data-testid="new-badge"` dla testów, tak jak `promotion-badge`.
   - Działa na wszystkich trzech listingach (`/`, `/c/...`, `/szukaj`), bo `ProductTile` jest wspólny przez `ProductGrid` i `CatalogListing`. Plakietka musi być niezależna od oferty: kafelek bez oferty (błąd odczytu ceny) też może ją pokazać.
7. **Testy aplikacji.** W `ProductTile.test.tsx`: plakietka przy `isNew: true`, brak przy `false`, razem z „Promocja”, przy kafelku bez oferty i przy produkcie „Niedostępny”. To testy komponentu, nie TDD logiki (logika jest w API).
8. **E2E.** Dopisz przypadek do `e2e/tests/catalog.spec.ts` albo `listing-tile-variants.spec.ts`. Seed musi mieć produkt opublikowany w ostatnich 14 dniach i jeden starszy. Uwaga: `DemoData/Catalog/ProductGenerator.php` liczy daty od kotwicy, więc przy starej kotwicy żaden produkt nie byłby „nowy”. Fixture E2E powinien ustawiać datę względem chwili seedowania.
9. **Dokumentacja.** Zmień spec funkcji. `apps/store/CLAUDE.md` („Dane i API”: `ProductTile` pokazuje etykiety według API) uzupełnij tylko, jeśli zmiana wprowadza zasadę, bez opisu działania.

## Jak sprawdzić

1. **Statycznie i testy.** `make -C apps/api check`, `make -C apps/api test`, `make -C apps/store check` i `make -C apps/store test`. Zmiana obejmuje dwie aplikacje, więc pełny `make check` i testy obu. Pokaż wynik, nie deklaruj.
2. **Na działającym stosie** (`make up`, `make seed`, potem `make e2e-agent` ze skryptem Playwright poza repo, według `e2e/CLAUDE.md`, „Skrypty agenta”). Jeden ekran po drobnej zmianie sprawdzasz sam. Ta zmiana dotyka trzech listingów przez wspólny kafelek, więc można ją zlecić agentowi `verifier` na zacommitowanym stanie: wymagania, lista zmienionych plików frontu, katalog i adresy stosu, bez oczekiwanych wyników. Po jego pracy `git status --porcelain` ma być pusty.
   - **Rozmiary sklepu:** 375, 768 i 1440 px na `/`, `/c/...` i `/szukaj`. Zrzuty oglądasz (Read PNG); ekran bez obejrzanego zrzutu jest niesprawdzony.
   - **Układ:** `document.documentElement.scrollWidth === clientWidth`. Plakietka nie rozpycha kafelka ani siatki, także przy najdłuższej nazwie bez spacji i przy jednoczesnej „Promocja” + Omnibus + „Ostatnie sztuki” na 375 px. Wysokości kafelków w rzędzie pozostają wyrównane.
   - **Spójność:** `getComputedStyle` plakietki zgadza się z tokenami i jest odróżnialna od „Promocja”. Kontrast tekstu plakietki spełnia WCAG 2.2 AA.
   - **Dostępność:** `checkA11y` i `page.locator("main").ariaSnapshot()`: tekst „Nowość” jest w drzewie dostępności kafelka. Tab przechodzi przez kafelki bez nowego zatrzymania fokusu (plakietka nie jest kontrolką).
   - **Stany:** produkt nowy, stary, bez daty publikacji, kafelek bez oferty, pusty wynik listingu. Listing jest renderowany na serwerze (SSR), więc `page.route` nie widzi żądań Next do API. Stany błędu i ładowania listy sprawdzasz testem jednostkowym strony albo oznaczasz jako niesprawdzone.
   - Problem uznajesz za potwierdzony, gdy test z mierzalnym oczekiwaniem pada dwa razy od czystego stanu (`--repeat-each 2`). Taki test trafia do testów aplikacji albo E2E.
3. **Pamiętaj o hoście.** Przed uruchomieniem stosu sprawdź `docker ps` i uzgodnij okno z innymi sesjami na tym hoście. Pomiarów czasu (koszt nowego pola w zapytaniu ES) nie wykonuj przy obciążonym hoście.

## Otwarte decyzje (dla właściciela)

- **Co znaczy „dodany”.** Proponuję pierwszą publikację (`firstPublishedAt`). Szkic utworzony dawno, a opublikowany wczoraj byłby wtedy nowością. Data utworzenia rekordu nie jest dziś wystawiana nigdzie w katalogu.
- **Okno 14 dni.** Stała w API czy ustawienie w panelu? Proponuję stałą w domenie, bez konfiguracji, dopóki nie ma takiej potrzeby.
- **Pole w kontrakcie.** `isNew: boolean` (proponuję) czy data publikacji? Sama data przeniosłaby regułę do frontu, co jest niezgodne z zasadami.
- **Wariant koloru plakietki.** Wybór w granicach kierunku „Granit” (jeden akcent jest już zajęty przez „Promocja”). Nowy token albo zmiana palety to zmiana `docs/features/visual-design/spec.md`.
- **Strona produktu `/p/[slug]`.** Czy plakietka ma być też tam? Strona ma ISR z tagami, więc plakietka liczona przy renderze nie zniknęłaby sama po 14 dniach bez rewalidacji. To osobna decyzja i osobny koszt, a zadanie dotyczy tylko listingu.
- **Przebudowa indeksu na worf.pl i wdrożenie.** Wymagają zgody właściciela. Przebudowa trwa dziś dłużej niż limit 6 h. Według stanu programu wydajnościowego (PERF) epiki funkcji są wstrzymane, więc kolejność względem PERF ustala właściciel.
- **Sortowanie „Nowości”.** Audyt funkcjonalny wskazuje jego brak. Pole w indeksie by je umożliwiło, ale to osobna funkcja poza tym zadaniem.
