# CLAUDE.md – infra/k8s

Zasady chartu Helm, serwera i wdrożenia. Runbook: `README.md` w tym katalogu. Działanie celów i skryptów opisują
komentarze w `Makefile`, nagłówki skryptów w `scripts/` i `charts/shop/files/scripts/` oraz
`docs/features/deploy/spec.md` i `docs/features/deploy-ops/spec.md`.

## Chart a compose

- Chart odzwierciedla compose: zmiana usług, obrazów i ich wersji, zmiennych, transportów workera, sekretów
  (`infra/scripts/init-env.sh`) i realmów Keycloaka (`infra/keycloak/realms`) zmienia chart w tym samym PR. `make -C
  infra/k8s check` pilnuje kluczy sekretów, tagów i digestów obrazów oraz transportów; nowej zmiennej z wartością
  domyślną ani zmiany istniejącego klienta realmu nie wyłapie.
- Nowy sekret trafia do szablonu sekretu chartu i, gdy w repo jest certyfikat Sealed Secrets, zaszyfrowany
  `make -C infra/k8s seal-secrets` do `environments/prod/secrets/` w tym samym PR.
- Zmiana wersji obrazu w compose wymaga tego samego tagu i nowego digestu w `images.*` chartu (indeks multi-arch:
  `docker buildx imagetools inspect <obraz:tag> --format '{{.Manifest.Digest}}'`, komenda i wynik w opisie commita albo
  PR). PR Dependabota z obrazem compose uzupełnia się o tag i digest w chartcie na polecenie użytkownika. Wyjątki: obraz
  bez odpowiednika w chartcie (`curlimages/curl` w `rabbitmq-init`) zmienia się z wyjątkiem w
  `tests/test_workloads.py`; obraz powtórzony w `dockerfile_inline` (`garage-init`) ma ten sam tag co jego usługa albo
  `images.alpine`. Obraz Playwrighta zmienia się ręcznie razem z `@playwright/test`. `images.rclone` nie ma workloadu:
  używa go `apps/api/bin/upload-demo-photos`.
- Każdy pod ma domyślną odmowę ruchu przychodzącego i wychodzącego (`default-deny`); dozwolone przepływy to wiersze
  tabeli `$flows` w `charts/shop/templates/network-policies.yaml`: nowy workload albo połączenie dopisuje wiersz
  (`tests/test_network_policies.py` sprawdza, że każda usługa, którą pod nazywa, jest w jego przepływach). Job
  i CronJob, który łączy się z usługą zaraz po starcie, ma initContainer `shop.networkReady` (k3s odrzuca połączenia
  nowego poda przez ok. 200 ms) i wiersz w `tests/test_network_ready.py`.
- Repliki workerów są w `workers.*.replicas`; każda replika trzyma połączenie z Postgresem (budżet w komentarzu
  `postgres` w `charts/shop/values.yaml`). Job `make reindex` skaluje `worker-indexing` do `rebuildReplicas` i z
  powrotem; chart pilnuje `replicas <= rebuildReplicas <= maxReplicas`, a testy budżetu, że `maxReplicas` mieści się
  w węźle `prod`. Argo CD nie ma `selfHeal` w `root` i `shop`: ręczna zmiana na klastrze (`kubectl scale`) zostaje do
  następnej synchronizacji z gita.
- Logi i metryki idą do Grafana Cloud przez Alloy (aplikacja `monitoring`). Nowa usługa z danymi klientów albo
  sekretami w logach dostaje regułę maskowania i wiersz w `tests/log-corpus` w tym samym PR. Alloy czyta tylko sekrety
  `grafana-cloud` i `shop-exporter`; nowa metryka alertu albo eksportera trafia na listę dozwolonych w
  `argocd/apps/monitoring.yaml`.
- Realmy w klastrze aktualizuje wyłącznie Job `keycloak-config` (`docs/features/deploy/spec.md`, D9): zakłada brakujące
  zasoby i ustawia wartości z konfiguracji, niczego nie usuwa. Inna zmiana istniejącego klienta, roli albo ustawienia
  realmu wymaga ręcznego `kcadm` albo nowego kroku w Jobie.
- `kubeconform` czyta schematy z `infra/k8s/schemas/` i nie ma sieci; chart z nowym rodzajem zasobu albo nowa wersja
  Kubernetesa wymaga `sh scripts/fetch-schemas.sh` (lista rodzajów w skrypcie) i zacommitowanych plików. Brak schematu
  to błąd, `-ignore-missing-schemas` się nie używa.

## Serwer

- Serwer obsługuje się celami `Makefile` albo bezpośrednio `kubectl`, `helm` i `ssh`. Cele łączą się z klastrem przez
  `KUBECONFIG` (domyślnie `~/.kube/config`).
- Zgoda w rozmowie wystarcza do wykonania uzgodnionej operacji. Operacje kasujące albo zastępujące dane, zakładające
  konto albo zmieniające serwer (`generate`, `accounts`, `reindex`, `create-admin`, `otp-reset`, `bootstrap`, ręczne
  `kubectl delete`) wymagają wyraźnej zgody, która nazywa operację i host (dla `generate` także profil). Odczyt
  (`status`, `pg-top`, `kubectl get/logs`) agent wykonuje sam. Tryb nocny: `docs/features/night-mode/spec.md`.
- `load` z `LOAD_DATA` innym niż `seed` tylko po zgodzie: generator działa godzinami i zajmuje dziesiątki GB. Dane
  dostępu do puli zdjęć (`DEMO_PHOTOS_ENV_FILE`) agent nie czyta ani nie wypisuje; do klastra trafiają tylko zmienne
  odczytu (pilnuje tego `tests/test_load_script.py`).
- Kroki runbooka oznaczone „użytkownik” (zakupy, konta zewnętrzne, wartości sekretów, Cloudflare, rulesety, środowiska
  GitHuba, deploy key) nie są czynnością agenta.

## Wdrożenie i `deploy-images`

- Każdy push do `main` wdraża (`.github/workflows/deploy.yml`, `concurrency: deploy`): obrazy z SHA commita, snapshot
  z `environments/prod/values-images.yaml` na gałęzi `deploy-images` (śledzi ją Argo CD), oczekiwanie na `release`
  z `/health` API. Ręcznie: `gh workflow run deploy.yml --ref main [-f profiler=true]`; obraz `profiler` i
  `api-profiler` są tylko we wdrożeniu z `profiler=true`.
- `deploy-images` przesuwa wyłącznie `.github/scripts/deploy-ref.sh` deploy keyem z sekretu `DEPLOY_KEY` środowiska
  `production` (rulesety `tools/rulesets/deploy*.json`, repo ma jeden deploy key z zapisem). Cofnięcie wersji to revert
  na `main` albo ponowienie starszego przebiegu; obrazów ze snapshotów nie usuwa się z GHCR (test w `check`).
- Każdy sekret Actions poza `GITHUB_TOKEN` jest sekretem środowiska z polityką „tylko `main`” (test). Token map źródeł
  `SENTRY_AUTH_TOKEN` trafia do buildu sklepu i panelu wyłącznie jako `secrets:` (`docs/features/sentry/spec.md`, D10).
