# Usuwanie dostawcy z listy: z czego to złożyć, żeby fokus nie uciekał

Najpierw jedna rzecz, którą sprawdziłem w repo: `git grep -i supplier` nie znajduje modułu dostawców ani w `apps/api/src`, ani w `openapi-admin.json`, ani w `apps/admin/src`. Ekran musi więc poczekać na endpoint usuwania (`DELETE /api/v1/admin/suppliers/{id}`, 409 przy otwartych zamówieniach). Po nim trzeba wyeksportować specyfikację (`make -C apps/api openapi`) i wygenerować klienta (`make api-client`). To nie jest drobna poprawka, więc zgodnie z CLAUDE.md najpierw idzie specyfikacja w `docs/features/<funkcja>/`, potem plan. Poniżej jest część panelu.

Wzór już istnieje: usuwanie kategorii w `apps/admin/src/views/CategoriesView.vue` (`confirmDelete`) i `src/categories/useCategoryScreen.ts` (`remove`). Dostawcę najlepiej zbudować tak samo.

## 1. Przycisk w wierszu: `RowActions`

- Akcja bez `to` i `href`, np. `{ key: "delete", label: "Usuń", icon: Trash2 }`, jest przyciskiem. `RowActions` emituje wtedy `select(key, trigger)`, a nazwa dostępna i podpowiedź brzmią „Usuń: <nazwa dostawcy>”.
- Jeśli rola nigdy nie może usuwać, nie przekazuj tej akcji wcale, zamiast ją wyłączać.
- W `@select` widok zapisuje, którego dostawcy dotyczy okno, np. `panel = { kind: "delete", row }`. Potem czyści `deleteError` i ustawia `deleteOpen = true`.
- `panel` zostaw po zamknięciu okna, tak jak w kategoriach. Inaczej tytuł zmieni się albo zniknie, gdy okno będzie się wygaszać.

## 2. Okno: `ConfirmDialog` z wyłączonym `close-on-confirm`

Odmowa 409 ma być powiedziana w oknie, więc ustawienia są takie jak w kategoriach:

```vue
<ConfirmDialog
  v-model:open="deleteOpen"
  :title="`Usunąć dostawcę ${deletePanel?.row.name ?? ''}?`"
  description="…skutek po polsku; usunąć można tylko dostawcę bez otwartych zamówień."
  confirm-label="Usuń dostawcę"
  destructive
  :close-on-confirm="false"
  :busy="busy"
  :error="deleteError"
  :fallback-focus="headingElement"
  @confirm="confirmDelete"
/>
```

Co z tego wynika dla fokusu (`src/components/ConfirmDialog.vue`):

- **Otwarcie.** Okno samo zapamiętuje element, który miał fokus w chwili otwarcia (przycisk w wierszu), a domyślny fokus ma „Wróć”. Nie przekazujesz mu wyzwalacza.
- **W trakcie żądania.** `busy` blokuje przycisk przez `aria-disabled`, nie przez `disabled`. Przycisk `disabled` oddałby fokus na `body`, więc nie dodawaj `disabled` w widoku. `busy` niech pochodzi z composable z jednym żądaniem naraz: w kategoriach drugie kliknięcie w trakcie zwraca „Poprzednia zmiana jeszcze trwa”.
- **Odmowa 409.** `confirmDelete` nie zamyka okna, tylko ustawia `deleteError` na polski komunikat. Okno pokazuje go w `role="alert"` z `tabindex="-1"` i przenosi na niego fokus, więc czytnik przeczyta odmowę.
  - Po „Wróć” albo `Escape` fokus wraca na przycisk „Usuń: …” w wierszu, bo wiersz nadal istnieje.
  - Ponowne potwierdzenie zaczyna od wyczyszczenia `deleteError`.
- **Sukces.** Widok sam zamyka okno (`deleteOpen = false`), pokazuje toast „Usunięto dostawcę: …” i przeładowuje listę. Wiersz znika, a z nim zapamiętany przycisk. `focusAfterAction` (`src/lib/focus.ts`) widzi, że przycisk jest odłączony, i przenosi fokus na `fallback-focus`, nigdy na `body`.
- **Element na `fallback-focus`.** To H1 z `PageHeader`: ma `tabindex="-1"` i udostępnia `heading`, np. `const headingElement = computed(() => header.value?.heading ?? null)`, jak w kategoriach.
- **Ręczne przesuwanie fokusu.** Jeśli gdzieś zamkniesz okno wcześniej niż po odpowiedzi API (tu nie powinno być takiej potrzeby), fokus przesuń sam przez `focusAfterAction(trigger, heading)`.

## 3. Logika żądania w composable, nie w komponencie

Wzoruj się na `change()` w `useCategoryScreen.ts`:

- Żądanie idzie przez wygenerowanego klienta (`getApiClient().DELETE(...)`). Nie pisz ręcznie typów odpowiedzi.
- 2xx: wynik `saved` z komunikatem, potem przeładowanie listy.
- 409 i inne odmowy mapuje funkcja w stylu `src/categories/problem.ts` na polski komunikat. Komunikat pochodzi z odpowiedzi API albo z mapy kodów, a front sam nie decyduje, czy dostawcę wolno usunąć.
- 404 (dostawca już zniknął): komunikat plus przeładowanie listy.
- Błąd sieci: komunikat „Nie udało się… Sprawdź połączenie z API.”.

## 4. Testy Vitest (jsdom)

Testy z wywołaniem API przed implementacją ekranu, zgodnie z TDD dla logiki aplikacji (composable i mapowanie odmowy).

- Okno Reka UI renderuje się w `document.body`. Montuj komponent z `attachTo: document.body` i czyść go po teście. Atrapy (`ResizeObserver`, `scrollIntoView`, przechwytywanie wskaźnika) są już w `tests/setup/jsdom-mocks.ts`. Wzory to `tests/CategoriesView.test.ts` i `tests/ConfirmDialog.test.ts`.
- Przypadki do pokrycia:
  1. Klik „Usuń: X” otwiera okno, a fokus jest na „Wróć”. „Wróć” albo `Escape` oddaje fokus przyciskowi w wierszu.
  2. Odpowiedź 409 zostawia okno otwarte. `[data-testid="confirm-error"]` ma komunikat i fokus, a wiersz zostaje.
  3. Odpowiedź wstrzymana: przycisk ma `aria-disabled="true"`, a drugie kliknięcie nie wysyła drugiego żądania. Dopiero potem zwalniasz odpowiedź.
  4. Sukces: okno się zamyka, jest toast, wiersza nie ma, a fokus jest na H1 (`document.activeElement`), nie na `body`.
  5. 404 i błąd sieci: komunikat w oknie, a przy 404 lista się przeładowuje.
  6. Rola bez prawa usuwania nie widzi akcji w wierszu.
- Dodatkowo, z listy jakości: obsługa samą klawiaturą i ekran 375 px. Ogólną weryfikację interfejsu opisuje skill `ui`.

## Otwarte decyzje (do specyfikacji, nie rozstrzygam ich tu)

1. **Model i endpoint dostawcy w API.** To decyzja DDD: agregat i to, jak sprawdzać „otwarte zamówienia” bez ładowania wszystkich zamówień, z myślą o skali z `docs/vision.md`.
2. **Czy usuwanie wysyła `version`.** W kategoriach wysyła i konflikt wersji też jest 409. Jeśli tak, to mapowanie musi odróżniać „ma otwarte zamówienia” od „zmieniony w międzyczasie” po typie problemu, nie po samym statusie. Konflikt wersji powinien też przeładować listę.
3. **Treść odmowy.** Do ustalenia, czy ma podawać liczbę otwartych zamówień albo link do nich. Jeśli link, to w oknie potrzebny jest dodatkowy element, na który da się przenieść fokus.
