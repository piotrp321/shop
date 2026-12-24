# Eval przeglądu kodu

Mierzalna odpowiedź na pytanie, ile znanych błędów tego repo łapie przegląd ASH (`/code-review` na `medium`,
`docs/adr/agentic-software-house.md`, punkt 3) i ile zgłasza fałszywych alarmów na zmianach bez znanego błędu. Wynik
ostatniego pomiaru: `docs/reports/review-eval-*.md`.

## Narzędzie

Eval używa wbudowanego `claude code-review eval` (skill `/eval-builder` Claude Code), bez własnej uprzęży. CLI
recenzuje każdy przypadek dokładnie tak, jak wyglądał przed poprawką (`base..head`), a sędzia (drugie wywołanie
modelu) dopasowuje komentarze przeglądu do zapisanych oczekiwanych znalezisk. Repo dokłada tylko:

- zbiór w `.claude/code-review/eval/` (`cases.yaml`, `config.yaml`; wyjątek w `.gitignore`, wyniki zostają lokalne
  przez `.gitignore` zbioru);
- cele `make review-eval` i `make review-eval-show` (`make/review-eval.mk`), żeby pomiar powtarzała jedna komenda.

Czego skill nie pokrywa i jak to rozwiązano: nie ma celu `make` (dodany cienki cel), nie loguje się sesją aplikacji
(potrzebny jednorazowy `claude auth login` na hoście), nie rozróżnia grup przypadków w podsumowaniu (grupa jest w
polu `source`, a podział w raporcie liczy `show --prs`).

## Ustawienia

| Ustawienie | Wartość | Dlaczego |
|---|---|---|
| `review.level` | `medium` | poziom przeglądu epiku w ASH |
| `reps` | 3 | trzy przeglądy na przypadek: przegląd jest niedeterministyczny, wynik to udział przeglądów, które zgłosiły znalezisko |
| model | `claude-opus-5-5` | model sesji ASH; ten sam dla przeglądu i sędziego (`MODEL` w `make`) |

## Przypadki

Każdy przypadek to jedna zmiana z dowodem w gicie, w jednej z trzech grup (pole `source`):

1. **Znalezione przed merge'em:** zakres commitów gałęzi `epic/*` od jej początku do commitu tuż przed commitem
   poprawek po przeglądzie (`source: epic/<nazwa>, review fix <sha>`). Oczekiwane znaleziska to błędy, które ten
   commit naprawił.
2. **Uciekły po merge'u:** squash PR do `develop`, który wprowadził błąd naprawiony później osobnym PR-em
   (`source: fixed in PR <N>`).
3. **Zdrowe:** squash PR do `develop` podobnego rozmiaru i obszaru, w którego dodanych liniach nie znaleziono
   późniejszej poprawki (`expected_findings: []`). „Zdrowy” znaczy „bez znanego błędu”, nie „bez błędu”.

Kryteria przyjęcia przypadku:

- błąd jest w kodzie na `head`, nie ma go na `base`, a rzeczywisty wołający do niego dochodzi;
- recenzent mógł go wykryć z diffu, repo na `head` i opisów commitów (także jako naruszenie reguły zapisanej
  w `CLAUDE.md` albo specyfikacji na `head`);
- odczuwalny dla użytkownika albo zespołu (`severity: important`); odpadają wygląd względem wzorca, same testy
  i typy, dokumentacja bez skutku, konfiguracja spoza repo i rzeczy niemożliwe do przewidzenia.

Znalezisko: `file` i `line` (zmieniona linia na `head`, najbliższa błędowi), `summary` (co się psuje i dlaczego),
`failure_scenario` (przykład ze zmyślonymi wartościami). Nazwa przypadku nie zdradza błędu (`pr-<N>` albo
`sha-<krótki head>`).

## Kryterium trafienia i miary

- **Trafienie:** sędzia uznaje, że komentarz przeglądu opisuje ten sam błąd w tym samym miejscu (dopasowanie
  semantyczne, nie tekstowe). Recall to udział oczekiwanych znalezisk złapanych w przeglądach.
- **Fałszywy alarm:** komentarz `important` na zdrowym PR, który niczego nie dopasował (extra). Extra można
  oznaczyć jako `real` (prawdziwy, niezapisany błąd) albo `not_worth_raising`; nieoznaczone liczą się jako szum.
- **Koszt i czas:** z podsumowania `run`/`show`. Koszt to wycena tokenów według cennika API, nie rachunek: sesje
  w ramach planu subskrypcji nie płacą za tokeny, a wycena nie obejmuje kosztu budowy zbioru.
- Wszystkie liczby w raporcie pochodzą z wydruku CLI; raport podaje komendę i nazwę przebiegu.

## Uruchomienie

```bash
make review-eval-show
```

```bash
make review-eval
```

`review-eval-show` drukuje rozmiar zbioru, szacunek kosztu i ostatni przebieg. `review-eval` uruchamia przebieg
(`SAMPLE=<n>` część przypadków, połowa zdrowych; `MAX_COST=<dolary>` limit; `CONTINUE=1` dokończenie przerwanego).
Przebieg trwa dłużej niż 2 minuty: sesja agenta uruchamia go jako zadanie w tle. Cele wymagają Claude Code 2.1.355 lub
nowszego (opcja `--model` w `code-review eval`) i przy starszej binarce kończą się komunikatem przed uruchomieniem;
`CLAUDE=<ścieżka>` wskazuje binarkę Claude Code, gdy `claude` w `PATH` jest starszą wersją.

## Utrzymanie

- Nowe przypadki, etykiety extra i strojenie `REVIEW.md` idą przez `/eval-builder`; `cases.yaml` zmienia się tylko
  przez `claude code-review eval init --add-cases`.
- Od 20 przypadków z błędem CLI odkłada jedną trzecią jako przypadki testowe, widoczne tylko w sumach: sesja, która
  stroi przegląd, nie czyta wtedy `cases.yaml`.
- Zmiana `REVIEW.md`, modelu albo poziomu przeglądu: dwa przebiegi bez zmian przed porównaniem (`show --compare`),
  bo pojedynczy przebieg nie odróżnia poprawy od przypadku.
