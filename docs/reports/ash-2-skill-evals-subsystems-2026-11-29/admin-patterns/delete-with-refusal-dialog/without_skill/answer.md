# Usuwanie dostawcy z listy w panelu: przycisk w wierszu, potwierdzenie i odmowa 409

Wszystko, czego potrzebujesz, jest już w panelu. Gotowy wzór tego samego przepływu (usunięcie z wiersza, API może odmówić, odmowa pokazana w oknie) to usuwanie kategorii: `apps/admin/src/views/CategoriesView.vue` (`onAction` → `confirmDelete`) razem z `src/categories/useCategoryScreen.ts` (`remove`, `change`, `busy`) i `src/categories/problem.ts` (zamiana 409 na komunikat). Testy tego przepływu są w `tests/CategoriesView.test.ts` („CategoriesView: delete”) i `tests/ConfirmDialog.test.ts`.

## Zanim zaczniesz: w API nie ma dostawców

`apps/api/openapi-admin.json` nie ma żadnego endpointu dostawców. Są tylko `delivery-methods`, czyli metody dostawy. Zanim powstanie ekran, trzeba więc rozstrzygnąć dwie sprawy:

- **Co to jest „dostawca”.** Jeśli to nowy byt domeny, to jest decyzja DDD (agregat, moduł, reguła „otwarte zamówienia”). Potrzebuje specyfikacji w `docs/features/<funkcja>/` i Twojej akceptacji.
- **Kolejność prac.** Najpierw `DELETE /api/v1/admin/suppliers/{id}` w API. Kontrakt powinien być taki sam jak przy usuwaniu kategorii:
  - parametr `version` w zapytaniu;
  - 409 jako problem `type` z prefiksem `tag:piotrp321.github.io,2026:shop/problems/`, np. `supplier-has-open-orders`, z polskim `detail`;
  - 409 `…-modified` przy nieaktualnej wersji;
  - 404, gdy dostawca już nie istnieje.

  Potem `make -C apps/api openapi` i `make api-client`. Panel woła tylko wygenerowanego klienta.

Panel nie sprawdza sam, czy dostawca ma otwarte zamówienia. Najwyżej ukrywa przycisk według pola z API (np. `canDelete`), a o odmowie i tak decyduje API.

## Z jakich elementów to zbudować

1. **Przycisk w wierszu: `RowActions`** (`src/components/list/RowActions.vue`).
   - Akcja bez `to`/`href`, np. `{ key: "delete", label: "Usuń", icon: Trash2 }`.
   - `RowActions` sam nadaje nazwę dostępną „Usuń: <nazwa dostawcy>” i tooltip.
   - Akcję przekazujesz tylko wtedy, gdy rola może usuwać (`permissions.ts` wg `/me`). Akcji, której rola nie wykona, w ogóle nie ma na liście.
   - Zdarzenie `select` oddaje `key` **i element przycisku** (`trigger`). Zapamiętaj go w `onAction(key, row, trigger)` tak jak w `CategoriesView`.

2. **Okno: `ConfirmDialog`** (`src/components/ConfirmDialog.vue`), w trybie dla akcji, której API może odmówić:

   ```vue
   <ConfirmDialog
     v-model:open="deleteOpen"
     :title="`Usunąć dostawcę ${deleteRow?.name ?? ''}?`"
     description="Dostawca zniknie z listy. Nie można usunąć dostawcy z otwartymi zamówieniami."
     confirm-label="Usuń dostawcę"
     destructive
     :close-on-confirm="false"
     :busy="busy"
     :error="deleteError"
     :fallback-focus="headingElement"
     @confirm="confirmDelete"
   />
   ```

   - `close-on-confirm="false"`: okno zostaje otwarte po kliknięciu, a widok zamyka je sam (`deleteOpen = false`) dopiero po sukcesie. Przy odmowie okno nadal stoi i może ją pokazać.
   - `busy`: w trakcie żądania przycisk ma `aria-disabled`, a nie `disabled`. Zwykłe `disabled` zrzuciłoby fokus na `body`. `busy` blokuje też drugie kliknięcie.
   - `error`: komunikat 409 pojawia się w oknie jako `role="alert"` z `tabindex="-1"`, a fokus sam na niego przechodzi, więc czytnik ekranu go odczyta. Ten sam komunikat zgłoszony drugi raz też dostaje fokus.
   - „Wróć” ma fokus po otwarciu, więc Enter nie usuwa. Escape i „Wróć” oddają fokus na przycisk w wierszu.

3. **Fokus po sukcesie: `fallback-focus` + `focusAfterAction`** (`src/lib/focus.ts`).
   - Po udanym usunięciu wiersz znika, a z nim przycisk, który otworzył okno.
   - `ConfirmDialog` przy zamknięciu woła `focusAfterAction(opener, fallbackFocus)`. Przycisk jest już odłączony od strony (`isConnected === false`), więc fokus trafia na `fallback-focus`.
   - Podaj tam H1 z `PageHeader`: `header.value?.heading`, który ma `tabindex="-1"`. Tak robią `CategoriesView` (`headingElement`) i `PricesView`.
   - Bez `fallback-focus` fokus spadłby na `body`.

4. **Komunikat i toast.** Po sukcesie `toast.success("Usunięto dostawcę: <nazwa>")`: `vue-sonner` ma region `aria-live`. Odmowę zamień na tekst w małym module, np. `src/suppliers/problem.ts`, na wzór `categoryProblem`:
   - nazwa z `type` problemu;
   - `detail` z API albo polski tekst zapasowy („Dostawca ma otwarte zamówienia. Zamknij je, zanim go usuniesz.”);
   - inne kody, 403 i błąd sieci jako osobne, polskie komunikaty.

## Przebieg w widoku (wzór `confirmDelete`)

```ts
async function confirmDelete() {
  const row = deleteRow.value;
  if (row === null) return;
  deleteError.value = null;
  const outcome = await suppliers.remove(row.id, row.version);
  if (outcome.status === "deleted") {
    deleteOpen.value = false;      // closes; the focus goes to the H1 because the row is gone
    toast.success(outcome.message);
  } else {
    deleteError.value = outcome.message; // the dialog stays open, the focus goes to the alert
  }
}
```

W composable listy (np. `useSupplierList`), tak jak w `useCategoryScreen.change`:

- `busy` ustawiaj w `try/finally`.
- Wynik 2xx oznacza sukces i odświeżenie bieżącej strony przez `useCursorPager().refresh()`.
- Przy 409 „zmieniony” i przy 404 też odśwież listę.
- Wyjątek sieci zamień na komunikat, nie na wyjątek w widoku.

## Pułapki, o których łatwo zapomnieć

- **Własny przycisk zamiast `busy`.** `disabled` na przycisku w oknie w trakcie żądania gubi fokus. Używaj `busy` z `ConfirmDialog`.
- **`close-on-confirm` zostawione na `true`** (domyślne). Okno zamknie się przed odpowiedzią API, a 409 nie będzie gdzie pokazać.
- **Stary tekst w czasie zamykania.** Trzymaj wiersz do usunięcia w osobnym stanie (`deleteRow`/`panel`) i nie czyść go przy zamknięciu. Tak robi `CategoriesView`, żeby tytuł nie zmieniał się, gdy okno znika.
- **Ostatni wiersz strony.** Po usunięciu ostatniego rekordu na dalszej stronie `refresh` może zwrócić pustą stronę. Sprawdź, co wtedy robi `useCursorPager`, i czy `DataTable` pokazuje stan pusty, a nie „nic”. Fokus i tak idzie na H1.
- **Inny element zamiast przycisku.** Odbierz `trigger` z `select` i nie zgaduj elementu przez `document.activeElement` w widoku. `ConfirmDialog` sam zapamiętuje element z fokusem w chwili otwarcia, więc otwieraj okno synchronicznie w handlerze kliknięcia.
- **Logika w panelu.** Nie licz otwartych zamówień po stronie panelu i nie blokuj przycisku na podstawie własnych danych.

## Testy (Vitest, wzór `tests/CategoriesView.test.ts` i `tests/ConfirmDialog.test.ts`)

Zachowanie samego okna (fokus na „Wróć”, Escape, `aria-disabled`, fokus na alert) ma już testy w `ConfirmDialog.test.ts`. Testy widoku dostawców powinny sprawdzić:

1. Przycisk „Usuń: <nazwa>” jest tylko dla roli z uprawnieniem.
2. Sukces: `DELETE` z `version`, toast, odświeżenie listy, okno zamknięte, fokus na H1, bo wiersz zniknął.
3. 409 „otwarte zamówienia”: okno zostaje otwarte, komunikat w `role="alert"` ma fokus, lista się nie zmienia, wiersz zostaje.
4. W trakcie żądania (obietnica mocka niezałatwiona): przycisk ma `aria-disabled="true"`, drugie kliknięcie nie wysyła drugiego `DELETE`, fokus zostaje w oknie.
5. „Wróć” i Escape po odmowie: fokus wraca na przycisk w wierszu, który nadal istnieje.
6. 404 i 409 „zmieniony”: lista się odświeża, a komunikat jest po polsku.

Jeśli chodzi o metodę dostawy, a nie o nowego dostawcę, sprawdź najpierw, czy `delivery-methods/{id}` w ogóle ma `DELETE`. W `openapi-admin.json` usuwanie mają dziś tylko kategorie i promocje, więc i tak trzeba zacząć od API.

Niczego nie uruchamiałem i nie zmieniałem plików. Odpowiedź opiera się tylko na lekturze kodu.
