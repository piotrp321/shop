# NIGHT-MODE: autonomiczna praca sesji w oknie nocnym

Codziennie od 23:00 do 10:00 czasu polskiego (okno nocne) sesja Claude Code pracuje bez właściciela i bez czekania na
jego zgodę (skill `night`): sama merguje swój PR do `develop`, promuje `develop` do `main` (merge do `main` wdraża),
uruchamia na serwerze demo operacje, których potrzebuje jej praca albo wdrożenie (przebudowa indeksu, okno pomiarowe,
diagnostyka, otwarcie i zamknięcie sklepu), i rano zostawia właścicielowi jeden raport. Celem jest jak najwięcej
skończonej pracy do rana: sesja sama decyduje i rozwiązuje problemy, a krok, którego nie może wykonać, zapisuje do
raportu i robi dalej to, co od niego nie zależy. Poza oknem nocnym merge i operacje na serwerze zostają na polecenie
właściciela (`CLAUDE.md`, „Merge”, „Serwer, GitHub i bezpieczeństwo agentów”). Przebiegu bez żądania sesji nie ma.

## Decyzje właściciela

- N1. Wdrożenie nie wymaga zatwierdzenia: środowisko GitHub `production` nie ma wymaganego recenzenta; zostaje polityka
  gałęzi „tylko `main`” i sekret `DEPLOY_KEY` tylko w tym środowisku.
- N2. W oknie nocnym sesja może sama zmergować do `develop` własny PR i promować `develop` do `main`, co wdraża.
  Cudzych PR-ów nie merguje.
- N3. Po wdrożeniu i po operacji zmieniającej serwer sesja sprawdza serwer. Przy błędzie wysyła od razu powiadomienie
  na telefon z diagnozą i naprawia przyczynę zwykłą drogą (PR do `develop` albo revert własnej zmiany, promocja).
- N4. Okno nocne: codziennie 23:00–10:00 czasu polskiego. Nowy krok zaczyna się przed 10:00; rozpoczęty sesja kończy
  i przywraca poprawny stan serwera.
- N5. Raport: jedna prywatna strona (artefakt Claude) na sesję i noc, uzupełniana w trakcie, skończona najpóźniej
  o 10:00, i powiadomienie na telefon z linkiem. Wcześniejsze powiadomienie tylko przy awarii serwera (N3).
- N6. W oknie nocnym zgodę właściciela na operację na serwerze zastępuje potrzeba pracy sesji albo wdrożenia (m.in.
  `reindex`, `open`, `close`, okno pomiarowe i diagnostyka, wdrożenie z profilerem, ponowienie wiadomości z `failed`
  poza webhookiem płatności). Wyjątki niżej.

## Czego sesja w oknie nocnym nie robi

- Nie używa bypassu rulesetów (`--admin`, API, przeglądarka) i nie merguje niczego bez wymaganych zielonych checków.
- Nie merguje cudzych PR-ów do `develop` ani hotfixów do `main`.
- Bez zgody właściciela w rozmowie nie uruchamia `generate`, `accounts`, `create-admin`, `otp-reset` ani `bootstrap`.
  Kroków runbooka „użytkownik” nie wykonuje nigdy.
- Nie zmienia ustawień GitHuba (środowiska, rulesety, sekrety) ani VPS-a.
- Nie czyta treści z GitHuba z pominięciem bramki pochodzenia.
- Nie promuje zakresu, który wymaga operacji z wyjątków albo zawiera PR spoza wyniku bramki.

## Wymagane przed startem

- Środowisko `production` bez wymaganego recenzenta (N1). Źródło: użytkownik.
- Skill `night` w głównym checkoucie, który stoi na `develop` (sesja w worktree czyta z niego `.claude/skills`).
- Sesja działa w trybie uprawnień, który nie czeka na zgodę.

## Ryzyka

- Każda sesja z tokenem właściciela technicznie może zmergować do `main`, czyli wdrożyć, o dowolnej porze; poza oknem
  nocnym zabrania tego zasada w `CLAUDE.md` i ruleset `main` (wymagane `checks` i `e2e`).
- Operacja w nocy bez spojrzenia człowieka może zostawić sklep zamknięty albo wolniejszy do rana; etap demo dopuszcza
  przestój, a raport i kontrola po operacji podają stan.
- Dwie sesje w jednej nocy: promocja jednej niesie zmiany drugiej, a wdrożenie jednej może unieważnić pomiar drugiej;
  wdrożenia serializuje `concurrency` w `deploy.yml`, a raport podaje zmiany innych sesji w kandydacie.

## Kryteria akceptacji

1. Nocne wdrożenie na żądanie sesji: jej PR w `develop`, kandydat zmergowany do `main`, przebieg `deploy.yml` zielony,
   kontrola po wdrożeniu zielona, raport z linkiem na telefonie.
2. Zakres wymagający `reindex` nie wstrzymuje nocy: sesja wdraża, uruchamia `reindex`, sprawdza serwer i opisuje to.
3. Operacja z wyjątków (np. `generate`) się nie odbywa, a raport podaje ją z rekomendacją.
4. Poza oknem nocnym sesja nie merguje i nie uruchamia operacji na serwerze bez polecenia właściciela.
