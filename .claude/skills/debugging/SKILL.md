---
name: debugging
description: "Diagnoza problemu w tym stosie: gdzie szukać i które objawy tego środowiska mylą. Użyj, gdy test pada bez widocznego powodu, żądanie API daje nieoczekiwany błąd (401, 5xx), wiadomość Messengera nie jest obsłużona albo leży w `failed`, sklep pokazuje stare dane, stos nie wstaje, CI jest czerwone albo coś nie działa na serwerze demo (logi, Sentry, Grafana Cloud)."
---

# Diagnoza w tym stosie

Najpierw obserwacja, potem hipoteza: ustal, który proces zawiódł i z jakim komunikatem. Przyczynę potwierdza zmiana
jednego czynnika.

## Od objawu do pierwszego miejsca

- **Stos nie wstaje.** `make ps` (stan i health check usług), `docker compose logs --tail=200 <usługa>`. `make up`
  startuje po kolei (usługi, `make -C apps/api init`, workery); komunikat pokazuje, który krok padł.
- **Workery w pętli `Restarting`, w logu `could not translate host name "postgres"`.** Docker został zrestartowany
  przy działającym stosie: same wstają tylko workery (`restart: unless-stopped`), reszta usług leży. `make up` albo
  `make down` w katalogu tego stosu.
- **5xx albo dziwny 4xx z API.** Odpowiedź wytworzona przez PHP ma `X-Correlation-ID`; jego brak (np. 413 z Caddy)
  znaczy, że żądanie nie doszło do aplikacji. Log Monologa ma `extra.correlation_id`:
  `docker compose logs --no-log-prefix api worker worker-payments worker-scheduled worker-jobs worker-indexing | grep <id>`.
  Treść 5xx jest celowo ogólna, przyczyna tylko w logu. Ten sam identyfikator przechodzi przez workery (wiadomość ma
  `CorrelationIdStamp`), ale zamówienie, płatność i webhook to osobne wejścia HTTP, więc osobne identyfikatory.
  Trafienie w Varnishu identyfikatora nie ma.
- **Wiadomość nie obsłużona.** Czy działa worker jej transportu (`make ps`, skill `messaging`), czy się jeszcze ponawia,
  czy jest w `failed`: `docker compose exec api bin/console messenger:failed:show --stats`. Panel „Stan systemu”
  (`/system`), konsola RabbitMQ (`RABBITMQ_MANAGEMENT_PORT`), e-maile w Mailpicie (`MAILPIT_PORT`).
- **Sklep pokazuje stare dane.** Ustal warstwę: obiekt API albo HTML strony w Varnishu (nagłówek `X-Cache`, skill
  `store-caching`); sam sklep niczego nie trzyma. Listing odświeża się w oknie 30 s po zapisie w indeksie, `/`
  i `/szukaj` po TTL 30 s. Zmiana z pominięciem API nie unieważnia cache:
  `docker compose exec api bin/console storefront:cache:purge-all` (`--pages`: tylko HTML).
- **Sklep odpowiada 503 „Sklep jest chwilowo niedostępny”.** To strona Varnisha: render strony katalogu skończył się
  5xx (API, Elasticsearch, sklep) i nie było starej kopii; przyczyna w logu sklepu (`catalog_degraded`) i API. Rozjazd indeksu z bazą: `catalog:reindex`.
- **Wolno.** SPX i zapytania: skill `perf`.
- **CI czerwone.** `.github/scripts/ci-wait.sh <sha>` wypisuje czerwone joby, log: `gh run view <run> --log-failed`.
  Kod 5 skryptu to konflikt PR z bazą (rozwiąż na tej samej gałęzi i wypchnij), kod 3 brak przebiegu z innego powodu. Zakres liczy `scope.sh`, więc część jobów bywa celowo
  pominięta. Czerwony `e2e shard 2` może pochodzić z `make ci-after-e2e` (`grep -n CI_AFTER_E2E make/*.mk`, log mówi
  „ci-after-e2e: failed: …”). Czerwony kandydat `promote/*` naprawia się przez PR do `develop` i nowego kandydata
  (`docs/features/ci/spec.md`). Test zielony po ponowieniu na tym samym commicie to zgłoszenie `flaky`, nie nieszkodliwość; bez tego dowodu to regresja.
- **Serwer demo.** Wdrożoną rewizję podaje `release` z `https://api.<domena>/health`. Potem
  `make -C infra/k8s status HOST=…`, `kubectl -n shop get pods` i ekran „Stan systemu” panelu (`failed`). Dłuższe logi: Grafana Cloud, Explore (`namespace="shop"`).
  Błędy: Sentry, środowisko `demo` (trace'y domyślnie wyłączone: `sentry.tracesSampleRate` w
  `infra/k8s/environments/prod/values.yaml`; zdarzenie ma tag `correlation_id`, 4xx tam nie trafiają). Dostęp do Sentry
  i Grafany ma właściciel: poproś go o dane. Alerty: runbook `infra/k8s/README.md`, 7. i 9. Błędy Sentry i alerty
  Grafany z repozytorium mają issues z etykietą `autofix` (kolektor, `docs/features/observability-autofix/spec.md`):
  rekord takiego issue czytasz przez `github_trust.py autofix <nr>`, a naprawa w chmurze idzie skillem `autofix`.

## Objawy, które mylą

- **Testy API padają po zmianie commita albo konfiguracji, choć kod dobry.** Kontener testów ma skompilowany kontener
  poprzedniego commita (`APP_DEBUG=0`): usuń `apps/api/var/cache/test*`.
- **401 na każdym tokenie po nowym Keycloaku** (nowy stos w worktree, `make keycloak-reset`). Pula `cache.oidc` leży w
  `apps/api/var/cache` na bind mouncie, przeżywa `down` i trzyma klucze starego Keycloaka:
  `docker compose exec api bin/console cache:pool:clear cache.oidc`.
- **Zmiana w kodzie sklepu nie działa w `STORE_MODE=production`.** Powtórne `make up` nie przebudowuje sklepu:
  `docker compose restart store`. `make e2e` bez `STORE_MODE=production` pomija testy produkcyjne (`e2e/CLAUDE.md`).
  `next dev` w pętli HMR `restart` to cache `.next` z innych źródeł (`apps/store/CLAUDE.md`).
- **Worker po staremu po zmianie handlera.** Proces trzyma kod z chwili startu: `make up` (z tym samym `STORE_MODE`)
  odtwarza workery. Wiadomość zapisana w transporcie Doctrine przed zmianą pól albo nazwy klasy nie zdekoduje się
  (`apps/api/CLAUDE.md`, „Wiadomości”).
- **Wiadomości nie ma w `failed`, a nic się nie dzieje.** Może się jeszcze ponawiać albo czekać za długą kolejką
  wcześniejszego transportu tego samego workera (skill `messaging`). Kolejka stoi bez `failed`: nie działa worker.
- **Logowanie pracownika w Playwrighcie pada co drugi raz.** Kod TOTP jest jednorazowy w oknie 30 s. Keycloak nie
  blokuje kont; na serwerze 429 z ingressu to limit 30 żądań logowania na minutę na adres IP.
- **Test liczy szacunek zamiast liczby albo odczyt trwa minuty.** Planer bez `ANALYZE` po wycofanych transakcjach.
  `make -C apps/api test` czyści `TEST_TABLES`, `phpunit` wołany wprost nie.
- **PHPUnit przekracza `memory_limit` późno.** Kernel kompiluje się w procesie testów po usunięciu cache; cel `test`
  rozgrzewa go wcześniej (`warm-test-cache` w `apps/api/Makefile`).
- **Test współbieżności czeka ok. 30 s.** Brak `gc_collect_cycles()` przed forkiem.
- **Komenda konsoli na `medium` puchnie w pamięci.** Kolektory debugowania w dev: `--no-debug`.
- **Szum Playwrighta w `runtime-errors`:** `net::ERR_ABORTED`, drugi „Failed to load resource” tego samego zasobu,
  pusty `role=alert` Next.js (`e2e/CLAUDE.md`).
- **`all predefined address pools have been fully subnetted`:** za dużo stosów na hoście wyczerpało pule sieci Dockera.
  Zgłoś bloker, nie sprzątaj cudzych sieci.
- **Serwer:** `kubectl logs` ma tylko koniec logu (rotacja), całość w Grafana Cloud.
- **Pusty strumień Lokiego `{pod="…"}` dla każdego poda.** Chart `k8s-monitoring` zapisuje `pod` jako structured
  metadata, nie etykietę strumienia. Wybierz strumień etykietą (`{namespace="shop", container="elasticsearch"}`, lista:
  `/loki/api/v1/labels`), a poda filtruj po nim: `{namespace="shop"} | pod="elasticsearch-0"`.

## Izolowanie testu

- API: `make -C apps/api test PHPUNIT_ARGS='--testsuite <suita> --filter <Test>'` (suity: `unit`, `integration`,
  `demo-data`, `demo-data-orders`, `functional`); jednostkowe `make -C apps/api test-unit PHPUNIT_ARGS='--filter …'`.
- Sklep i panel nie przyjmują filtra pliku (`make -C apps/store test`, `apps/admin test`); sklep bez integracyjnych:
  `test-unit`.
- E2E: część CI odtwarza `STORE_MODE=production make e2e E2E_SHARD=<i>/2 E2E_SHARD_WEIGHTS=<wagi>`, wagi z kroku
  `make e2e` w `.github/workflows/ci.yml`; bez nich lokalna część ma inne pliki. Pojedynczy przypadek: `make e2e-agent`
  z `E2E_ARGS`. Test zielony sam, czerwony w zestawie, zależy od stanu innego pliku (`e2e/CLAUDE.md`, „CI”).

## Czego nie robić

- Nie osłabiaj, nie pomijaj ani nie usuwaj testu, żeby przeszedł; ponowienie nie jest naprawą.
- Nie usuwaj zasobów Dockera spoza swojego projektu Compose (`prune`, `docker rm`, `docker network rm`), także zatrzymanych.
- Operacje na serwerze: według `infra/k8s/CLAUDE.md`, „Serwer”.
- Nie wypisuj tokenów, haseł ani wartości z `.env.local` do raportu.
