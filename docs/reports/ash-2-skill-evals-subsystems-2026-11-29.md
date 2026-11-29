# Ewaluacja skilli ASH 2.0: security, debugging i podsystemy (2026-11-29)

Druga ewaluacja skilli projektu, dla dziesięciu skilli dodanych po pierwszej
(`docs/reports/ash-2-skill-evals-2026-11-29.md`): `security`, `debugging`, `persistence`, `messaging`, `search`,
`store-caching`, `store-bff`, `store-sentry`, `admin-patterns`, `admin-runtime`. Rewizja: gałąź PR
piotrp321/shop#1000, skille i pliki `CLAUDE.md` w stanie commita, który dodaje ten raport. Surowe odpowiedzi, oceny
i czasy: katalog [`ash-2-skill-evals-subsystems-2026-11-29/`](ash-2-skill-evals-subsystems-2026-11-29/).

## Metoda

Jak w pierwszym raporcie: `skill-creator`, Opus, każdy przypadek ze skillem i bez niego, odpowiedź to plan albo
diagnoza napisana tylko z odczytu repo, ocena przez Sonnet asercja po asercji, jeden przebieg na wariant. Wariant ze
skillem mógł czytać inne skille, na które jego skill wskazuje; wariant bez skilla nie mógł otwierać `.claude/skills/`.

Różnica względem pierwszej ewaluacji: osiem z tych skilli powstało z wiedzy wydzielonej z plików `CLAUDE.md` API,
sklepu i panelu. Wariant bez skilla nie ma więc tej wiedzy w instrukcjach wcale, tylko w kodzie, konfiguracji
i specyfikacjach. Wynik mówi, ile kosztuje niezaładowanie skilla, a nie o przewadze nad stanem sprzed podziału.

Jedna runda, 34 przebiegi. Drugiej rundy nie było: żadna niespełniona asercja nie wskazała wady skilla.

## Wynik

| Skill | Przypadek | Ze skillem | Bez skilla | Ze skillem: tokeny, czas | Bez skilla: tokeny, czas |
|---|---|---|---|---|---|
| `debugging` | `network-pool-and-401` | 4/4 | 4/4 | 90 tys., 55 s | 110 tys., 232 s |
| `debugging` | `price-change-not-visible` | 4/4 | 1/4 | 117 tys., 100 s | 125 tys., 246 s |
| `security` | `admin-endpoint-for-one-role` | 3/4 | 3/4 | 108 tys., 85 s | 110 tys., 96 s |
| `security` | `public-notify-endpoint` | 5/5 | 5/5 | 100 tys., 89 s | 144 tys., 270 s |
| `persistence` | `index-on-large-table` | 4/4 | 3/4 | 102 tys., 72 s | 116 tys., 106 s |
| `persistence` | `plan-test-for-new-sort-key` | 4/4 | 4/4 | 116 tys., 110 s | 136 tys., 117 s |
| `messaging` | `long-job-over-queue` | 4/5 | 4/5 | 113 tys., 112 s | 136 tys., 250 s |
| `messaging` | `subscriber-with-external-effect` | 5/5 | 5/5 | 109 tys., 99 s | 110 tys., 109 s |
| `search` | `new-facet-field` | 4/5 | 4/5 | 153 tys., 250 s | 141 tys., 254 s |
| `search` | `stale-document-after-price-changes` | 4/4 | 3/4 | 120 tys., 269 s | 139 tys., 251 s |
| `store-caching` | `new-read-on-product-page` | 3/4 | 3/4 | 111 tys., 188 s | 122 tys., 181 s |
| `store-caching` | `page-without-menu-in-production` | 4/4 | 4/4 | 95 tys., 132 s | 134 tys., 152 s |
| `store-bff` | `new-409-problem-type` | 3/4 | 3/4 | 99 tys., 53 s | 115 tys., 52 s |
| `store-bff` | `new-bff-write-route` | 5/5 | 5/5 | 119 tys., 110 s | 148 tys., 197 s |
| `store-sentry` | `sdk-options-after-upgrade` | 3/3 | 3/3 | 92 tys., 50 s | 96 tys., 61 s |
| `admin-patterns` | `delete-with-refusal-dialog` | 5/5 | 5/5 | 101 tys., 73 s | 114 tys., 89 s |
| `admin-runtime` | `new-runtime-url` | 4/4 | 3/4 | 96 tys., 52 s | 106 tys., 64 s |

| Skill | Ze skillem | Bez skilla | Tokeny ze skillem | Czas ze skillem |
|---|---|---|---|---|
| `debugging` | 8/8 | 5/8 | −12% | −68% |
| `security` | 8/9 | 8/9 | −18% | −52% |
| `persistence` | 8/8 | 7/8 | −14% | −18% |
| `messaging` | 9/10 | 9/10 | −10% | −41% |
| `search` | 8/9 | 7/9 | −3% | +3% |
| `store-caching` | 7/8 | 7/8 | −19% | −4% |
| `store-bff` | 8/9 | 8/9 | −18% | −34% |
| `store-sentry` | 3/3 | 3/3 | −4% | −19% |
| `admin-patterns` | 5/5 | 5/5 | −12% | −18% |
| `admin-runtime` | 4/4 | 3/4 | −9% | −19% |
| razem | 68/73 | 62/73 | −13% | −30% |

## Obserwacje

- **Jakość.** Wyraźną różnicę dał tylko `debugging`: bez skilla diagnoza „stara cena na listingu” pominęła cache
  istniejący tylko w buildzie produkcyjnym, to, że brak wiadomości w `failed` nie oznacza powodzenia, i śledzenie po
  identyfikatorze korelacji. `persistence`, `search` i `admin-runtime` różnią się jedną asercją. Pozostałe sześć
  skilli nie dało różnicy.
- **Wiedza wydzielona z `CLAUDE.md` nie ginie bez skilla.** Wariant bez skilla znajdował ją w kodzie, komentarzach
  konfiguracji i specyfikacjach funkcji. Niezaładowanie skilla podsystemu kosztuje więc mało jakości na zadaniach
  tego typu.
- **Koszt i czas.** Ze skillem odpowiedź kosztowała mniej tokenów w 16 z 17 przypadków i powstała szybciej w 14 z 17:
  skill jest mapą, więc model mniej szuka. Łącznie 1,84 mln wobec 2,10 mln tokenów i 1898 s wobec 2727 s.
- **Asercje, nie skille.** Trzy niespełnione asercje okazały się wadliwe i zostały poprawione w przypadkach po tej
  rundzie (wyniki w tabelach są sprzed poprawki): `messaging` nr 1 wymagała zdania usuniętego ze skilla jako reguła
  bez pokrycia w repo; `search` nr 3 karała uzasadniony projekt z osobnym polem marki; `store-caching` nr 2
  wymagała `React.cache` także tam, gdzie odczyt jest wołany raz. Asercji `security` nr 4 (walidacja wejścia nowego
  endpointu) i `store-bff` nr 4 (komunikat po polsku i test z dublerem) nie spełnił żaden wariant.

## Ograniczenia

- Jeden przebieg na wariant i ocena przez model; różnica jednej asercji mieści się w szumie oceny.
- Zadania to plany i diagnozy z odczytu repo, bez uruchomionego stosu i bez pisania kodu. Wartości skilla przy
  implementacji ta próba nie mierzy.
- Przypadki pisał autor zmian; trafność automatycznego wyboru skilla nie była mierzona.
- Koszt: 34 przebiegi na Opus (3,94 mln tokenów) i 8 ocen na Sonnet (0,84 mln), bez zużycia sesji prowadzącej.

## Katalog z surowymi wynikami

`<skill>/<przypadek>/eval_metadata.json` (polecenie i asercje w brzmieniu z tej rundy) oraz `with_skill/`
i `without_skill/` z `answer.md`, `grading.json` i `timing.json`.
