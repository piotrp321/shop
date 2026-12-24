# Eval przeglądu kodu, 2026-12-23

Ile znanych błędów tego repo łapie przegląd ASH (`/code-review` na `medium`) i ile zgłasza ważnych komentarzy na
zmianach bez znanego błędu. Metoda, kryteria przypadków i sposób powtórzenia: `docs/features/review-eval/spec.md`.

## Przebieg

| | |
|---|---|
| Przebieg | `2026-12-23T19-42-12Z` (`make review-eval`, pełny zbiór), 25 z 25 przypadków ocenionych |
| Zbiór | `.claude/code-review/eval/cases.yaml`: 17 przypadków z błędem (25 oczekiwanych znalezisk), 8 zdrowych PR-ów |
| Przegląd | `/code-review` (lokalny) w Claude Code 2.1.355, `claude-opus-5-5`, poziom `medium`, limit znalezisk domyślny, 3 przeglądy na przypadek (75), bez `REVIEW.md` |
| Sędzia | `claude-opus-5-5`; znalezisko jest złapane, gdy padło jako `important` w co najmniej 2 z 3 przeglądów |
| Rewizja repo | gałąź z `develop` na `f3844d69e`; przypadki recenzowane na własnych `base..head` |
| Czas | 20:42–21:40 (58 min, 4 przeglądy równolegle) |

Liczby poniżej to wiersze wydruku `claude code-review eval run`/`show` dla tego przebiegu, chyba że wiersz mówi
inaczej.

## Wynik

| Miara | Wartość (wydruk CLI) |
|---|---|
| Recall | `8 of 25 findings caught (5 more mostly as a nit)` |
| Margines | `recall could be 17% to 52% with 25 findings` |
| Szum na zdrowych PR-ach (po etykietach) | `5.6 comments per review of a healthy PR, 0.9 of them important (1 marked real and not counted, 22 marked not worth raising)` |
| Szum przed etykietami | `5.6 comments per review of a healthy PR, 1.0 of them important (23 important not labelled yet)` |
| Komentarze | `6.2 per review` |
| Koszt | `$100.01 for 75 reviews on claude-opus-5-5`; `Cost per review in the last run at level medium: $1.33` |

Koszt to wycena tokenów według cennika API, nie rachunek: przy subskrypcji Claude przebieg zużywa limit planu (potem
kredyty, jeśli są włączone). Wycena nie obejmuje budowy zbioru (przeszukanie historii i dowody przypadków przez
subagentów) ani próbki `2026-12-23T10-10-32Z` (6 przypadków, `$18.02 for 18 reviews`).

### Według grupy przypadków

Podział policzony z werdyktów CLI dla poszczególnych znalezisk (`show --json`, pole `bugs`), bo podsumowanie CLI
nie rozdziela grup:

| Grupa | Znaleziska | Złapane | Tylko jako nit | Pominięte |
|---|---|---|---|---|
| Uciekły po merge'u (PR #1192, #1164, #1038, #1326, #1506, #1062) | 6 | 4 | 1 | 1 |
| Znalezione przez przegląd przed merge'em (11 zakresów `epic/*`) | 19 | 4 | 4 | 11 |
| Razem | 25 | 8 | 5 | 12 |

Uciekłe błędy złapane: replik `store-checkout` ponad budżet węzła (#1164), brak `CHECKOUT_URL` w Jobie pomiaru
(#1038), `ci-wait.sh` czekający na workflow, który już nie biegnie dla `develop` (#1326), polityka sieci bez Joba
W13 (#1062). Tylko jako nit: statyczny import modułów Node w instrumentacji Edge (#1192, 2 z 3 przeglądów, żaden jako
`important`). Pominięty: selektor `job` alertu `PostgresExporterDown` niezgodny z etykietą Alloya (#1506).

### Szum i etykiety

Na 8 zdrowych PR-ach przegląd zgłosił 23 ważne komentarze w 24 przeglądach, w 16 różnych sprawach (po zgrupowaniu
komentarzy o tym samym). Najgłośniejsze: #1469 (konta pracowników, 6 spraw) i #1535 (symulator ruchu demo, 4 sprawy);
#1590 ma jedną sprawę zgłoszoną we wszystkich 3 przeglądach.

Etykiety nie pochodzą od właściciela. Na jego polecenie każdą sprawę ocenił niezależny subagent w świeżym kontekście
(dwa subagenty, Opus, effort `high`, tylko odczyt), na podstawie kodu przy `head` przypadku i specyfikacji; dostały same
zarzuty, zakresy commitów i definicje etykiet, bez celu liczbowego. Sprawę 14 sprawdziła dodatkowo sesja
koordynująca. Etykiety zapisano w CLI (`claude code-review eval label`): `real` to prawdziwy, niezapisany błąd,
`nwr` (`not_worth_raising`) to komentarz niewart zgłoszenia. Po etykietach CLI liczy ważne komentarze jako `1 marked
real and not counted, 22 marked not worth raising`.

| # | PR | Zarzut przeglądu | Etykieta | Uzasadnienie |
|---|---|---|---|---|
| 1 | #1590 | suma i strony listingu z odpowiedzi faset; osobny cache listy i faset daje 404 albo złą liczbę | nwr | lista i fasety mają wspólne tagi kategorii i `catalog` i czyszczą się razem; rozjazd najwyżej do TTL 60 s, przyjęty w `docs/features/search/spec.md`; 404 nie trafia do cache |
| 2 | #1447 | usunięta zapasowa linia „Zapisana kategoria” w formularzu promocji | nwr | przy błędzie drzewa picker pokazuje alert i blokuje pole, `categoryId` zapisuje się bez zmian, danych się nie traci |
| 3 | #1447 | tekst banera „pojawi się za dwa tygodnie” zostaje po publikacji; „Banner” | real (drobny) | po 14 dniach baner przez dwa tygodnie pokazuje na stronie głównej techniczny tekst z literówką; obecne na `develop`, poprawka w PR #1628 |
| 4 | #1447 | opóźnione komunikaty startu promocji przeżywają ponowny seed | nwr | stara wiadomość jest obsługiwana bez skutku (promocji o tym UUIDv7 nie ma albo granica nie pasuje) |
| 5 | #1448 | bez DSN Sentry nie ma `SENTRY_RELEASE` i znika „Wersja aplikacji” | nwr | specyfikacja wyglądu panelu pokazuje wersję tylko, gdy build ją ustawił; profil prod ma DSN i wersję |
| 6 | #1492 | współbieżne ponowienie z tym samym kluczem dostaje 503 po `statement_timeout` | nwr | tylko gdy pierwsza transakcja trwa ponad 3 s; jeden obiekt zachowany, 503 wycofuje klucz, panel traktuje 5xx jako nieznany wynik, kolejne ponowienie daje 200 |
| 7 | #1228 | `polish_stop` przed `asciifolding`: „kurtka juz” nic nie znajduje | nwr | kolejność celowa i opisana w specyfikacji wyszukiwania; odwrotna też by nie pomogła |
| 8 | #1535 | symulator kopiuje tekst odrzuconych albo prawdziwych opinii | nwr | treść pochodzi tylko od wygenerowanych klientów z puli generatora; specyfikacja ruchu demo dopuszcza powtórzenie treści |
| 9 | #1535 | `lowStock` sprawdzany per magazyn, zbędne albo podwójne dostawy | nwr | zarzut opiera się na złym schemacie: jeden wiersz stanu na wariant, suma ze wszystkich magazynów; przyjęcie z tym samym kluczem jest idempotentne |
| 10 | #1535 | po zerwaniu połączenia brak blokady doradczej, przebieg pisze dalej | nwr | `concurrencyPolicy: Forbid` wyklucza drugi przebieg, a realne zerwania zrywają też blokadę wstrzymania, więc generowanie kończy się błędem przed zmianą danych |
| 11 | #1535 | symulator moderuje opinie prawdziwych gości na kontach demo | nwr | moderuje tylko opinie wygenerowanych klientów, wyłączonych w Keycloaku i bez poświadczeń |
| 12 | #1469 | po nieudanym zapisie zużyty klucz idempotencji, ponowienie dostaje 409 | nwr | typowe odmowy zapadają przed zapisem znacznika; 409 po częściowej awarii przyjmuje specyfikacja kont pracowników |
| 13 | #1469 | odczyt z Keycloaka pod globalną blokadą zmian dostępu | nwr | zgodne ze specyfikacją kont pracowników; operacje rzadkie |
| 14 | #1469 | `sort=-lastName` stawia konta bez nazwiska na początku | nwr | fałszywy: konta bez nazwiska są ostatnie w obu kierunkach, jak w `openapi-admin.json` |
| 15 | #1469 | konto w Keycloaku powstaje przed ponownym sprawdzeniem uprawnień | nwr | kolejność zamierzona w specyfikacji; awaria zostawia konto bez uprawnień (fail closed) |
| 16 | #1469 | lista czyta bezpośrednich posiadaczy ról, szczegóły role złożone | nwr | projekt nadaje rolę admina tylko bezpośrednio (bez grup); skutek najwyżej flaga na liście, operacje odpowiadają 403 |

## Interpretacja

- Przegląd na `medium` łapie około jednej trzeciej znanych błędów (margines 17–52%); na grupie błędów, które
  uciekły po merge'u, złapał 4 z 6, ale sześć przypadków to za mało na pewny wniosek.
- Przypadki sprzed merge'a wypadły gorzej (4 z 19), choć wszystkie te błędy znalazł kiedyś przegląd. Możliwe
  przyczyny (hipotezy, niezmierzone): przegląd jest niedeterministyczny, a eval wymaga `important` w 2 z 3 przeglądów,
  podczas gdy pierwotny przegląd epiku był jednym przebiegiem; 4 z tych znalezisk padły tylko jako nit, w tym
  szczegóły interfejsu i reguły z `CLAUDE.md` (fokus, stany).
- Na zdrowych PR-ach przegląd daje 0,9 ważnego komentarza na przegląd przy około sześciu komentarzach w każdym
  przeglądzie; z 16 spraw tylko jedna okazała się prawdziwym błędem (drobnym), reszta to komentarze niewarte
  zgłoszenia, często sprzeczne ze specyfikacją funkcji, której przegląd nie czytał. Autor epiku i tak weryfikuje każde
  znalezisko przed poprawką (`CLAUDE.md`, „Przegląd”), więc szum kosztuje czas weryfikacji, nie błędne zmiany.
- Wniosek dla ASH: przegląd jest użyteczną, ale nie wystarczającą bramką; testy i weryfikacja na działającej
  aplikacji zostają obowiązkowe. Strojenie (`REVIEW.md` z regułami projektu) wymaga najpierw drugiego przebiegu bez
  zmian, który zmierzy wpływ przypadku (`Chance`), i powiększenia zbioru do około 20 przypadków z błędem.

## Ograniczenia

- Zbiór jest mały i niezrównoważony (17 przypadków z błędem, 8 zdrowych); jeden przebieg, bez pomiaru zmienności.
- „Zdrowy” znaczy „bez znanej poprawki w dodanych liniach”, nie „bez błędu”.
- Przypadki sprzed merge'a pochodzą z poprawek po przeglądzie, więc z założenia były wykrywalne przeglądem; przypadki
  uciekłe pochodzą z poprawek po merge'u. Obie grupy wybierała sesja, która je udowodniła z kodu; odrzucono 7
  kandydatów bez dowodu albo bez skutku dla zachowania, a jeden (`epic/api-input-contract-3`) CLI odrzuciło jako zakres
  wielu zmian.
- Sędzia to model: dopasowania dla `pr-1192` przeczytane ręcznie są zgodne z opisem błędu.
