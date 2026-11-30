To drobna zmiana zachowania: zmieniasz sam tekst, logika zostaje bez zmian. Wystarczy więc jedno celowane sprawdzenie. Nie potrzebujesz pełnej listy ścieżek błędu, osobnego `verifier` ani stawiania stosu od zera. Zakładam, że chodzi o etykietę stanu `insufficient_stock` w `apps/store/src/cart/CartPage.tsx` (dziś „Dostępna ilość jest mniejsza niż w koszyku”).

Przed PR sprawdź:

1. **Pozostałe miejsca z tym tekstem.** Znajdziesz je przez `git grep` po starym brzmieniu. Tekst jest też w specyfikacji `docs/features/cart/spec.md` (tabela komunikatów, ok. wiersza 652). Popraw go tam w tym samym commicie, bo dokumentacja opisuje stan obecny. Sprawdź też, czy stary tekst przypina jakiś test w `e2e/`. Dziś żaden go nie przypina, ale upewnij się na swojej gałęzi.
2. **Zakres komunikatu.** Kasa (`src/checkout/`) ma własny, inny komunikat dla `insufficient_stock` („Nie mamy już tylu sztuk…”). Zdecyduj, czy ma zostać inny. Jeśli zmieniasz tylko koszyk, napisz w opisie PR, że ten rozjazd jest celowy.
3. **Treść.** Tekst jest po polsku i ma poprawne znaki diakrytyczne. Interpunkcja jest spójna z sąsiednimi etykietami (bez kropki na końcu, jak „Niedostępny”). Tekst nie podaje liczby sztuk, bo API jej nie zwraca, a front niczego nie liczy.
4. **Test jednostkowy.** Ma przypinać nowy tekst, a nie np. dopasowanie częściowe, które przeszłoby też ze starym. TDD tu nie obowiązuje, bo to nie logika domeny ani poprawka błędu. Napisz to wprost w opisie PR.
5. **Jedno sprawdzenie na działającym stosie (jeśli już stoi).** Otwórz koszyk z pozycją, której ilość przekracza stan, i zobacz nowy tekst w wierszu na szerokości 375 px. Sprawdź, czy dłuższy tekst się nie ucina i nie rozpycha wiersza. Jeśli stos nie stoi, nie stawiaj go tylko po to: test komponentu daje ten sam dowód treści. Układ na 375 px zostaje wtedy niesprawdzony i to zapisz.
6. **`make -C apps/store check` i `make -C apps/store test-unit`** (albo `test`). Wyniki pokaż w PR.

W opisie PR wystarczą dwa zdania: co sprawdzono (test komponentu, ewentualnie widok koszyka na 375 px) i co zostało niesprawdzone, z powodem.

Otwarta decyzja: czy komunikat w kasie ma brzmieć tak samo jak nowy komunikat w koszyku (punkt 2).
