# Runbook: od pustego serwera do działającego środowiska

Uruchomienie środowiska wdrożeniowego (`docs/features/deploy/spec.md`). Każdy krok ma znacznik:

- **agent** – wykonuje go Claude Code celem Makefile, `kubectl`/`ssh`/`helm` albo zmianą w repo (PR);
- **zgoda użytkownika** – agent opisuje, co zrobi, pyta w rozmowie i czeka na odpowiedź (firewall, operacje kasujące dane,
  zakładanie kont);
- **użytkownik** – robi to użytkownik sam (zakupy, konta zewnętrzne, wartości sekretów, Cloudflare, ruleset, środowiska
  `production`, `sentry` i `autofix`, deploy key, backup VPS-a); agent tego nie wykonuje.

Cele Makefile: komentarze w `Makefile`, zasady w `infra/k8s/CLAUDE.md`, „Serwer”. Opcje `ssh` (klucz, port): `SSH_OPTS="-i ~/.ssh/shop -p 2222"`.
`kubectl` łączy się z klastrem przez standardowy `KUBECONFIG` (domyślnie `~/.kube/config`): kopia
`/etc/rancher/k3s/k3s.yaml` z serwera przez `ssh`, z adresem serwera w polu `server`, albo `ssh <user>@<adres> 'sudo k3s kubectl …'`.
API k3s (port `6443`) przyjmuje połączenia tylko z adresów podanych w `API_ALLOW_FROM` przy bootstrapie (2.); z innego
adresu zostaje `ssh … 'sudo k3s kubectl …'` albo tunel `ssh -N -L 6443:127.0.0.1:6443 <user>@<adres>` z `server:
https://127.0.0.1:6443` w kopii kubeconfig (certyfikat k3s obejmuje `127.0.0.1`). Cele Makefile uruchamiają `kubectl`
w kontenerze w sieci `host` Dockera: przez tunel działają tylko tam, gdzie ta sieć sięga pętli zwrotnej komputera (Linux,
Docker Desktop z włączonym „host networking”).

Aplikacje Argo CD, Jobów, fale i reszta mechanizmu: `docs/features/deploy/spec.md`, uzasadnienie: `docs/adr/k3s-argo-cd.md`.

## 0. Przygotowanie

1. **użytkownik** – kupuje VPS (docelowo 8 vCore, 32 GB RAM, Ubuntu 26.04 LTS, BelgiumVM) i domenę; domena jest w Cloudflare
   (DNS). Zakłada konto Brevo. Powiadamia agenta o domenie i adresie IP serwera.
2. **użytkownik** – zapisuje odcisk klucza hosta SSH z panelu dostawcy (BelgiumVM), łączy się raz ręcznie (`ssh <user>@<adres>`) i porównuje
   odcisk (bootstrap odmawia nieznanego klucza hosta). Użytkownik serwera to konto administracyjne z kluczem SSH i `sudo`
   bez hasła (`sudo -n`), nigdy root: bootstrap wyłącza logowanie roota i logowanie hasłem, więc uruchomiony jako root
   odmawia przed zmianami. Na serwerze, który ma tylko roota, **użytkownik** zakłada konto raz (jako root):

   ```sh
   adduser --disabled-password --gecos "" <user>   # konto bez hasła: logowanie kluczem, sudo bez hasła
   install -d -m 700 -o <user> -g <user> /home/<user>/.ssh
   install -m 600 -o <user> -g <user> /root/.ssh/authorized_keys /home/<user>/.ssh/authorized_keys
   echo '<user> ALL=(ALL) NOPASSWD:ALL' > /etc/sudoers.d/90-<user> && chmod 440 /etc/sudoers.d/90-<user> && visudo -c
   ```

   i sprawdza w drugim terminalu, bez zamykania sesji roota: `ssh <user>@<adres> 'sudo -n true && echo ok'`. Obraz
   dostawcy dopisuje czasem przed kluczem roota opcje (`command="echo 'Please login as…'"`, `no-port-forwarding`):
   w kopii dla nowego konta linia zaczyna się od typu klucza (`ssh-ed25519`, `ssh-rsa`, `ecdsa-…`).
3. **agent** – ustawia domenę w `infra/k8s/environments/prod/values.yaml` (`global.domain`, host sklepu `global.storeSubdomain`) i nadawcę poczty (`mailer.from`,
   `keycloak.mailFrom`, jeśli ma być inny niż domyślny `zamowienia@`/`konto@<domena>`), PR do `main`; merge robi
   **użytkownik**. Merge do `main` uruchamia wdrożenie (`deploy.yml`, sekcja 7); job `deploy` działa w środowisku
   `production` (1.3), a bez sekretu `DEPLOY_KEY` tego środowiska kończy się z ostrzeżeniem (nic nie publikuje).

## 1. GitHub: obrazy, ruleset, środowiska `production`, `sentry` i `autofix`, deploy key

Wszystko **użytkownik** (wymaga uprawnień administratora repo).

1. Widoczność pakietów GHCR (pakiet powstaje przy pierwszym pushu obrazu i jest prywatny, a k3s pobiera obrazy bez
   `imagePullSecret`): pierwsze wdrożenie uruchom (`gh workflow run deploy.yml --ref main`), a gdy job `images` wypchnie obrazy,
   **od razu** ustaw pakiety `shop/api`, `shop/store`, `shop/admin`, `shop/elasticsearch`, `shop/keycloak` (i `shop/profiler`,
   jeśli powstał) na **publiczne** (Packages → pakiet → Package settings → Change visibility); GitHub nie udostępnia tego
   w API. Do tego czasu pody z nowymi obrazami czekają w `ImagePullBackOff` i ruszają same po zmianie widoczności, a job `deploy`
   czeka na gotową rewizję do 35 minut. Publiczność jest zgodna z licencjami: repozytorium jest publiczne, a zasoby motywów
   Keycloaka to fonty SIL OFL i zdjęcie z `THIRD_PARTY_NOTICES.md` aplikacji (`apps/admin`, `apps/store`). Nie włączaj retencji
   ani czyszczenia wersji pakietów: obrazy z digestami, do których odwołują się snapshoty `deploy-images`, są potrzebne do
   cofnięcia wersji.
2. Rulesety (każdy plik osobno; oba obejmują `deploy-images`):

   ```sh
   gh api repos/piotrp321/shop/rulesets -X POST --input tools/rulesets/deploy.json
   gh api repos/piotrp321/shop/rulesets -X POST --input tools/rulesets/deploy-push.json
   ```

3. Środowisko `production` i deploy key z prawem zapisu. Job `deploy` workflowu (jedyny, który używa `DEPLOY_KEY`) działa
   w środowisku `production`, a każdy sekret Actions poza `GITHUB_TOKEN` leży wyłącznie w środowisku, które przyjmuje tylko
   gałąź `main`. Środowisko trzeba skonfigurować **przed pierwszym przebiegiem** workflowu: GitHub zakłada brakujące
   środowisko sam i bez zabezpieczeń. Settings → Environments → New environment `production`:
   - **Required reviewers**: brak.
   - **Deployment branches and tags** → Selected branches and tags → reguła `main` z **Ref type: Branch** (nazwa gałęzi, bez wzorców i tagów; typ „Tag” dopuściłby tag `main`).
   - **Environment secrets**: `DEPLOY_KEY` (poniżej). Sekret repozytorium o tej nazwie nie może istnieć.

   Repo ma mieć **tylko jeden** deploy key, bo aktor `DeployKey` obejmuje każdy:

   ```sh
   ssh-keygen -t ed25519 -N '' -C shop-deploy -f /tmp/shop-deploy-key
   gh repo deploy-key list                      # powinno być puste
   gh repo deploy-key add /tmp/shop-deploy-key.pub --allow-write --title shop-deploy
   gh secret set DEPLOY_KEY --env production < /tmp/shop-deploy-key
   rm -f /tmp/shop-deploy-key /tmp/shop-deploy-key.pub
   ```

   Środowisko `sentry` (sekret `SENTRY_AUTH_TOKEN` map źródeł, sekcja 10, krok 4): Settings → Environments → New environment
   `sentry`, **bez** Required reviewers, **Deployment branches and tags** → Selected branches and tags → reguła `main` z **Ref type: Branch**;
   zakładane przed pierwszym wdrożeniem. Tak samo środowisko `autofix` (sekrety kolektora autofix, sekcja 10, krok 8),
   zakładane przed ustawieniem zmiennej `AUTOFIX_MODE`. Kolejny sekret Actions dostaje środowisko tylko dla `main` i trafia do listy
   `MAIN_ONLY_ENVIRONMENTS` w `infra/k8s/tests/test_deploy_workflow.py` razem z opisem tutaj; ustawień środowisk w GitHubie
   test nie widzi, więc te kroki użytkownik sprawdza sam.

4. **zgoda użytkownika** – uruchom wdrożenie ponownie: `gh workflow run deploy.yml --ref main` (obrazy z tagiem tego
   samego commita zostają). Krok publikacji tworzy gałąź `deploy-images`.
5. Próby rulesetów dla `deploy-images`:

   | Próba | Oczekiwany wynik |
   |---|---|
   | push zwykłym poświadczeniem użytkownika, np. `git push origin origin/main:refs/heads/deploy-images` | odrzucony („Repository rule violations”) |
   | usunięcie: `git push origin :refs/heads/deploy-images` | odrzucone |
   | force push starszego commita: `git push --force origin origin/main~1:refs/heads/deploy-images` | odrzucony |
   | push deploy keyem | przyjęty: to udany krok publikacji ze zwykłego runu; ręcznie nie pushujemy |
6. Rulesety merge'a `main-merge` i `develop-merge`: użytkownik merguje PR do `main` albo `develop` z pominięciem
   wymaganych checków na stronie PR (`docs/features/agent-security/spec.md`, R8). Ruleset zakłada i zmienia zawsze
   **użytkownik**, po merge'u zmiany pliku do gałęzi, której dotyczy:

   ```sh
   for name in main-merge develop-merge; do
     id="$(gh api repos/piotrp321/shop/rulesets --jq ".[] | select(.name == \"$name\") | .id")"
     gh api -X PUT "repos/piotrp321/shop/rulesets/$id" --input "tools/rulesets/$name.json"
     gh api "repos/piotrp321/shop/rulesets/$id" --jq '{name, bypass_actors, current_user_can_bypass}'
   done
   ```

   Bez terminala: Settings → Rules → Rulesets → `develop-merge` (albo `main-merge`) → **Bypass list** → Add bypass →
   rola **Repository admin** w trybie **For pull requests only** → Save changes. Oczekiwane: jeden aktor `RepositoryRole`
   5 (admin) w trybie `pull_request` i `current_user_can_bypass` równe `pull_requests_only`. Agent tej opcji nie używa
   (`CLAUDE.md`).

## 2. Serwer: bootstrap

1. **zgoda użytkownika** – agent opisuje, co zrobi na serwerze: zainstaluje pakiety (`ufw`, `unattended-upgrades`), ustawi
   `vm.max_map_count`, **włączy firewall `ufw`** (otwarte tylko SSH, a API k3s `6443` wyłącznie dla adresów
   z `API_ALLOW_FROM`; porty 80/443 chroni Cloudflare i `ipAllowList`), **ustawi sshd na logowanie wyłącznie kluczem, bez
   roota** (`/etc/ssh/sshd_config.d/00-shop.conf`), zainstaluje k3s w przypiętej wersji, Argo CD i kontroler Sealed Secrets oraz aplikację `root`. Firewall
   może odciąć SSH, jeśli sshd nie działa na porcie, na którym jest sesja (skrypt otwiera port bieżącej sesji).
   Użytkownik podaje adresy, z których ma działać `kubectl` (`API_ALLOW_FROM`: adresy albo sieci CIDR oddzielone spacją,
   nigdy `0.0.0.0/0`); bez nich port `6443` jest zamknięty dla internetu. Wdrożenie go nie potrzebuje (Argo CD działa
   w klastrze i sam pobiera z gita).
2. **użytkownik** – jeśli odtwarza środowisko z istniejącym kluczem Sealed Secrets, ma kopię klucza (plik YAML, zob. 4.).
3. **agent** (po zgodzie):

   ```sh
   make -C infra/k8s bootstrap HOST=<user>@<adres> [API_ALLOW_FROM="<adres albo CIDR> …"] [SEALED_KEY_FILE=<kopia klucza>]
   ```

   Idempotentny. Jako root, bez `sudo -n`, bez klucza SSH użytkownika w `~/.ssh/authorized_keys` albo na innym systemie
   niż Ubuntu 26.04 kończy się błędem przed zmianami. Każde uruchomienie ustawia reguły `6443` dokładnie według
   `API_ALLOW_FROM` (usuwa regułę „dla wszystkich” i reguły adresów spoza listy). Konfigurację sshd sprawdza (`sshd -t`)
   i odczytuje z powrotem (`sshd -T`) przed przeładowaniem; błędną albo nieskuteczną cofa i kończy się błędem. Otwarte
   sesje SSH zostają: przed zamknięciem bieżącej **użytkownik** sprawdza nowe logowanie w drugim terminalu
   (`ssh <user>@<adres> 'sudo -n true && echo ok'`).
   Zapisuje certyfikat kontrolera do `infra/k8s/environments/prod/sealed-secrets.pem`, gdy repo go nie ma. Gdy repo ma
   certyfikat, serwer porównuje go z certyfikatem kontrolera **przed** zastosowaniem aplikacji `root`: inny certyfikat to
   błąd (użyj kopii klucza albo zaszyfruj sekrety od nowa, zob. „Utrata klucza”). Kontroler nie rotuje klucza. Aplikacja
   `root` czeka na gałąź `deploy-images` (krok 1.4). Zmiana adresu serwera (`tls-san`) przy tej samej wersji k3s
   restartuje k3s.

   AppArmor na Ubuntu 26.04: profil `cri-containerd.apparmor.d` blokuje sygnały między procesami uruchomionymi przez
   exec (containerd/containerd#12886). Wpisy `apparmor="DENIED"` z `cri-containerd` (zwykle `signal`) w `sudo dmesg` to
   szum. Gdy sonda podu faktycznie zawodzi (pod `NotReady`, restarty) albo `create-admin` kończy się błędem z takimi
   wpisami, obejściem jest `securityContext.appArmorProfile: { type: Unconfined }` dla kontenera tej usługi w chartcie
   (PR, razem z testem `AppArmorTest` w `infra/k8s/tests/test_workloads.py`).
4. **użytkownik** – robi kopię klucza prywatnego kontrolera Sealed Secrets i trzyma ją poza repo i poza serwerem
   (menedżer haseł). To jedyna rzecz, której nie da się odtworzyć z repo:

   ```sh
   ssh <user>@<adres> 'sudo k3s kubectl -n kube-system get secret -l sealedsecrets.bitnami.com/sealed-secrets-key -o yaml' > sealed-secrets-key-backup.yaml
   ```

5. **agent** – commituje certyfikat (jest publiczny) w PR do `main`; merge robi **użytkownik**.
6. **agent** – kubeconfig: jak na początku dokumentu (standardowy `KUBECONFIG`); cele `create-admin`, `otp-reset`,
   `test-accounts`, `generate`, `open`, `close` i `reindex` używają go bez dodatkowych zmiennych.

## 3. Sekrety

Wymaga certyfikatu w repo (2.5).

1. **agent** – `make -C infra/k8s seal-secrets WHAT=shop`: klucze z `infra/scripts/init-env.sh` z losowymi wartościami do
   `infra/k8s/environments/prod/secrets/shop-secrets.yaml`. Istniejących kluczy nie zmienia. Hasło roli `exporter`
   (`EXPORTER_DB_PASSWORD`) pieczętuje też w `shop-exporter.yaml` (DSN dla eksportera Postgresa w Alloy): oba pliki powstają
   z jednej losowej wartości w jednym przebiegu. Zapieczętowanego hasła nie da się odczytać, więc `shop-secrets.yaml`
   z tym kluczem bez `shop-exporter.yaml` zatrzymuje skrypt; wtedy usuwa się z niego wiersz `EXPORTER_DB_PASSWORD`
   i uruchamia go jeszcze raz.
2. **użytkownik** – w Brevo (SMTP & API) tworzy klucz SMTP; w Cloudflare (SSL/TLS → Origin Server) wystawia certyfikat Origin CA
   dla `<domena>` i `*.<domena>` (PEM certyfikatu i klucza). W Grafana Cloud zakłada stos i token dla Alloy (9.).
3. **agent** – wpisuje adresy i identyfikatory instancji Grafana Cloud w `argocd/apps/monitoring.yaml` (PR; 9.).
4. **użytkownik** – wpisuje wartości w terminalu (bez echa, nigdy w argumentach, zmiennych ani rozmowie z agentem):

   ```sh
   make -C infra/k8s seal-secrets WHAT="brevo tls grafana"
   ```

   Login i klucz SMTP Brevo, certyfikat i klucz Origin CA wklejone w całości (do wiersza `END`), na końcu token Grafana Cloud.
   Plik już istniejący nie jest ponownie pytany ani zmieniany. Błąd niczego nie zapisuje.
5. **agent** – PR z plikami z `environments/prod/secrets/` (są zaszyfrowane); `make -C infra/k8s check` wymaga od tego
   momentu zaszyfrowanej wartości dla każdego klucza `init-env.sh`. Merge robi **użytkownik**.

Nowy sekret w przyszłości: klucz w `infra/scripts/init-env.sh`, szablon sekretu chartu i `make -C infra/k8s seal-secrets WHAT=shop`
w tym samym PR.

## 4. Cloudflare i poczta

Wszystko **użytkownik**.

1. DNS: rekordy `store` (host sklepu, `global.storeSubdomain`), `admin`, `api`, `auth`, `img`, `files` na adres serwera,
   **proxy włączone**; sama `<domena>` nie wskazuje na klaster (klaster jej nie obsługuje). SSL/TLS: tryb **Full (strict)**.
   Reguła cache dla całego hosta `img.<domena>`. Reguła **Bypass cache** dla całego hosta `files.<domena>` (pliki CSV panelu
   pod podpisanymi adresami, `docs/features/csv-transfer/spec.md`, S1, S4).
2. Cloudflare Access (opcjonalny, domyślnie wyłączony): aplikacja dla `admin.<domena>` z polityką Allow dla listy
   uprawnionych adresów e-mail i, nad nią, polityką Bypass dla Everyone. Polityka Bypass jest flagą: jest = Access
   wyłączony (domyślnie), usunięta = Access działa według listy; aplikacji i listy się nie usuwa. `auth.<domena>` zostaje
   bez Access (panel wymienia kod na token zapytaniem z innego originu); realm `backoffice` chronią hasło, TOTP i blokada
   brute force.
3. Brevo: domena nadawcy dodana i zweryfikowana; rekordy SPF i DKIM (z panelu Brevo) oraz DMARC w Cloudflare, np.
   `_dmarc` TXT `v=DMARC1; p=quarantine; rua=mailto:<adres użytkownika>`.
4. Zakresy Cloudflare w `ipAllowList`: **agent** sprawdza je co jakiś czas `make -C infra/k8s cloudflare-ips CHECK=1`; gdy lista
   się zmieniła, `make -C infra/k8s cloudflare-ips` przepisuje ją w `environments/prod/values.yaml` (PR, merge: **użytkownik**).
   Nieaktualna lista odcina nowe adresy Cloudflare (403 dla części ruchu).
5. Konta klientów (`customerAccounts: true`): przed wdrożeniem, które je włącza, reguła rate limiting w Cloudflare
   (Security → WAF → Rate limiting rules) ogranicza próby logowania, rejestracji i resetu hasła w realmie `shop` (SA-09):
   - nazwa `keycloak-shop-auth`;
   - wyrażenie `(http.host eq "auth.<domena>" and starts_with(http.request.uri.path, "/realms/shop/login-actions/") and http.request.method eq "POST")`;
   - 5 żądań na 10 s na adres IP, akcja Block na 10 s (plan Free: jedyny okres i czas blokady).

## 5. Pierwsze wdrożenie

1. Po merge'ach z 2.5 i 3.5 wdrożenie startuje z merge'em do `main` (albo `gh workflow run deploy.yml --ref main`,
   sekcja 7). Workflow publikuje snapshot `deploy-images`, a Argo CD synchronizuje `root`, `sealed-secrets`, `secrets`
   i `shop` (fale: kontroler, sekrety, sklep). Pierwsza synchronizacja na pustym klastrze trwa kilkanaście minut
   (Elasticsearch, migracje, wczytanie danych demo).
2. **agent** – `make -C infra/k8s status HOST=<user>@<adres>`: aplikacje `Synced`/`Healthy`, pody `Running`, Joby `Complete`.
   Nieudany Job wersji: log (`status`), poprawka w repo (nowa rewizja) albo usunięcie Joba
   (`kubectl -n shop delete job <nazwa>`) i synchronizacja aplikacji `shop` w Argo CD. Job `initialize` z błędem „mixed
   state” (przerwane wczytanie): **zgoda użytkownika**, potem `make -C infra/k8s generate PROFILE=seed` (kasuje dane sklepu
   i wczytuje seed od nowa; sekcja 11). Pod usługi stale `0/1` mimo działającej usługi: sonda (np. AppArmor, sekcja 2,
   krok 3), poprawka przez PR; po niej zwykle trzeba przerwać zawieszoną synchronizację i usunąć stary pod (sekcja 7).
3. **zgoda użytkownika** – pierwszy administrator panelu (Keycloak, realm `backoffice`):

   ```sh
   make -C infra/k8s create-admin LOGIN=<login> EMAIL=<e-mail>
   ```

   Zakłada użytkownika z rolą `admin` bez hasła i wysyła mu e-mail (Brevo) z akcją „ustaw hasło” (link ważny 12 h). Hasło
   ustawia **użytkownik** w przeglądarce.
4. **użytkownik** – włącza automatyczny backup VPS-a w panelu dostawcy (BelgiumVM). Klaster sam kopii nie robi (dane demo odtwarza `generate`).
5. **zgoda użytkownika** – weryfikacja originu (`docs/features/hardening/spec.md`, „Weryfikacja originu na serwerze”):
   limity API liczą się po `CF-Connecting-IP`, któremu można ufać tylko wtedy, gdy nic poza Cloudflare nie dociera do
   originu. Agent opisuje żądania i po zgodzie wysyła je z komputera spoza Cloudflare (`<IP>` – adres serwera):

   ```sh
   # Z pominięciem Cloudflare każdy host odmawia (403 z ipAllowList albo odrzucone połączenie, kod 000).
   for url in store.<domena>/ api.<domena>/health admin.<domena>/ auth.<domena>/realms/shop/ img.<domena>/; do
     host="${url%%/*}"
     curl -sk -o /dev/null -w "$url %{http_code}\n" --resolve "$host:443:<IP>" "https://$url"
   done
   # Przez Cloudflare z własnym CF-Connecting-IP: Cloudflare odrzuca takie żądanie sam (403, "error code: 1000").
   curl -s -w "\n%{http_code}\n" -X POST -H 'Content-Type: application/json' -H "Idempotency-Key: origin-check-spoof" \
     -H "CF-Connecting-IP: 203.0.113.1" -d '{}' "https://api.<domena>/api/v1/orders"
   # Bez podrabiania: limit złożenia zamówienia (10 na 15 min) liczy się na prawdziwy adres nadawcy, więc 11. żądanie
   # to 429, a nie kolejne 422.
   for n in $(seq 1 11); do
     curl -s -o /dev/null -w "%{http_code}\n" -X POST -H 'Content-Type: application/json' \
       -H "Idempotency-Key: origin-check-$n" -d '{}' "https://api.<domena>/api/v1/orders"
   done
   ```

   Oczekiwane: pierwsza pętla tylko `403` albo `000`; żądanie z podrobionym nagłówkiem `403` z `error code: 1000`;
   ostatnia pętla dziesięć razy `422`, potem `429`. Inny wynik to błąd do naprawy na publicznym demo
   (`docs/features/hardening/spec.md`, D19). Po teście adres nadawcy ma wyczerpany limit zamówień na 15 minut.

## 6. Sprawdzenia po uruchomieniu

| Sprawdzenie | Kto | Oczekiwany wynik |
|---|---|---|
| Żądanie na IP serwera spoza Cloudflare: `curl -sk -o /dev/null -w '%{http_code}\n' --resolve store.<domena>:443:<IP> https://store.<domena>/` | użytkownik (z komputera spoza Cloudflare) | `403` (`ipAllowList`) |
| `https://store.<domena>/` przez Cloudflare | użytkownik | sklep z paskiem „Sklep demonstracyjny…” i linkiem „Zaloguj się” (przy `customerAccounts: true`), nagłówek `X-Robots-Tag: noindex, nofollow` |
| `https://admin.<domena>/` | użytkownik | logowanie do panelu (Keycloak, hasło i TOTP); przy włączonym Access najpierw logowanie Cloudflare Access |
| E-mail z `create-admin` | użytkownik | dotarł (SPF/DKIM/DMARC bez ostrzeżeń), link działa |
| `https://auth.<domena>/realms/master/` | użytkownik | niedostępny (404); dostępne tylko `/realms/shop/`, `/realms/backoffice/`, `/resources/` |
| Próby rulesetów (1.5) | użytkownik | zgodnie z tabelą |
| `make -C infra/k8s status HOST=…` | agent | wszystko `Synced`, `Healthy`, Joby `Complete` |
| Reguły alertów w Grafana Cloud i punkt kontaktowy e-mail (9.) | agent, konto serwisowe i punkt kontaktowy: użytkownik | cztery reguły zarządzane przez Grafanę w folderze `agent/shop/…`, alert z reguły dochodzi e-mailem |
| Grafana Cloud (9.) | agent | metryki klastra i logi `namespace="shop"` są, logów `mailpit` nie ma, przegląd próbki logów bez sekretów i danych klientów |
| Sentry (10.): po wpisaniu DSN-ów i wdrożeniu | użytkownik | zdarzenia i trace'y w projektach `api`, `store` i `admin` z wersją (rewizja obrazu) i środowiskiem `demo`; przegląd próbki zdarzeń bez danych osobowych |
| AppArmor (sekcja 2, krok 3): na serwerze `sudo dmesg \| grep 'apparmor="DENIED"' \| grep -c cri-containerd` po `create-admin` | użytkownik | wpisy `signal` są oczekiwane (szum); cel kończy się sukcesem, a pody nie restartują się przez sondy |

## 7. Eksploatacja

- **Nowa wersja**: każdy push do `main` uruchamia `deploy.yml` (ręcznie: `gh workflow run deploy.yml --ref main`;
  postęp: `gh run list --workflow deploy.yml`, `gh run watch`). Job `images` buduje obrazy, job `deploy` (środowisko
  `production`) sprawdza render, publikuje snapshot na `deploy-images` i czeka, aż `https://api.<domena>/health` poda
  w polu `release` SHA commita, a sklep odpowie 200; Argo CD synchronizuje klaster. Przebiegi są szeregowane
  (`concurrency: deploy`, żaden nie jest anulowany). Błąd renderu albo migracji zatrzymuje wdrożenie, a poprzednia wersja
  działa dalej (aplikacja `Degraded`).
- **Cofnięcie wersji**: revert na `main` (wdraża się samo) albo ponowne uruchomienie starszego przebiegu wdrożenia.
  Schemat bazy nie musi być zgodny z poprzednią wersją kodu (etap demo, `docs/vision.md`); po zmianie niezgodnej trzeba
  ponownie wczytać dane (`generate`, **zgoda użytkownika**, sekcja 11). Awaryjnie **użytkownik** synchronizuje w UI Argo CD
  aplikację `shop` do starszej rewizji `deploy-images` (jej obrazy są w GHCR; bez `selfHeal` nie trzeba wyłączać `root`);
  zmiana zostaje do następnego wdrożenia z `main`.
- **Skan obrazów** (`.github/workflows/image-scan.yml`, Trivy): co tydzień i na żądanie
  (`gh workflow run image-scan.yml`) skanuje obrazy chartu i obrazy z `deploy-images`; czerwony przebieg to podatność
  `HIGH` albo `CRITICAL` z dostępną poprawką (tabela w podsumowaniu przebiegu). Naprawa: nowa wersja obrazu (compose
  i chart) albo obrazu bazowego naszego Dockerfile, zwykłym PR. Lokalnie: `make -C infra/k8s scan-images
  [IMAGES_VALUES=<plik>]`. Harmonogram działa z pliku na `main`. Przebieg nie jest wymaganym checkiem.
- **Zmiana na klastrze** (np. `kubectl -n shop scale deployment worker-indexing --replicas=N`) zostaje do następnej
  synchronizacji z gita, czyli do następnego wdrożenia (Argo CD nie ma `selfHeal`).
- **Profilowanie**: standardowe wdrożenie nie buduje obrazu `profiler` ani nie renderuje `api-profiler`. Na czas
  diagnozy: `gh workflow run deploy.yml --ref main -f profiler=true` (**zgoda użytkownika**), potem
  `make -C infra/k8s profiler ON=1|0` i `profiler-forward`; `api-profiler` znika przy następnym wdrożeniu bez tej opcji.
- **Diagnoza w chwili problemu** (odczyt, agent sam): `make -C infra/k8s pg-activity` (sesje Postgresa, kto na kogo
  czeka), `make -C infra/k8s hot-threads` (najbardziej zajęte wątki Elasticsearcha ze stosami), `make -C infra/k8s pg-top`.
  Plan zapytania wolniejszego niż 500 ms zapisuje `auto_explain` w logu poda: `kubectl -n shop logs postgres-0 | grep -A30
  'plan:'` (w Grafana Cloud linie planu są zamaskowane, bo plan niestandardowy niesie wartości parametrów). Zmiana
  `infra/postgres/postgresql.conf` (ConfigMap `postgres-config`) restartuje Postgresa przy wdrożeniu.
- **Trace'y Sentry na okno diagnostyczne** (**zgoda użytkownika**, nazywa operację i host): `make -C infra/k8s traces
  RATE=0.05` (sekcja 10), na koniec okna `RATE=0`.
- **Mapa strony** (`/sitemap.xml`, `/sitemaps/listing.xml`, `/sitemaps/products/<klucz>.xml`): pliki XML (gzip) w bucketcie
  `sitemaps` Garage'a, serwowane przez Varnish z końcówki WWW Garage'a (cache 1 godzina, tag xkey `sitemap`) za Traefikiem,
  bez PHP i bez Next.js. Pliki zapisuje komenda `catalog:sitemap:generate`: co godzinę CronJob `sitemap-generate`
  (`concurrencyPolicy: Forbid`) oraz na końcu `bin/seed-demo` i `bin/generate-demo`. Nieudany Job zostawia poprzednie
  pliki, więc alertu nie ma; bez plików adresy odpowiadają 404 do pierwszego przebiegu. Na żądanie:
  `kubectl -n shop create job sitemap-generate-reczne --from=cronjob/sitemap-generate`.
- **Przebudowa indeksu wyszukiwarki** – **zgoda użytkownika** (nazywa operację i host): `make -C infra/k8s reindex`.
  Potrzebna po zmianie definicji indeksu, gdy aktywny indeks ma inną liczbę shardów niż definicja (`setup` w Jobie `migrate`
  ostrzega o nim) i gdy indeks rozjechał się z bazą. Zmiana `elasticsearch.refreshInterval` przebudowy nie wymaga
  (stosuje ją `catalog:search-index:setup` w Jobie `migrate`). Cel sprawdza, że Deployment `worker-indexing` ma gotową
  replikę, uruchamia Job `reindex-<czas UTC>` z zawieszonego CronJoba `reindex` (`catalog:reindex --async --wait`; paczki
  zapisują równolegle repliki `worker-indexing`; Job skaluje je na początku do `workers.indexing.rebuildReplicas`
  i po końcu albo błędzie z powrotem do `workers.indexing.replicas`; w trakcie liczbę można zmienić
  `kubectl -n shop scale deployment worker-indexing --replicas=N`, najwyżej `workers.indexing.maxReplicas`) i sprawdza
  indeks po nim. Sklep działa w trakcie na starym indeksie. Tempo i kryterium: `docs/features/async-indexing/spec.md`, 12;
  limit Joba to 12 h. Wdrożenie zgodne (ta sama definicja indeksu i wersja formatu dokumentu) w trakcie przebudowy
  przechodzi, a niezgodne odmawia: Job `migrate` kończy się błędem („this deployment is incompatible with the rebuild”),
  a stara wersja i przebieg działają dalej. Takie wdrożenie wymaga najpierw końca przebiegu albo jego przerwania
  (`kubectl -n shop exec deploy/worker-indexing -- php bin/console catalog:reindex:abort`, **zgoda użytkownika**; przebieg
  żywy wymaga `--force`), potem usunięcia nieudanego Joba `migrate-<hash>` i synchronizacji `shop`. Wdrożenie w trakcie
  przebudowy może mieć tylko migracje, które stara wersja obsłuży (nowa tabela, kolumna z wartością domyślną albo
  dopuszczająca `NULL`). **Nie uruchamiaj `reindex` w trakcie wdrożenia** (od startu Joba `migrate` do gotowości wszystkich
  podów nowej rewizji). Restart Elasticsearcha może zakończyć przebieg błędem (alias bez zmian). Odmowa (kod 1, „nothing
  changed”): aktywny Job w przestrzeni nazw (poczekaj; Joby CronJobów `order-expiry` i `sitemap-generate` nie są powodem
  odmowy) albo nieczytelny indeks. Porażka (kod 1, „FAILED”): komunikat mówi, na którym indeksie jest alias, log Joba jest
  w wyjściu celu i w Grafana Cloud; po usunięciu przyczyny uruchom cel ponownie. Kod 2: stan aliasu nieznany,
  oba indeksy zostają; `catalog:search-index:setup` podaje indeks, na który alias nie wskazuje, a gdy to poprzedni,
  wyczyść cache (`storefront:cache:purge-all`). Przebieg
  w etapie finalizacji, bo jego wiadomość zginęła: `kubectl -n shop exec deploy/worker-indexing -- php bin/console
  catalog:reindex:resume`. Przebudowa pod normalnym ruchem jest dozwolona (`docs/features/search/spec.md`, „Zapisy w trakcie
  przebudowy”); dodawanie produktów w panelu jest w jej trakcie wstrzymane (409 `search-rebuild-running`).
- **Zmiana definicji indeksu wyszukiwarki** (okno serwisowe, **zgoda użytkownika** na każdy krok): wdrożenie wersji z nową
  definicją (`setup` w Jobie `migrate` ostrzega o indeksie starej definicji i wdrożenie przechodzi), potem przebudowa jak
  wyżej. Do przepięcia aliasu listing nie pokazuje poprawnych wyników ani faset, a zapisy reindeksacji do starego indeksu
  trafiają do `failed` (ponowienie po przebudowie, niżej). Wycofanie: revert na `main` i ponowna przebudowa.
- **Wiadomości w `failed`**: ekran „Stan systemu” w panelu pokazuje, które kolejki stoją i ile wiadomości leży w `failed`.
  Przegląd: `kubectl -n shop exec deploy/worker-scheduled -- bin/console messenger:failed:show`; po usunięciu przyczyny
  (poprawka w kodzie idzie normalnym PR i wdrożeniem) ponowienie `messenger:failed:retry <id> --force`, usunięcie
  `messenger:failed:remove <id>` (nie do cofnięcia; **zgoda użytkownika**). **Nigdy nie usuwa się wiadomości z webhookiem
  płatności**: jej utrata zostawia opłacone zamówienie jako nieopłacone; takie wiadomości tylko się ponawia po naprawie
  przyczyny. Ponowione wiadomości mają nowe ID, a przerwanie procesu może zostawić duplikat (obsługa jest idempotentna).
  Stojąca kolejka bez wiadomości w `failed` to worker, który nie działa (`WorkloadNotReady`, log poda w Grafana Cloud).
  - **Zator `worker-payments`**: webhook czekający dłużej niż okno webhooków (5 minut) przegrywa z anulowaniem
    (`ExpireUnpaidOrder`, potem `order-expiry`), więc zamówienia po terminie są anulowane także wtedy, gdy webhook ich
    opłacenia czeka w kolejce `payment_simulator`. Po przywróceniu workera **agent** sprawdza w logach `api` w Grafana Cloud
    z okresu zatoru wpisy poziomu `error` „Payment webhook: the payment cannot pay its order and requires a manual refund.”
    (pola `orderId`, `paymentId`, `reason`: `order_cancelled`, `paid_after_deadline` albo `duplicate`) i zgłasza
    zamówienia użytkownikowi do zwrotu (rejestru zwrotów nie ma); sam zwrotów nie wykonuje.
- **Argo CD i inne narzędzia** (bez publicznego adresu): `ssh -L 8080:localhost:8080 <user>@<adres> 'sudo k3s kubectl -n argocd
  port-forward svc/argocd-server 8080:80'`, hasło w sekrecie `argocd-initial-admin-secret`.
- **Utrata klucza Sealed Secrets**: bez kopii (2.4) sekretów z repo nie da się odszyfrować. Nowy certyfikat: usuń
  `environments/prod/sealed-secrets.pem` i pliki z `environments/prod/secrets/`, `bootstrap` bez kopii klucza, ponownie
  sekrety (3.), a bazy zainicjowane starymi hasłami wymagają ponownego wczytania danych (`generate`, sekcja 11). Wymaga
  **zgody użytkownika**.
- **`PostgresExporterDown`** (`warning`): eksporter Postgresa w Alloy od 15 minut nie łączy się z bazą albo nie wysyła
  metryk, choć pod `postgres` jest gotowy; do tego czasu `PostgresTransactionTooLong` nie działa. **Agent** sprawdza log Alloy
  w aplikacji `monitoring` (komponent `prometheus.exporter.postgres`: błąd hasła wskazuje sekret `shop-exporter`, brak
  komponentu zmianę manifestu) i liczbę połączeń (`pg_stat_activity` przez `kubectl -n shop exec statefulset/postgres -- psql
  -U shop -d shop`): wszystkie zajęte znaczą, że sklep też nie dostaje nowych połączeń. Zakończenie długich sesji albo
  poprawka sekretu (PR) to decyzja **właściciela**.
- **`ReleaseJobFailed`** (`warning`, etykieta `job_name`): Job wersji `garage-init`, `keycloak-config`, `initialize` albo
  `purge-caches` skończył się błędem po ponowieniach albo przekroczył `activeDeadlineSeconds` (np. utknął na wywołaniu poza
  bazą); aplikacja `shop` w Argo CD jest `Degraded`, a wdrożenie czeka tylko na `/health` API, więc Joby fal 2 i 3 nie dają innego
  sygnału. **Agent** czyta log Joba (`kubectl -n shop logs job/<job_name>`). Po poprawce (PR albo usunięta przyczyna, np.
  niedostępna usługa) ponowienie to `kubectl -n shop delete job <job_name>` i synchronizacja aplikacji `shop`; alert gaśnie,
  gdy nieudanego Joba nie ma. Usunięcie Joba na serwerze wymaga zgody **właściciela**.
- **`OrderExpiryFailed`** (`critical`, CronJob `order-expiry`; do ok. 15 minut): Job wygaszania zamówień po terminie,
  zamykania porzuconych płatności i retencji danych osobowych (`ordering:expire-overdue`, `payment:close-abandoned`, potem
  `ordering:anonymize-expired`, `invoicing:anonymize-expired`, `invoicing:forget-deleted-accounts`, `customer:forget-deleted-accounts` i retencja dziennika zmian
  `backoffice:audit-purge`, zawsze wszystkie) kończy się błędem; dwa `forget-deleted-accounts` pytają Keycloaka o konta klientów, więc jego niedostępność też daje ten alert. **Agent** czyta
  log nieudanego Joba (`status`, sekcja „logs of the failed jobs”; dłuższą historię ma Grafana Cloud): wskazuje
  identyfikator zamówienia albo płatności, której przebieg nie obsłużył (błąd stanu rezerwacji, niedostępny dostawca
  płatności, baza), albo przekroczony limit czasu (duża zaległość: kolejne przebiegi ją nadrabiają). Jedna z przyczyn to
  wpis `payment:close-abandoned: the order of the payment could not be read` (pola `paymentId`, `orderId`, `reason`):
  zamówienie płatności `pending`, którego Ordering nie potrafi odczytać; każdy kolejny przebieg kończy się tym samym
  błędem (kod 2), więc alert pali się, dopóki dane się nie zmienią; to błąd danych do decyzji **właściciela** (naprawa
  albo zamknięcie płatności). Przyczynę usuwa poprawka w kodzie (PR, wdrożenie) albo decyzja właściciela. Ponowienie to
  nowy Job z CronJoba: `kubectl -n shop create job --from=cronjob/order-expiry order-expiry-reczny-$(date +%s)`; jego
  sukces gasi alert. Alert gaśnie po następnym udanym Jobie.
- **`CronJobFailed`** (`warning`, etykieta `cronjob`: `sitemap-generate`, `cart-purge-expired` albo `transfers-purge`): przebieg
  CronJoba skończył się błędem po ponowieniu i nie było po nim sukcesu. Zdrowie tych CronJobów i `order-expiry` w Argo CD jest zawsze
  `Healthy`, więc wdrożenie trwa dalej, a awarię widać tylko tu. **Agent** czyta log nieudanego Joba (`status`, „logs of the failed jobs”):
  typowe przyczyny to niedostępna usługa (`network-ready` czekał 180 s), błąd Garage przy zapisie mapy strony albo przekroczony
  `activeDeadlineSeconds`. Każdy z tych przebiegów można powtórzyć: następny termin harmonogramu albo nowy Job
  `kubectl -n shop create job --from=cronjob/<cronjob> <cronjob>-reczny-$(date +%s)`; jego sukces gasi alert. Do tego czasu
  sklep działa: mapa strony zostaje poprzednia, a wygasłe koszyki i eksporty czekają na usunięcie.
- **Pozostałe alerty**: `NodeDiskFull` (system plików węzła zajęty w ponad 85% przez 10 minut: miejsce zwalnia albo dysk
  powiększa **użytkownik**), `ClusterSilent` (brak metryk klastra przez 15 minut: serwer, k3s albo Alloy; `status`
  i panel dostawcy), `WorkloadNotReady` (Deployment albo StatefulSet w `shop`, w tym Redis, ma mniej gotowych replik niż
  oczekiwane albo go nie ma przez 10 minut; etykieta `deployment` albo `statefulset` mówi który: `status`, zdarzenia
  i log poda). Awarie Redisa limiterów i kolejek nie mają osobnych alertów: ostrzeżenia kanału `cache` w logach `api`
  i `WorkloadNotReady`.
- **Restart serwera**: k3s i usługi wstają same, dane na wolumenach zostają.
- **Poprawka nie wchodzi, bo synchronizacja wisi**. Argo CD nie zaczyna nowej synchronizacji aplikacji, dopóki trwa
  poprzednia, a ta czeka bez końca na zdrowie zasobu, którego stara wersja nigdy nie będzie zdrowa. Objaw: `status`
  pokazuje `shop` jako `OutOfSync`/`Progressing` mimo nowego snapshotu `deploy-images`. Sprawdzenie:

  ```sh
  ssh <user>@<adres> 'sudo k3s kubectl -n argocd get application shop -o jsonpath="{.status.operationState.phase} {.status.operationState.syncResult.revision} | sync={.status.sync.revision} | {.status.operationState.message}{\"\n\"}"'
  ```

  `Running` ze starą rewizją, inną niż `sync=`, i komunikatem `waiting for healthy state of …` oznacza zawieszoną operację.
  Przerwanie (to samo co `argocd app terminate-op shop`):

  ```sh
  ssh <user>@<adres> 'sudo k3s kubectl -n argocd patch application shop --type merge -p "{\"status\":{\"operationState\":{\"phase\":\"Terminating\"}}}"'
  ```

  Automatyczna synchronizacja zaczyna od razu nową operację na bieżącej rewizji. Dane, wolumeny i sekrety zostają.
- **Pod StatefulSetu, który nigdy nie był gotowy, nie dostaje nowej wersji**. Kontroler StatefulSetu czeka na gotowość
  starego poda przed jego wymianą, więc poprawka sondy albo obrazu nie dociera do niego sama. Gdy nowy szablon jest już
  w StatefulSecie, pod usuwa się ręcznie (wolumen z danymi zostaje): `kubectl -n shop delete pod <nazwa>-0`.
- **Przeciążenie wyszukiwarki i sklepu** (`docs/features/overload-protection/spec.md`, R5): każda odmowa i każda lista bez
  danych to jedno zdarzenie w logach w Grafana Cloud (Explore, źródło logów stosu); alertu z treści logów nie ma:
  - listing i lista produktów panelu bez wyszukiwarki, według przyczyny (`no_slot`, `timeout`, `connection`, `rejected`, `unavailable`):
    `sum by (cause) (count_over_time({namespace="shop", container="api"} |= "search_unavailable" | json cause="context.cause" [5m]))`;
  - odmowy list zamówień i klientów panelu: `sum(count_over_time({namespace="shop", container="api"} |= "panel_query_refused" [5m]))`;
  - odczyty strony katalogu sklepu, które zakończą render wyjątkiem: lista nieosiągalna (`unavailable`) albo bez ofert (`read_failed`):
    `sum by (kind, cause) (count_over_time({namespace="shop", container="store"} |= "catalog_degraded" | json [5m]))`.
  Pojedyncze zdarzenia przy wdrożeniu albo przebudowie indeksu są oczekiwane. Ciągła seria `no_slot` przy zdrowej
  wyszukiwarce to ruch ponad przepustowość; `timeout` i `connection` to stan Elasticsearcha (pod `elasticsearch-0`).
- **Dwa serwery sklepu**: BFF koszyka (`/api/cart`), kasę, logowanie i paczki JS (`/_next/static`) obsługuje Deployment
  `store-checkout`, resztę stron `store` (w tym powłokę `/cart`, stronę Varnisha); (ten sam obraz, reguły w `templates/ingress.yaml`); przełączniki wdrożenia są w HTML każdej strony, więc zmienia je `purge-caches`. Restart albo OOM `store` nie
  zatrzymuje zakupów; logi kasy są w kontenerze `store-checkout`. HTML stron katalogu cache'uje wyłącznie Varnish
  (`docs/features/frontend-cache/spec.md`); restart Varnisha to pusty cache, a Job `purge-caches` czyści strony po każdym
  wdrożeniu. Gdy `store` nie odpowiada, Varnish serwuje zapisaną stronę do godziny (`X-Cache: STALE`), a bez niej stronę 503.

### TOTP panelu i przełączanie Cloudflare Access

TOTP panelu (`docs/features/admin-totp/spec.md`) jest wymagane od każdego konta bez wyjątku. Globalny obowiązek, wyjątek
konta i reset TOTP zmienia administrator panelu („Pracownicy”, „Ustawienia”); stan jest w Keycloaku, a wdrożenie ani
ponowny Job `keycloak-config` go nie zmieniają.

1. Zgubiony telefon jedynego administratora (**zgoda użytkownika**, która nazywa operację, login i host, także w nocy):
   `make -C infra/k8s otp-reset LOGIN=<login>` usuwa poświadczenia OTP konta i kończy jego sesje; konto bez wyjątku
   konfiguruje TOTP przy następnym logowaniu. Brak konta: kod 3 bez zmian.
2. Job `keycloak-config` kończy się błędem „the pinned login flow browser-totp … is not of the shape of the repository”
   (ręczna zmiana albo zmiana po aktualizacji Keycloaka; nic nie zmienił), **użytkownik**: w podzie Keycloaka
   (`kubectl -n shop exec -it deploy/keycloak -c keycloak -- sh`, potem `kcadm.sh config credentials --server
   http://localhost:8080 --realm master --user "$KC_BOOTSTRAP_ADMIN_USERNAME"` z hasłem z `$KC_BOOTSTRAP_ADMIN_PASSWORD`)
   przywraca kształt podany w błędzie: `kcadm.sh get authentication/flows/browser-totp/executions -r backoffice` pokazuje
   `id` i `priority` wykonań, a `kcadm.sh update authentication/flows/browser-totp/executions -r backoffice -b
   '{"id":"<id>","requirement":"<wymaganie>","priority":<priority>}'` ustawia wymaganie. Potem usunięcie nieudanego Joba
   `keycloak-config-<hash>` i synchronizacja `shop` w Argo CD.
3. Konta testowe panelu (`test-admin`, `test-support`, `test-warehouse`, `test-marketing`, bez TOTP; T12): Job
   `keycloak-config` zakłada brakujące, w `prod` wyłączone. Hasło to `PANEL_TEST_PASSWORD` z `shop-secrets`.
   - **agent** w ramach zgody na okno pomiarowe: na początku okna `make -C infra/k8s test-accounts ON=1`, na końcu `ON=0`
     (wyłącza konta i kończy ich sesje), także po przerwanym albo nieudanym pomiarze. Sesja, która zobaczy konta włączone
     poza oknem pomiarowym (ostrzeżenie `status`), wyłącza je od razu. Wydany token dostępu działa do wygaśnięcia (5 min).
   - **agent** w ramach zgody na okno pomiarowe: na początku okna `make -C infra/k8s demo-traffic ON=0` (zawiesza
     symulator ruchu demo i czeka na koniec jego przebiegu; `measure` bez tego odmawia), na końcu `ON=1`, także po
     przerwanym albo nieudanym pomiarze.
   - Kod 3: konta brak albo jest spoza grupy `panel-test-accounts` (nic nie zmieniono); konto zakłada ponowny Job
     `keycloak-config`, konto o tej nazwie spoza grupy to sprawa **użytkownika**.
   - Nowe hasło (**zgoda użytkownika**, która nazywa operację i host): **agent** usuwa wiersz `PANEL_TEST_PASSWORD`
     z `environments/prod/secrets/shop-secrets.yaml` i uruchamia `seal-secrets WHAT=shop`, PR, wdrożenie, potem
     `make -C infra/k8s test-accounts ON=0 ROTATE=1`. Polityka `passwordHistory(5)` odrzuca wartość użytą wcześniej.
4. Cloudflare Access (**użytkownik**, ręcznie): Cloudflare Zero Trust → Access → Applications → aplikacja `admin.<domena>`
   → Policies. Wyłączenie (stan domyślny): polityka z akcją Bypass i regułą Include „Everyone” na pierwszym miejscu.
   Włączenie: usunięcie tej polityki; zostaje polityka Allow z listą adresów e-mail. Aplikacji, domeny i listy się nie
   usuwa. Po zmianie sprawdź w oknie prywatnym `https://admin.<domena>/`.

### Zmiana użytkowników usług danych, dostępu do API k3s i sshd na działającym serwerze

Wersja z użytkownikami ACL Redisa, użytkownikiem RabbitMQ bez tagu `administrator`, osobnym kluczem Garage dla imgproxy,
czasową blokadą kont w Keycloaku, zamkniętym portem `6443` i sshd bez haseł wchodzi na serwer przygotowany starszą
wersją w tej kolejności. Kroki 1–3 to zwykłe wdrożenie, 4–6 zmieniają serwer i wymagają **zgody użytkownika**, która
nazywa operację i host.

1. **Sekrety przed wdrożeniem.** `environments/prod/secrets/shop-secrets.yaml` na `main` musi mieć klucze
   `REDIS_API_PASSWORD`, `REDIS_STORE_PASSWORD`, `IMGPROXY_GARAGE_ACCESS_KEY_ID` i `IMGPROXY_GARAGE_SECRET_ACCESS_KEY`
   (`make -C infra/k8s seal-secrets WHAT=shop` dopisuje brakujące z losowymi wartościami, istniejących nie zmienia;
   `make -C infra/k8s check` odmawia bez nich). Sekret i chart idą jednym wdrożeniem, ale aplikacje `secrets` i `shop`
   Argo CD śledzą tę samą rewizję niezależnie (fale `root` nie porządkują ich synchronizacji): gdy `shop` zdąży pierwsza,
   pod, który czyta nowy klucz (Redis w fali -1), czeka w `CreateContainerConfigError`, aż kontroler odszyfruje sekret
   (do kilku minut), i startuje sam. Na ten czas Redis nie działa: limity API przepuszczają żądania (fail open),
   logowanie w sklepie nie działa. Sprawdzenie: `kubectl -n shop get secret shop-secrets -o json | grep -c
   REDIS_API_PASSWORD` (1 = sekret ma nowe klucze).
2. **Wdrożenie** (merge kandydata do `main`, **użytkownik**). Nowe poświadczenia powstają w działających usługach,
   zanim użyją ich pody aplikacji; kolejność dają fale synchronizacji, niczego nie zakłada się ręcznie:
   - fala -1: Redis i RabbitMQ startują ponownie. Redis definiuje użytkowników `api` i `store` z argumentów serwera
     przy starcie (hasła z sekretu z kroku 1), użytkownik `default` i jego hasło zostają, więc pody starej wersji
     działają dalej do swojej wymiany. Sesje sklepu i liczniki limitów giną przy restarcie (klienci logują się
     ponownie). Hook `postStart` RabbitMQ odbiera tag `administrator`; kolejki są trwałe.
   - fala 0: Job `garage-init` importuje do działającego Garage klucz imgproxy i nadaje mu odczyt bucketu zdjęć,
     a kluczowi API zostawia prawo właściciela tylko na bucketach transferów CSV (odczyt i zapis bez zmian);
     `keycloak-config` włącza blokadę kont w obu realmach.
   - fala 1: API, workery, sklep i imgproxy startują już z nowymi poświadczeniami. Argo CD przechodzi do fali dopiero
     po gotowości poprzedniej; wdrożenie zatrzymane w fali (np. Redis nie wstaje: `kubectl -n shop logs redis-0`)
     zostawia starą wersję aplikacji działającą.

   Krótki przestój jest dopuszczalny (etap demo).
3. **Sprawdzenie po wdrożeniu** (**agent**, odczyt): `make -C infra/k8s status HOST=…` (wszystkie pody gotowe, Joby
   zakończone), zdjęcie produktu ładuje się ze sklepu, logowanie klienta i dodanie do koszyka działa, a na serwerze:

   ```sh
   sudo k3s kubectl -n shop exec rabbitmq-0 -- rabbitmqctl -q list_users          # shop [management]
   sudo k3s kubectl -n shop exec redis-0 -- sh -c 'redis-cli ACL LIST | cut -d" " -f1-3'   # api, default, store
   sudo k3s kubectl -n shop exec garage-0 -- /garage bucket info product-images   # imgproxy: R, shop: RW (RWO tylko exports i imports)
   ```

   Cofnięcie kroków 1–3: revert na `main` (wdraża się samo). Starsza wersja używa użytkownika `default` Redisa
   i klucza API w Garage, które nie zmieniły się; nadmiarowe klucze sekretu i klucz `imgproxy` w Garage jej nie szkodzą.
4. **Konto administracyjne** (**użytkownik**, gdy serwer ma tylko roota): polecenia z 0.2, potem sprawdzenie w drugim
   terminalu `ssh <user>@<adres> 'sudo -n true && echo ok'`. Sesja roota zostaje otwarta do końca kroku 6.
5. **Adresy dla `kubectl`** (**użytkownik**): publiczny adres komputera, z którego działają cele Makefile
   (`curl -s https://ifconfig.me` na tym komputerze), jako `API_ALLOW_FROM`. Zmienny adres domowy: sieć dostawcy w CIDR
   albo brak listy i praca przez `ssh … 'sudo k3s kubectl …'`.
6. **Bootstrap** (**agent** po zgodzie): `make -C infra/k8s bootstrap HOST=<user>@<adres> API_ALLOW_FROM="…"`, już jako
   konto z kroku 4 i z tym samym adresem co przy pierwszym bootstrapie (trafia do certyfikatu API k3s: inny adres
   zmienia konfigurację k3s i restartuje go). Skrypt usuwa regułę `6443` dla wszystkich adresów i ustawia sshd, ale
   uruchomiony ponownie wyrównuje też resztę serwera do repozytorium: k3s do `K3S_VERSION` z `scripts/tools.sh`
   (nowszy instalator restartuje klaster, starszego nie cofa), manifesty Argo CD, Traefika i kontrolera Sealed Secrets
   (klucz kontrolera zostaje; certyfikat inny niż w repozytorium zatrzymuje skrypt przed `root`). Przed uruchomieniem
   (odczyt): `ssh <user>@<adres> k3s --version` równe `K3S_VERSION`; inna wersja to osobna decyzja o aktualizacji
   klastra. Sprawdzenie przed zamknięciem starej sesji, każde z nowego terminala:

   ```sh
   ssh <user>@<adres> 'sudo -n true && echo ok'                      # działa: klucz i sudo
   ssh -o PubkeyAuthentication=no -o PreferredAuthentications=password <user>@<adres>   # odmowa: Permission denied (publickey)
   ssh root@<adres>                                                  # odmowa
   ssh <user>@<adres> 'sudo ufw status | grep 6443; sudo sshd -T | grep -E "^(passwordauthentication|permitrootlogin|kbdinteractiveauthentication) "'
   KUBECONFIG=<plik> make -C infra/k8s pg-top                         # kubectl z dozwolonego adresu działa
   ```

   Z adresu spoza listy `nc -vz <adres> 6443` nie łączy się. Cofnięcie z otwartej sesji albo konsoli dostawcy (VNC):
   `sudo rm /etc/ssh/sshd_config.d/00-shop.conf && sudo systemctl reload-or-restart ssh` (sshd) oraz
   `sudo ufw allow from <adres> to any port 6443 proto tcp` (API k3s). Utrata SSH: konsola dostawcy.

## 8. Utrata serwera

Klaster nie robi kopii zapasowych: dane demo nie mają wartości biznesowej i odtwarza je generator (sekcja 11).

- **Utrata serwera albo dysku** – **zgoda użytkownika** przy każdym kroku z niej: nowy VPS (**użytkownik**, 0.), `bootstrap`
  z kopią klucza Sealed Secrets (`SEALED_KEY_FILE`, 2.: te same sekrety), pierwsza synchronizacja wczytuje dane demo
  (`initialize`), `generate` z profilem wdrożonych wartości (sekcja 11), `create-admin` dla kont personelu (baza `keycloak`
  powstaje od nowa). Zamówienia złożone po poprzednim generowaniu i zmiany z panelu giną.
- **Backup VPS-a u dostawcy** (**użytkownik**, 5.4) to jedyna kopia poza generatorem; repo nie zna jego stanu i nic na nim nie polega.

## 9. Logi, metryki i alerty: Grafana Cloud i Alloy

Aplikacje Argo CD `prometheus-crds` (fala −3) i `monitoring` (fala 1, po `shop`) stawiają CRD Prometheusa oraz Grafana Alloy
(chart `k8s-monitoring`), który wysyła do Grafana Cloud logi podów wszystkich przestrzeni, zdarzenia klastra i metryki z listy
dozwolonych (`docs/features/deploy-ops/spec.md`, O5 i O7). Logi są maskowane w Alloy przed wysłaniem, a Mailpit nie jest zbierany.
Alloy czyta z klastra tylko sekrety `grafana-cloud` i `shop-exporter` (DSN roli `exporter` Postgresa, hasła eksporterów
Redisa i Elasticsearcha) z przestrzeni `shop`; Alloy Operator działa w przestrzeni `monitoring` z jedną Role w tej
przestrzeni (`docs/adr/observability.md`). Każdy pod przestrzeni `shop` ma domyślną odmowę ruchu przychodzącego
i wychodzącego; dozwolone przepływy to wiersze jednej tabeli w `network-policies.yaml`
(`docs/features/cluster-isolation/spec.md`, „Sieć klastra”), w tym Alloy do portów eksporterów. Redis ma hasło, a
Elasticsearch przyjmuje tylko żądania kont `shop` (API i workery, ręczne `curl` w podzie
z `$ELASTICSEARCH_PASSWORD`) i `exporter` (Alloy, sonda), bez TLS.

Alerty to `PrometheusRule` `shop-alerts` chartu `shop` (`alerts.enabled: true` w `prod`; `docs/features/deploy-ops/spec.md`, O6):
`OrderExpiryFailed` (nieudany Job `order-expiry`), `CronJobFailed` (nieudany przebieg `sitemap-generate`, `cart-purge-expired`
albo `transfers-purge`), `MigrationJobFailed` (Job `migrate-*` ostatecznie nieudany), `ReleaseJobFailed` (inny Job wersji
ostatecznie nieudany albo po limicie czasu) i `ApiErrorRate`
(ponad 5% odpowiedzi 5xx API przez 5 minut przy ruchu klientów co najmniej 0,2 żądania na sekundę, bez sond kubeleta; grupa `shop-orders`), `NodeDiskFull`
(ponad 85% przez 10 minut), `ClusterSilent` (brak metryk klastra przez 15 minut), `WorkloadNotReady` (Deployment albo
StatefulSet w `shop` niegotowy albo usunięty przez 10 minut), `RedisMemoryHigh` (ponad 80% `maxmemory` przez 10 minut),
`PostgresTransactionTooLong` (transakcja Postgresa otwarta ponad 60 minut) i `PostgresExporterDown` (eksporter Alloy bez
połączenia z gotowym Postgresem przez 15 minut; grupa `shop-cluster`). Opis i powody: `docs/features/ops-guards/spec.md`. Alloy synchronizuje je przez API importu Grafany stosu (`/api/convert`,
cel `grafana-alerting`) jako reguły zarządzane przez Grafanę; ewaluuje je Grafana Cloud poza serwerem, więc alert przychodzi
także wtedy, gdy serwer albo Alloy nie żyje, a powiadomienia idą przez Alertmanager Grafany. Alerty z treści logów nie istnieją.
Log dostępu Caddy API (JSON, bez nagłówków `Authorization`, `Cookie`, `Order-Access-Token`, `Set-Cookie` i bez query stringu)
trafia do Grafana Cloud tylko dla odpowiedzi ≥ 400; pozostałe linie Alloy odrzuca (lokalnie `make logs` pokazuje wszystkie).
Postgres loguje zapytania dłuższe niż 500 ms bez wartości parametrów; literały w ich tekście maskuje Alloy.

1. **użytkownik** – zakłada konto Grafana Cloud (darmowy plan) ze stosem w regionie UE i retencją logów 14 dni oraz jeden token
   access policy dla metryk i logów z zakresami `metrics:write` i `logs:write`. W Grafanie stosu (Administration → Users and
   access → Service accounts) zakłada konto serwisowe `shop-alloy-rules` z rolą podstawową `None` i rolami: Alerting Rules Reader,
   Rules Writer, Set provisioning status, Data sources Reader, Folders Creator, Reader i Writer, i generuje jego token.
   Podaje agentowi (bez tokenów) z portalu stosu: adres zapisu metryk (Prometheus, kończy się `/api/prom/push`), adres zapisu
   logów (Loki), identyfikatory instancji (nazwa użytkownika Prometheusa i Lokiego) i adres Grafany stosu
   (`https://<stos>.grafana.net`).
2. **agent** – wpisuje je w `argocd/apps/monitoring.yaml` (`destinations.grafana-metrics`: `url`, `auth.usernameFrom`
   i `tenantIdFrom`; `destinations.grafana-logs`: to samo; `destinations.grafana-alerting`: `url` i `rules.address`, czyli
   `<adres Grafany>/api/convert`; przy zmianie stosu także UID źródła danych Prometheusa w nagłówku
   `X-Grafana-Alerting-Datasource-UID`) (PR). Merge robi **użytkownik**.
3. **użytkownik** – tokeny wpisuje w terminalu: `make -C infra/k8s seal-secrets WHAT=grafana` (3.4; pyta tylko o tokeny, których
   `grafana-cloud.yaml` jeszcze nie ma: `GRAFANA_CLOUD_TOKEN`, potem `GRAFANA_ALERTING_TOKEN`); **agent** dodaje powstały
   `grafana-cloud.yaml` do PR z sekretami.
4. **agent** – po wdrożeniu `make -C infra/k8s status HOST=<user>@<adres>`: `prometheus-crds` i `monitoring` są `Synced` i
   `Healthy`. Brak konta albo zły token zostawia `Degraded` tylko `monitoring` (log Alloy); sklep działa i się wdraża.
   W Grafana Cloud widać metryki klastra (np. `up`, `kube_node_info`) i logi (`namespace="shop"`), a logów podów `mailpit` nie ma.
5. **agent** – po wdrożeniu przegląd próbki logów w Grafana Cloud (Explore, logi każdego źródła: `api`, workery, `store`,
   `admin`, `keycloak`, `postgres`, `imgproxy` i zdarzenia klastra) pod kątem sekretów i danych klientów: haseł, tokenów,
   nagłówków, ciasteczek, adresów e-mail i IP, imion i adresów w treści wyjątków. Znalezisko to nowa reguła maskowania
   w `destinations.grafana-logs.logProcessingStages` manifestu `monitoring` z wierszem w korpusie
   `infra/k8s/tests/log-corpus` albo wyłączenie źródła w `extraDiscoveryRules` (PR); do czasu poprawki źródło jest wyłączone.
6. **agent** – po wdrożeniu sprawdza w Grafana Cloud liczbę aktywnych serii (darmowy plan: 10 tys.); przy przekroczeniu
   zawęża listę metryk w manifeście.
7. **użytkownik** – w Grafana Cloud (Alerting → Contact points) dodaje punkt kontaktowy e-mail i ustawia go jako domyślny
   w drzewie powiadomień Alertmanagera Grafany. Poziom (`severity`) każdej reguły podaje `charts/shop/templates/00-alerts.yaml`.
8. **agent** – po wdrożeniu w Grafana Cloud (Alerting → Alert rules) widać reguły grup `shop-orders` i `shop-cluster`
   w folderze `agent/shop/shop-alerts/…`, oznaczone jako provisioned (źródło: `PrometheusRule` `shop-alerts`; zmiana reguły
   to zmiana chartu, nie edycja w UI). Brak reguł po 10 minutach od wdrożenia: log Alloy (`mimir.rules.kubernetes`, np. 401
   przy złym tokenie konta serwisowego). Agent widzi stronę alertu: w Alertmanagerze Grafany (Alerting → Groups) alert ma
   odbiorcę `email`, a punkt kontaktowy `email` ma ostatnią próbę wysyłki bez błędu. Gdy nie odpala żaden alert, agent
   w przeglądarce użytkownika wysyła przez to samo API importu tymczasową regułę `vector(1)` w osobnym folderze
   (`agent/shop/delivery-test`), sprawdza odbiorcę i próbę wysyłki, a potem usuwa regułę i folder; e-mail potwierdza użytkownik.
9. **użytkownik** – przed planowanymi pracami (restart serwera, aktualizacja k3s) wycisza alerty w Grafana Cloud
   (Alerting → Silences): dopasowanie `alertname=~"WorkloadNotReady"` (przy wyłączeniu całego serwera także `ClusterSilent`),
   na czas prac z zapasem. Po pracach sprawdza, że wyciszenie wygasło, albo je usuwa. Brak CRD `PrometheusRule`
   (aplikacja `prometheus-crds` niezsynchronizowana) kończy synchronizację `shop` błędem, a nie cichym brakiem reguł.
10. **użytkownik** – po uruchomieniu serwera w Grafana Cloud (Testing & synthetics → Synthetics) zakłada dwa sprawdzenia HTTP
    co 5 minut z jednej lokalizacji w UE: strona główna sklepu (`https://<domena sklepu>/`) i `https://<domena API>/health` (oczekiwane 200)
    oraz alert każdego z nich po dwóch kolejnych nieudanych próbach, z domyślnym punktem kontaktowym (krok 7). Sprawdzenia
    widzą serwer z zewnątrz: alarmują też wtedy, gdy klaster działa, a Cloudflare, DNS albo ingress nie
    (`docs/features/ops-guards/spec.md`, D18). Konfiguracja jest tylko w Grafana Cloud, nie w repo.

Aktualizacja chartu `k8s-monitoring` to osobna zmiana: nowa wersja w `argocd/apps/monitoring.yaml`, sha256 archiwum w
`infra/k8s/scripts/monitoring-render.sh` oraz tag i digest obrazu Alloy z chartu w `infra/k8s/scripts/tools.sh` (i tag w
manifeście); `make -C infra/k8s check` pilnuje zgodności. Błąd `forbidden` w logu operatora albo Alloy to reguła do dopisania
w `extraObjects` (bez sekretów i bez uprawnień do obiektów RBAC).

## 10. Błędy i trace'y: Sentry

Błędy i trace'y api (z workerami i Jobami), serwera i przeglądarki sklepu oraz przeglądarki panelu idą do Sentry SaaS
(`docs/features/sentry/spec.md`, `docs/adr/observability.md`). Każda aplikacja włącza SDK tylko przy swoim DSN: chart
przekazuje go jako `SENTRY_DSN` razem z `SENTRY_ENVIRONMENT` (`sentry.environment`, w `prod` `demo`), `SENTRY_RELEASE` (rewizja
obrazów, `image.tag`) i `SENTRY_TRACES_SAMPLE_RATE` (`sentry.tracesSampleRate`, tylko wartość większa od 0, na czas diagnozy; w `prod` 0).
`prod` ma DSN-y trzech projektów organizacji `worf` (krok 3); profil `ci` ich nie ma nigdy. DSN nie jest sekretem, więc leży w
`environments/prod/values.yaml`, nie w Sealed Secrets; `make -C infra/k8s check` sprawdza jego format
(`https://<klucz>@<host>/<id projektu>`) i `tracesSampleRate` (0 do 1).

1. **użytkownik** – zakłada konto Sentry (darmowy plan) i organizację w regionie UE (adresy `*.ingest.de.sentry.io`) oraz trzy projekty:
   `api` (PHP/Symfony; obejmuje api, wszystkie workery i Joby), `store` (Next.js) i `admin` (Vue). Z każdego bierze DSN
   (Settings → Client Keys) i podaje go agentowi.
2. **użytkownik** – w ustawieniach Sentry (limity darmowego planu są małe, a DSN jawny): włącza Spike Protection dla organizacji
   i ustawia limit zdarzeń na każdym projekcie (Client Keys → Configure → Rate Limiting). „Data Scrubber” (Security & Privacy)
   zostaje włączony jako druga warstwa po filtrze aplikacji.
3. **agent** – wpisuje trzy DSN-y w `sentry.dsn.api`, `sentry.dsn.store` i `sentry.dsn.admin` w
   `infra/k8s/environments/prod/values.yaml` (osobny mały PR, `make -C infra/k8s check`); merge robi **użytkownik**.
4. **użytkownik** – dla map źródeł sklepu i panelu (wysyłane z budowania obrazów w jobie `images` workflowu `deploy.yml`)
   tworzy w Sentry token (Organization Auth Token) i zapisuje go w GitHub jako sekret środowiska `sentry` (sekcja 1, krok 3):
   `gh secret set SENTRY_AUTH_TOKEN --env sentry` (wartość tylko w tym miejscu, nigdy w rozmowie z agentem), a w zmiennych
   repozytorium (Actions variables) `SENTRY_ORG`, `SENTRY_PROJECT_STORE` i `SENTRY_PROJECT_ADMIN` (slugi). Bez sekretu
   obrazy powstają bez map; z sekretem błąd wysyłki kończy budowanie błędem, a brak którejś z trzech zmiennych kończy job
   `images` błędem z jej nazwą. Mapy nie zostają w obrazach (etapy `prod` nie mają plików `.map`).
5. **agent** – po pierwszym wdrożeniu z DSN-ami (`make -C infra/k8s status HOST=<user>@<adres>`) sprawdza, że kontenery
   `api`, workery, `store` i `admin` mają `SENTRY_*` (`SENTRY_DSN`, `SENTRY_ENVIRONMENT=demo`, `SENTRY_RELEASE` równe
   rewizji `image.tag`), a **użytkownik** w Sentry, że w trzech projektach pojawiają się zdarzenia z tą wersją i środowiskiem
   `demo` (trace'ów nie ma: próbkowanie 0).
6. **użytkownik** (z agentem) – po wdrożeniu przegląd próbki zdarzeń w Sentry (Issues i Performance każdego z trzech projektów,
   także zdarzenie z przeglądarki) pod kątem danych osobowych i tajnych: adresów e-mail, imion i adresów w treści wyjątków,
   tokenów, ciasteczek, nagłówków, treści formularzy, query stringów w adresach, parametrów SQL i identyfikatora koszyka gościa.
   Znalezisko to nowy wzorzec w filtrze zdarzeń aplikacji i w maskowaniu Alloy w jednym PR (agent) albo wyłączenie źródła
   (usunięcie DSN z `values.yaml`); do czasu poprawki zdarzenia z tym formatem usuwa się w Sentry.
7. **użytkownik** – po pierwszym miesiącu sprawdza zużycie limitów darmowego planu (Usage Stats); przy przekroczeniu Sentry gubi
   zdarzenia do końca okresu rozliczeniowego (aplikacje działają dalej). Powiadomienia i reguły alertów Sentry ustawia
   w jego ustawieniach, poza repozytorium.

8. Kolektor autofix (`.github/workflows/autofix.yml`, `docs/features/observability-autofix/spec.md`): błędy Sentry
   i alerty Grafany jako issues, naprawa błędu API w sesji Claude Code w chmurze. Wartości tylko w tych miejscach, nigdy
   w rozmowie z agentem.
   - **użytkownik** – w Sentry integracja wewnętrzna `shop-autofix` (Settings → Custom Integrations → Internal
     Integration; uprawnienia Issue & Event: Read & Write, Release: Read & Write, Project: Read), jej token:
     `gh secret set SENTRY_AUTOFIX_TOKEN --env autofix`.
   - **użytkownik** – w Grafana Cloud konto serwisowe z rolą Viewer i jego token:
     `gh secret set GRAFANA_AUTOFIX_TOKEN --env autofix`.
   - **użytkownik** – na claude.ai środowisko chmurowe `autofix` (sieć: pełna, bez skryptu startowego i bez zmiennych)
     i routine `autofix`: tylko repozytorium `piotrp321/shop`, środowisko `autofix`, bez konektorów, instrukcja
     `Uruchom skill autofix z argumentami z tekstu wyzwalacza: <issue> <próba>.`, wyzwalacz API. Token wyzwalacza:
     `gh secret set AUTOFIX_ROUTINE_TOKEN --env autofix`, adres w zmiennej `AUTOFIX_ROUTINE_URL` środowiska `autofix`.
   - **użytkownik** – wyłącznik w zmiennych repozytorium: `gh variable set AUTOFIX_MODE --body issues` (tydzień tylko
     zgłoszeń), potem `fix`; `off` albo brak zmiennej wyłącza job. Pierwszy przebieg: `gh workflow run autofix.yml --ref main`.
   - Ponowienie zgłoszenia z `needs-info`: `gh workflow run autofix.yml --ref main -f issue=<numer>`. Gałęzie
     `claude/autofix-*` nieudanych prób usuwa użytkownik.

Trace'y na okno diagnostyczne bez wdrożenia: `make -C infra/k8s traces RATE=0.05` (**zgoda użytkownika**, nazywa operację
i host) ustawia `SENTRY_TRACES_SAMPLE_RATE` w kontenerach z DSN (Deploymenty `api`, `store`, `store-checkout`, `admin` z
rolloutem; CronJoby konsoli API od następnego uruchomienia; workery bez zmian), `RATE=0` usuwa zmienną, czyli wraca do
chartu. Argo CD nie ma `selfHeal`, więc stawka trwa do następnego wdrożenia (aplikacja `shop` jest w tym czasie OutOfSync).
Limit darmowego planu to 5 mln spanów miesięcznie na trzy projekty: okno ma stawkę 0,02–0,05, nigdy 1, i nie obejmuje
przebiegu akceptacyjnego. Komendy `messenger:consume` i `demo-traffic:run` nie są śledzone (`docs/features/sentry/spec.md`, P4).

Ruch wychodzący do `*.ingest.de.sentry.io` dopuszcza wiersz internetu na porcie 443 (pody API i sklepu).

## 11. Pomiar obciążenia na k3d i dane demo w skali

Pomiar `make -C infra/k8s load` działa na jednorazowym klastrze k3d na komputerze użytkownika, nie na serwerze
(`docs/features/hardening/spec.md`, „Testy obciążeniowe”; dane: `docs/features/demo-data/spec.md`, „k3d”). Opcje, pliki
wyniku i kody wyjścia: komentarz celu w `Makefile` i nagłówek `scripts/load.sh` (jedyne źródło kodów). Dane w skali na serwerze generują
osobne cele `generate`, `open` i `close` (niżej).

Profile `prod`, `ci` i `load` chartu mają zawieszony CronJob `demo-data` (`suspend: true`), który sam nigdy się nie
uruchamia, a każdy profil ma zawieszony CronJob `load` (k6, `load/smoke.js` na usługach klastra). Job z `demo-data` kasuje
dane każdego modułu i generuje profil z `DEMO_DATA_PROFILE` (`bin/generate-demo --force-reset`; dla `seed` `bin/seed-demo`)
z jednym limitem czasu `demoData.activeDeadlineSeconds`, bez ponowień; chart nie zna profilu, bo podaje go ten, kto tworzy Job.
Skrypt Joba (`files/scripts/demo-data.sh`) odmawia kodem 64, gdy `DEMO_DATA_CONFIRM` nie jest słowem `generate`, `seed` ani
`accounts`, więc Job utworzony ręcznie (`kubectl create job --from=cronjob/demo-data`) niczego nie kasuje.
`DEMO_DATA_CONFIRM` ustawiają tylko `generate`, `accounts`, `load` i test dymny. Każdy profil czyta zdjęcia z prywatnego bucketu puli przez sekret wskazany w
`demoData.photosSecretName` (klucze `DEMO_PHOTOS_ENDPOINT`, `DEMO_PHOTOS_BUCKET`, `DEMO_PHOTOS_ACCESS_KEY_ID`,
`DEMO_PHOTOS_SECRET_ACCESS_KEY`); chart go nie tworzy, w klastrze pomiaru zakłada go `load`, a na serwerze `generate`
na czas przebiegu.

1. **użytkownik** – zakłada prywatny bucket puli zdjęć, tokeny i plik `~/.config/shop/demo-photos.env`
   (`docs/features/demo-data/spec.md`, „Wymagane przed startem”); wartości nie przechodzą przez rozmowę, a agent nie czyta
   tego pliku.
2. **agent** – pomiar na danych z seeda: `make -C infra/k8s load LOAD_OUT=<katalog poza repo>` (`LOAD_DATA=seed`,
   domyślnie; dziesiątki minut, VM Dockera co najmniej 10 CPU i 20 GiB). `LOAD_OUT` musi być katalogiem, który Docker może
   zamontować do zapisu; cel sprawdza to przed budowaniem obrazów i inaczej kończy się kodem 2.
3. **zgoda użytkownika** – pomiar na danych z generatora: `make -C infra/k8s load LOAD_OUT=<katalog poza repo>
   LOAD_DATA=medium` (albo `server`, `full`; inny plik puli: `DEMO_PHOTOS_ENV_FILE=<plik>`). Generator działa godzinami
   i zajmuje dziesiątki do setek GB dysku (szacunki: `docs/features/demo-data/spec.md`, „Środowiska”). Cel sprawdza plik
   puli przed utworzeniem klastra (kod 2), zapas miejsca w VM Dockera i na dysku hosta (co najmniej 1,25 × `diskPeakGb`
   profilu z `apps/api/fixtures/demo-data/profiles.yaml`; w trakcie przebiegu spadek poniżej 10% `diskPeakGb` zatrzymuje
   przebieg kodem 2), zakłada sekret `demo-photos` tylko z czterema zmiennymi odczytu, czeka na Job generatora
   (`LOAD_DATA_TIMEOUT`) i przekazuje k6 klucze wariantów. Klaster z danymi i sekretem jest usuwany przy każdym wyjściu.
   Na macOS cel blokuje uśpienie komputera na czas przebiegu (`caffeinate`), ale nie chroni przed zamkniętą klapą: klapa
   ma być otwarta, a komputer podłączony do prądu; wykryta przerwa w odczytach kończy przebieg kodem 1 i czasów z niego
   nie podajemy. Szczegóły (`LOAD_DISK_PATH`): nagłówek `scripts/load.sh`.
4. **agent** – raport z wyników w `LOAD_OUT`: `environment.txt`, `sizes.txt`, `top.log` i `node-stats.log`, przy danych
   z generatora `demo-data.log` i `demo-data-steps.txt`. Wynik `medium` i ekstrapolacja nie są pomiarem pełnej
   skali; `server` i `full` uznaje się za zweryfikowane dopiero po ich własnym przebiegu (`docs/features/demo-data/spec.md`, W3).

### Generowanie danych na serwerze (`generate`, `open` i `close`)

`make -C infra/k8s generate` zastępuje dane sklepu na serwerze danymi profilu `medium` albo `server` (generator
`docs/features/demo-data/spec.md`) albo seedem. Nie zamyka ani nie otwiera sklepu i nie rusza polityki `public-entry`.
Zamyka go `make -C infra/k8s close`, otwiera `make -C infra/k8s open`; oba przełączają tylko selektor polityki
`public-entry`, sprawdzają go sondą i nie mają warunków wstępnych. Weryfikacja danych to osobny krok, a jej wynik jest
raportem. Odzyskiwanie po awarii jest
ręczne. Opis rozwiązania i ochron: `docs/features/demo-scale/spec.md`; zmienne i kody wyjścia: nagłówki
`scripts/generate.sh`, `scripts/open.sh` i `scripts/close.sh`.

**Warunek wstępny.** `generate` z profilem `medium` albo `server` na worf.pl dopiero po wdrożeniu i weryfikacji na
serwerze cache HTML sklepu w Varnishu (`docs/features/frontend-cache/spec.md`; weryfikacja: `docs/features/demo-scale/spec.md`) oraz po **zgodzie
użytkownika** w rozmowie, która nazywa operację (`generate`), host (worf.pl) i profil. `generate PROFILE=seed` też wymaga
zgody, ale nie czeka na ten cache. `open` i `close` agent uruchamia po zwykłym poleceniu użytkownika, które nazywa operację i host.

**Przygotowanie.**

1. **użytkownik** – plik `~/.config/shop/demo-photos.env` z czterema zmiennymi odczytu puli zdjęć na komputerze, z którego
   idzie `generate` (inny plik: `DEMO_PHOTOS_ENV_FILE=<plik>`). Wartości nie przechodzą przez rozmowę, a agent nie czyta
   pliku. Do klastra trafiają tylko cztery zmienne odczytu, nigdy token zapisu (`DEMO_PHOTOS_WRITE_*`), jako sekret
   `demo-photos` na czas przebiegu (usuwany przy każdym wyjściu `generate`; po jego zabiciu zastępuje go następny
   `generate`). Profil `seed` pliku nie potrzebuje.
2. **agent** – `generate` przyjmuje `seed` albo dowolny profil z `apps/api/fixtures/demo-data/profiles.yaml`, niezależnie od
   wdrożonej rewizji (bez PR-a i wdrożenia). Nie wdrażaj w trakcie generowania, bo wdrożenie restartuje pody, których
   generator potrzebuje.
3. **agent** – `make -C infra/k8s status HOST=<user>@<adres>`: aplikacje `Synced` i `Healthy`, Job `demo-data-run`
   (poprzedniego przebiegu) nie jest aktywny, stan sklepu. Generator potrzebuje działającego stosu (Elasticsearch,
   Postgres, Keycloak, `worker-relay`, `worker`, `worker-indexing`, Varnish i sklep), ale `generate` tego nie sprawdza.
4. **agent** – wolne miejsce: `generate` odmawia, gdy wolne miejsce węzła razem z miejscem, które zwalnia reset, jest
   mniejsze niż 1,1 × `diskPeakGb` profilu: `medium` 30,8 GB, `server` 188,1 GB (`diskPeakGb` 171 GB to szacunek, nie
   pomiar: `docs/features/demo-data/spec.md`). `seed` nie ma wymogu., ale w trakcie przebiegu miejsca nikt nie pilnuje.
5. **agent** – adresy sondy (tylko `open` i `close`): `https://api.worf.pl/` i `https://store.worf.pl/` przez Cloudflare (502,
   503 i 504 to „zamknięty”, kod poniżej 500 „otwarty”). **Uwaga:** odpowiedź 403 z wyzwania Cloudflare (Bot Fight Mode,
   reguła WAF) dla curla operatora wygląda jak otwarty sklep: zamknięcia sonda nigdy nie potwierdzi, a `close` kończy się
   po `GENERATE_CLOSE_WAIT` kodem 1 z regułą założoną. Przed uruchomieniem sprawdź `curl -sSI https://store.worf.pl/`
   i `curl -sSI https://api.worf.pl/` bez nagłówka `cf-mitigated`. Wyjątek od wyzwania dla adresu operatora ustawia
   w Cloudflare **użytkownik**.
6. Stan kopii: klaster nie robi kopii; dane generatora odtwarza ponowne generowanie tego samego profilu, a zamówienia
   złożone po generowaniu i zmiany z panelu giną. Automatyczny backup VPS-a od dostawcy jest dodatkiem tylko, gdy **użytkownik**
   to potwierdzi.

**Uruchomienie** (po zgodzie użytkownika; przebieg trwa godziny i wymaga komputera, który nie śpi):

```sh
make -C infra/k8s generate PROFILE=medium
```

- `PROFILE` to `seed` albo dowolny profil z `profiles.yaml` (`small`, `medium`, `server`, `full`); nieznany profil kończy się kodem 2
  z listą profili z pliku. Sklep nie musi być zamknięty.
- Postęp na żywo (Job, kroki, przebudowa indeksu, `worker-indexing`, węzeł; co 30 s do Ctrl-C): `make -C infra/k8s generate-progress`.
- Dla profilu innego niż `seed` cel skaluje `worker-indexing` do `workers.indexing.rebuildReplicas` na czas Joba (reindeks na końcu
  generatora) i przywraca `replicas` po jego końcu.
- Cel wypisuje host klastra, liczby produktów i zamówień w bazie, profil docelowy, miejsce, które zwalnia reset, i wolne
  miejsce węzłów. Zmienna dodatkowa: `GENERATE_POLL` 30 s.
- Przebieg: sprawdzenia bez zmian (CronJob `demo-data` zawieszony, profil, brak aktywnego Joba `demo-data-run` — stała
  nazwa Joba to jedyna ochrona przed dwoma generatorami naraz — plik puli zdjęć, miejsce), sekret puli zdjęć, usunięcie
  Joba `demo-data-run` poprzedniego przebiegu, nowy Job `demo-data-run`. Kolejność kroków generatora: nagłówek
  `apps/api/bin/generate-demo`.
- Konta generatora w Keycloaku nie są częścią `generate`. Uzgadnia je osobno `make -C infra/k8s accounts PROFILE=<profil>`
  (po zgodzie użytkownika, która nazywa operację, host i profil): ten sam Job `demo-data-run` z `DEMO_DATA_CONFIRM=accounts` i `DEMO_DATA_PROFILE`;
  zmienia tylko konta grupy `demo-data-generated`. Odczyt kont to większość czasu przebiegu
  (`docs/features/demo-data/spec.md`, W1).
- Weryfikacja danych jest osobnym krokiem: `make -C infra/k8s measure MEASURE_STAGES=w13 MEASURE_DEMO_PROFILE=<profil>
  MEASURE_OUT=<katalog poza repo>` (zgoda na okno pomiarowe; nagłówek `scripts/measure.sh`). Jej wynik jest raportem.
- `close` i `open` (po zwykłym poleceniu użytkownika):

  ```sh
  make -C infra/k8s close GENERATE_PROBE_URL='https://api.worf.pl/ https://store.worf.pl/'
  make -C infra/k8s open GENERATE_PROBE_URL='https://api.worf.pl/ https://store.worf.pl/'
  ```

  `close` ustawia w polityce `public-entry` selektor niepasujący do żadnego poda (`shop/closed: "true"`) i restartuje
  pody Traefika w `kube-system` (polityka nie przerywa połączeń, które już trzyma): sklep i API odpowiadają 502, a `admin.`,
  `auth.` i `img.` działają. `open` przywraca selektor z adnotacji `shop/open-selector` polityki. Oba usuwają też starą
  politykę `shop-closed`, jeśli została.
  `GENERATE_CLOSE_WAIT` 120 s i `GENERATE_OPEN_WAIT` 300 s to czasy, w których sonda ma podać „zamknięty” i „otwarty”.

**Kody wyjścia.** `generate`: `0` Job zakończony; `1` odmowa bez zmian albo błąd (komunikat mówi, który krok się nie
udał i czy dane są nietknięte); `2` złe argumenty albo środowisko (`PROFILE`, zmienna czasu, brak pliku puli zdjęć albo
zmiennej odczytu, `diskPeakGb`). `open` i `close`: `0` sklep otwarty albo zamknięty; `1` polityki nie dało się
przełączyć, albo sonda bez „otwarty” albo „zamknięty” w limicie (ponowne wywołanie kończy sprawdzenie); `2` złe argumenty.
Job generatora kończy się kodem `64` (odmowa bez zmian), `74` (brak katalogu roboczego przed startem) albo `75` (TERM zatrzymał generator: dane niepełne); inny kod to kod generatora.

**Po nieudanym albo przerwanym przebiegu.** `make status`. Job `demo-data-run` nadal aktywny: czekać (zbieranie
logów działa w klastrze); do jego końca kolejny `generate` odmawia. Job `Failed` (także bez poda, po czasie
`demoData.activeDeadlineSeconds` 24 h, albo po kodzie 75): sklep jest taki, jaki był, a dane mogą
być niepełne; log Joba jest w Grafana Cloud (Explore, przestrzeń `shop`; to jedyna kopia po restarcie serwera albo
usunięciu poda). Krok, który ma własny cel (np. `reindex`), uruchamia się osobno. `generate PROFILE=seed` używa tego samego
Joba (`bin/seed-demo`), trwa minuty, nie potrzebuje pliku puli zdjęć ani wolnego miejsca; przy zapełnieniu dysku powyżej 90%
nowy indeks seeda może nie dostać shardu, dopóki Elasticsearch nie odświeży informacji o dysku (około 30 s): ta próba
kończy się błędem, a ponowienie przechodzi. Konta generatora w Keycloaku po seedzie zostają (wyłączone, bez poświadczeń).

Po błędzie wymagającym poprawki kodu kolejność to: seed, wdrożenie poprawki, ponowne generowanie. Wdrożenie przy
zamkniętym sklepie jest możliwe (reguła zostaje), ale Job `initialize` może skończyć się błędem stanu mieszanego
i zatrzymać synchronizację przed `purge-caches`; po udanym generowaniu albo seedzie domyka ją kolejne wdrożenie albo
ręczna synchronizacja aplikacji `shop` w Argo CD.

**Powrót do `medium` z `server`.** `generate PROFILE=medium`. Potem
`make -C infra/k8s accounts PROFILE=medium` (po zgodzie użytkownika) usuwa do 900 tys. kont pojedynczymi wywołaniami,
a jego czas jest niezmierzony.

W trakcie zamknięcia pody działają, więc alert `WorkloadNotReady` się nie odzywa, a generator nie pilnuje miejsca: sprawdziło je tylko `generate` przed startem (alert `NodeDiskFull` przy 85% zajętego miejsca).

**Wdrożenie po generowaniu.** Pierwsze zwykłe wdrożenie po `medium` i po `server` nie rusza wygenerowanych danych
(`initialize` kończy się bez zmian przy niepustych produktach, cenach i stanach). **Agent** sprawdza po nim `status`:
aplikacje `Synced` i `Healthy`, Joby wersji `Complete`, czas Joba `initialize` z kolumny `DURATION`, liczby z ostatniej
linii jego logu zgodne z danymi profilu (plus zamówienia złożone od tamtej pory) i sklep otwarty. Czas `initialize`
dłuższy niż 5 minut na danych `server` to zgłoszenie do backlogu (limit Joba to 30 minut). Migracja na tabeli z milionami
wierszy musi zmieścić się w limicie Joba `migrate` (30 minut).

**Logi i metryki.** Pełny log Joba i metryki zbiera Alloy do Grafana Cloud (retencja logów 14 dni; po restarcie serwera
w trakcie przebiegu to jedyna kopia logu). **Agent** w ciągu retencji eksportuje z Grafana Cloud pełny log i szczyty (dysk,
pamięć i CPU Postgresa i Elasticsearcha, restarty kontenerów) i zapisuje raport w `docs/reports/` (czasy kroków z linii
`[OK]` generatora, rozmiary, szczyt dysku, wynik sprawdzenia). Liczby z raportu opisują ten serwer i ten profil; liczby
`server` przed jego przebiegiem i wszystkie liczby `full` to ekstrapolacja z `medium`, a pełna skala (10 mln produktów,
50 mln zamówień) nie jest zweryfikowana.

### Pomiar na klastrze (`measure`)

`make -C infra/k8s measure MEASURE_OUT=<katalog poza repo> MEASURE_STAGES=<etapy>` mierzy sklep w działającym klastrze Jobami
z etykietą `perf-measure` w namespace sklepu (na serwerze tylko za zgodą na okno pomiarowe, z kontami testowymi i ruchem demo
według sekcji 7, „Konta testowe panelu”). Etapy, zmienne i kody wyjścia: nagłówek `scripts/measure.sh` (jedyne źródło).
Etapy spoza domyślnego zestawu:

- `w1` – W1 dla każdego rodzaju adresu mieszanki osobno (decyzja właściciela: progi W1 obowiązują osobno dla rodzaju): jedna
  lista adresów, potem osobny przebieg otwarty na rodzaj (`MEASURE_W1_RATE`, domyślnie 15 żądań/s; `MEASURE_W1_SAMPLES`
  domyślnie 1000 próbek na rodzaj i cel), raport `w1-<rodzaj>.txt`. Kolumna `p99_basis` mówi, czy p99 opiera się na
  1000 pełnych zimnych próbkach; rodzaj z mniejszą liczbą adresów w danych (strona główna, działy) ma p99 z całego przebiegu.
  Etap odmawia, gdy 9 przebiegów nie mieści się w `MEASURE_TIMEOUT`.
- `unit` – koszt jednostkowy każdej ścieżki (`load/README.md`, „Koszt jednostkowy”): Job `<job>-unit` trzyma klientów
  (kontenery `py` i `k6`), a `load/unit-cost.sh` na tym komputerze uruchamia w nim wiersze i czyta liczniki
  (`pg_stat_statements` w `postgres-0`, `_stats/search` Elasticsearcha, `INFO commandstats` Redisa, metryki Caddy podów API,
  `varnishstat` podów Varnisha, cAdvisor każdego węzła przez serwer API). Wiersze `MEASURE_UNIT_ROWS` (domyślnie wszystkie),
  tempo `MEASURE_UNIT_RATE` i długość `MEASURE_UNIT_SECONDS`; wiersz `panel` tylko z `MEASURE_UNIT_PANEL_MIX` (plik
  `load/panel_mix.py`), wtedy initContainer loguje `test-admin`. Wiersze `cart` i `checkout` ZAPISUJĄ do sklepu (koszyki
  i zamówienia gościa), a `panel` czyta panel. Wynik: `MEASURE_OUT/unit/unit.md`.
