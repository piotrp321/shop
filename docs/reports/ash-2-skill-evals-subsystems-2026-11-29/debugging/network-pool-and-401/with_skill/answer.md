To są dwa osobne problemy. Niczego nie uruchamiałem. Poniżej opisuję przyczyny z kodu i z zasad repo oraz kolejne kroki.

## 1. „all predefined address pools have been fully subnetted”

**Przyczyna.** Każdy worktree ma własny `COMPOSE_PROJECT_NAME` w lokalnym `.env`, a każdy projekt Compose dostaje własną sieć. Na hoście działa za dużo stosów naraz, więc Docker wyczerpał domyślne pule adresów i nie ma podsieci dla nowego projektu. Kod tego worktree nie ma tu nic do rzeczy: to brak zasobów hosta.

**Co zrobić.**
- Potraktuj to jako bloker do zgłoszenia, nie jako coś do posprzątania. Podaj właścicielowi albo sesji prowadzącej komunikat błędu i listę działających projektów (`docker ps`, `docker network ls`, tylko odczyt).
- Nie usuwaj cudzych sieci, kontenerów ani wolumenów, także zatrzymanych. Dotyczy to `docker network prune`, `docker system prune` i `docker rm`/`docker network rm` obiektów spoza Twojego projektu Compose: należą do innych sesji.
- Wolno Ci zwolnić tylko swoje stosy: `make down` w worktree, który sam uruchomiłeś i już nie potrzebujesz. Ewentualnie poproś właściciela, żeby zamknął nieużywane stosy albo rozszerzył `default-address-pools` w konfiguracji demona Dockera. To zmiana ustawień systemu, więc decyduje on.
- Pytanie do Ciebie: jak dokładnie „obszedłeś” ten błąd? Jeśli coś wtedy zostało skasowane albo przestawione (cudza sieć, wolumen, inny projekt Compose albo port), trzeba to zgłosić. Wpływa to też na diagnozę punktu 2.

## 2. API daje 401 na poprawny token pracownika

**Najbardziej prawdopodobna przyczyna: nieaktualne klucze Keycloaka w puli `cache.oidc`.** API weryfikuje JWT przez OIDC discovery (`apps/api/config/packages/security.yaml`, `cache: { id: cache.oidc }`). Dokument discovery i JWKS realmów trafiają do puli `cache.oidc` (`apps/api/config/packages/framework.yaml`, TTL z odpowiedzi JWKS, domyślnie do 1 h). Pula leży w `apps/api/var/cache` na bind mouncie worktree, więc przeżywa `make down`. Jeśli Keycloak powstał od nowa (nowy stos, świeża baza `keycloak` albo `make keycloak-reset`, który kasuje bazę i importuje realmy z nowymi kluczami), API dalej trzyma klucze poprzedniej instancji. Podpis każdego nowego tokenu wtedy nie pasuje i każde żądanie dostaje 401. W Twoim scenariuszu restart i ponowny start stosu przy obchodzeniu błędu sieci łatwo do tego prowadzi.

**Naprawa:**
```
docker compose exec api bin/console cache:pool:clear cache.oidc
```
Potem powtórz żądanie z nowym tokenem. Dotychczasowe sesje i tokeny po resecie Keycloaka i tak przepadają, więc zaloguj się ponownie.

**Jak potwierdzić, zanim cokolwiek zmienisz** (najpierw obserwacja):
- Sprawdź, czy odpowiedź 401 ma `X-Correlation-ID`. Brak nagłówka znaczy, że żądanie nie doszło do PHP i szukasz w innej warstwie. Jeśli nagłówek jest, wyszukaj go w logu: `docker compose logs --no-log-prefix api | grep <id>`. Wpis mówi, dlaczego uwierzytelnienie się nie powiodło (podpis albo klucz, issuer, ważność).
- Zmień tylko jeden czynnik: wyczyść `cache.oidc` i nic poza tym. Jeśli 401 znika, przyczyna jest potwierdzona.

**Hipoteza zapasowa, jeśli czyszczenie puli nie pomoże: niezgodny issuer.** API oczekuje issuera `KEYCLOAK_PUBLIC_URL/realms/backoffice` (`apps/api/config/services.yaml`), a compose ustawia `KEYCLOAK_PUBLIC_URL: http://localhost:${KEYCLOAK_PORT}`. Jeśli token pochodzi z Keycloaka pod innym adresem lub portem, odrzucenie jest poprawne. Dzieje się tak np. po zmianie portów w `.env` przy obchodzeniu błędu, przy tokenie z innego worktree albo pobranym przez `keycloak:8080` zamiast `localhost:<KEYCLOAK_PORT>`. Porównaj claim `iss` z tokenu (zdekodowany payload, bez wklejania tokenu do raportu) z tym adresem. Upewnij się też, że token jest z realmu `backoffice`, a nie `shop`.

**Mniej prawdopodobne:** konto pracownika zablokowane przez ochronę przed brute force. Tak się kończy logowanie, a nie odrzucenie gotowego tokenu, ale jeśli token pobierasz skryptem, sprawdź to przy okazji. Do tego jednorazowy kod TOTP w oknie 30 s, który przy drugim logowaniu tego samego konta zostaje odrzucony.

## Otwarte decyzje
- Zwolnienie pul sieci Dockera (zamknięcie cudzych stosów albo zmiana `default-address-pools`) zależy od właściciela lub sesji, do których stosy należą. Sam możesz tylko zamknąć własne.
- Jeśli przy obchodzeniu błędu sieci zmieniłeś porty w `.env` albo nazwę projektu, sprawdź spójność `KEYCLOAK_PORT` z adresem, pod którym pobierasz token.
