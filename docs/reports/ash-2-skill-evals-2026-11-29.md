# Ewaluacja skilli ASH 2.0 (2026-11-29)

Pierwsza ewaluacja czterech skilli projektu (`design`, `qa`, `perf`, `ui`) przy ich utworzeniu. Rewizja: gałąź PR
piotrp321/shop#1000, skille z commita `cc734c1d` (runda 1 przypadku `perf` na skillu z `d981ce41`, przed poprawką).
Surowe odpowiedzi, oceny i czasy: katalog [`ash-2-skill-evals-2026-11-29/`](ash-2-skill-evals-2026-11-29/).

## Metoda

- Narzędzie: skill Anthropic `skill-creator` (przebiegi jako subagenci, ocena według jego instrukcji oceniającego).
  `claude plugin eval` nie nadawał się: uruchamia przypadek w pustym katalogu tymczasowym, bez repozytorium.
- Każdy przypadek dwa razy: ze skillem (subagent czyta `SKILL.md` i się do niego stosuje) i bez (zakaz otwierania
  `.claude/skills/`, `.claude/agents/` i `docs/features/ash-2/`). Oba warianty miały główny `CLAUDE.md`, pliki
  `CLAUDE.md` obszarów i kod; mierzona jest więc wartość skilla ponad resztę konfiguracji, nie ponad „goły” model.
- Model przebiegów: Opus. Odpowiedź to plan albo projekt napisany tylko na podstawie odczytu repo; niczego nie
  uruchamiano (na hoście pracowały inne sesje). Ocena: Sonnet, asercja po asercji, na samej treści odpowiedzi.
- Przypadki i asercje: `.claude/skills/<skill>/evals/<przypadek>/`. Jeden przebieg na wariant.
- Trzy rundy: (1) osiem przypadków; (2) ponowienie jednego przypadku `perf` po poprawce skilla, z asercją
  doprecyzowaną tak, żeby nie odrzucała uzasadnionych danych syntetycznych, wariant bez skilla oceniony ponownie na
  tej samej odpowiedzi; (3) dwa dodatkowe przypadki `qa` za zgodą właściciela.

## Wynik

Spełnione asercje; tokeny i czas jednego przebiegu (tokeny łącznie z odczytem cache, według powiadomień narzędzia).

| Skill | Runda | Przypadek | Ze skillem | Bez skilla | Ze skillem: tokeny, czas | Bez skilla: tokeny, czas |
|---|---|---|---|---|---|---|
| `design` | 1 | `refund-through-payment-provider` | 5/5 | 4/5 | 146 tys., 230 s | 127 tys., 148 s |
| `design` | 1 | `search-suggestions-at-scale` | 4/4 | 2/4 | 199 tys., 245 s | 134 tys., 162 s |
| `qa` | 1 | `new-role-blocked-in-api` | 4/4 | 4/4 | 96 tys., 92 s | 101 tys., 85 s |
| `qa` | 1 | `stock-import-rerun-and-bad-input` | 5/5 | 5/5 | 99 tys., 88 s | 107 tys., 98 s |
| `perf` | 1 | `orders-payment-filter-at-50m` | 4/5 | 4/5 | 147 tys., 160 s | 126 tys., 141 s |
| `perf` | 1 | `product-page-cache-before-implementation` | 5/5 | 4/5 | 116 tys., 124 s | 115 tys., 126 s |
| `ui` | 1 | `admin-supplier-dialog` | 6/6 | 3/6 | 126 tys., 96 s | 117 tys., 112 s |
| `ui` | 1 | `store-product-card-new-badge` | 5/5 | 3/5 | 109 tys., 99 s | 114 tys., 132 s |
| `perf` | 2 | `orders-payment-filter-at-50m` | 5/5 | 4/5 | 119 tys., 130 s | (odpowiedź z rundy 1) |
| `qa` | 3 | `small-text-change-stays-small` | 4/4 | 4/4 | 90 tys., 32 s | 87 tys., 34 s |
| `qa` | 3 | `stale-api-tests-and-staff-script` | 4/4 | 3/4 | 95 tys., 84 s | 112 tys., 157 s |

Razem po ostatniej rundzie każdego przypadku: `design` 9/9 i 6/9, `qa` 17/17 i 16/17, `perf` 10/10 i 8/10, `ui`
11/11 i 6/11. Tokeny ze skillem względem wariantu bez: `design` +32%, `qa` −7%, `perf` +9%, `ui` +2%.

## Obserwacje

- **`design`.** Bez skilla projekt podpowiedzi wyszukiwania odkładał pomiar skali na po implementacji API i zostawiał
  część decyzji produktowych bez rekomendacji albo rozstrzygał je po cichu. Ze skillem projekt jest dłuższy
  i droższy.
- **`ui`.** Bez skilla brakowało sprawdzenia najdłuższej wartości bez spacji, szerokości 768 i 320 px (panel) oraz
  768 i 1440 px (sklep) i wymogu obejrzenia zrzutów.
- **`perf`.** W rundzie 1 odpowiedź ze skillem proponowała dane syntetyczne (`generate_series`) bez odniesienia do
  generatora projektu. Poprawka skilla: dane najpierw z generatora, syntetyczne z uzasadnieniem i z potwierdzeniem
  na danych generatora. Po poprawce 5/5.
- **`qa`.** Listę scenariuszy model układa równie dobrze z samego `CLAUDE.md` i kodu. Przy pułapkach środowiska
  skill dał tę samą treść szybciej i krócej (6,9 tys. znaków wobec 11,2 tys.). Przy drobnej zmianie tekstu oba
  warianty ograniczyły weryfikację do celowanego sprawdzenia: skill nie wymusza pełnej weryfikacji na stosie.

## Ograniczenia

- Jeden przebieg na wariant i ocena przez model: wynik pokazuje kierunek, nie wielkość efektu. Dwie oceny tej samej
  odpowiedzi bez skilla w przypadku `orders-payment-filter-at-50m` różniły się tym, która asercja nie przeszła.
- Przypadki napisał autor skilli; asercje sprawdzają treść planu, a nie pracę na działającym stosie ani wynik
  w kodzie.
- Trafność automatycznego wyboru skilla nie była mierzona: skille ładują się z głównego checkoutu dopiero po
  merge'u.
- Koszt: 21 przebiegów na Opus i 6 ocen na Sonnet, około 3,1 mln tokenów w subagentach; bez zużycia sesji
  prowadzącej.

## Katalog z surowymi wynikami

`<skill>/runda-<n>/<przypadek>/eval_metadata.json` (polecenie i asercje w brzmieniu z danej rundy) oraz
`with_skill/` i `without_skill/` z `answer.md` (pełna odpowiedź), `grading.json` (ocena każdej asercji z dowodem)
i `timing.json`. W `perf/runda-2` wariant bez skilla to odpowiedź z rundy 1 oceniona ponownie.
