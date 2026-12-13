.PHONY: keycloak-reset keycloak-realm-check keycloak-accounts-client

# Drops the Keycloak database and restarts Keycloak, which imports the realms from infra/keycloak/realms anew.
# Every Keycloak session, user and change made in the admin console is lost.
keycloak-reset:
	docker compose stop keycloak
	docker compose exec -T postgres psql -v ON_ERROR_STOP=1 -U postgres \
		-c 'DROP DATABASE IF EXISTS keycloak WITH (FORCE)' -c 'CREATE DATABASE keycloak OWNER keycloak'
	docker compose up -d --wait keycloak

# Compose imports only a missing realm, so a stack made before the login flow browser-totp
# (docs/features/admin-totp/spec.md) keeps its older realm backoffice: `make up` stops and asks for keycloak-reset.
keycloak-realm-check:
	@flow="$$(docker compose exec -T keycloak sh -c 'KC_CLI_PASSWORD="$$KC_BOOTSTRAP_ADMIN_PASSWORD" /opt/keycloak/bin/kcadm.sh config credentials --server http://localhost:8080 --realm master --user "$$KC_BOOTSTRAP_ADMIN_USERNAME" >/dev/null 2>&1 && /opt/keycloak/bin/kcadm.sh get realms/backoffice --fields browserFlow --format csv --noquotes')" || exit 1; \
	if [ "$$flow" != browser-totp ]; then \
		echo "keycloak-realm-check: the realm backoffice of this stack is older than infra/keycloak/realms/backoffice.json (login flow '$$flow', not browser-totp): run make keycloak-reset (it drops the users and sessions of Keycloak)" >&2; \
		exit 1; \
	fi

# Compose imports only a missing realm, so a realm shop made before the client shop-accounts lacks it (D4 of
# docs/features/cluster-isolation/spec.md): imports just that client without keycloak-reset (script: infra/keycloak/accounts-client.sh).
keycloak-accounts-client:
	@docker compose exec -T keycloak sh -ec "$$(cat infra/keycloak/accounts-client.sh)"
