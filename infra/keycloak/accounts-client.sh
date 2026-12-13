# Run inside the keycloak container (sh -e), with the secrets only from its environment (make keycloak-accounts-client).
# Makes sure the realm shop has the client shop-accounts (the account check of the API, docs/features/cluster-isolation/spec.md,
# D4) with the secret KEYCLOAK_ACCOUNTS_CLIENT_SECRET and the one role view-users for its service account. Idempotent.
# The secret reaches kcadm on its standard input (printf is a builtin), never as an argument that ps or a log would show.
kcadm=/opt/keycloak/bin/kcadm.sh
test -n "$KEYCLOAK_ACCOUNTS_CLIENT_SECRET" || { echo "keycloak-accounts-client: KEYCLOAK_ACCOUNTS_CLIENT_SECRET is not set" >&2; exit 1; }
KC_CLI_PASSWORD="$KC_BOOTSTRAP_ADMIN_PASSWORD" $kcadm config credentials --server http://localhost:8080 --realm master --user "$KC_BOOTSTRAP_ADMIN_USERNAME" >/dev/null
client_id() { $kcadm get clients -r shop -q clientId=shop-accounts --fields id --format csv --noquotes; }

if [ -z "$(client_id)" ]; then
  # kc-admin-api: without it Keycloak 26.8 refuses the token in the admin API (401). Not a partialImport: it does not create the service account user of a client, the creation through the client API does.
  printf '{"clientId":"shop-accounts","name":"API: sprawdzanie istnienia kont","enabled":true,"protocol":"openid-connect","publicClient":false,"clientAuthenticatorType":"client-secret","secret":"%s","standardFlowEnabled":false,"implicitFlowEnabled":false,"directAccessGrantsEnabled":false,"serviceAccountsEnabled":true,"redirectUris":[],"webOrigins":[],"defaultClientScopes":["kc-admin-api"],"optionalClientScopes":[]}' "$KEYCLOAK_ACCOUNTS_CLIENT_SECRET" | $kcadm create clients -r shop -f - >/dev/null
fi
id="$(client_id)"
test -n "$id" || { echo "keycloak-accounts-client: the client shop-accounts was not created" >&2; exit 1; }
printf '{"secret":"%s"}' "$KEYCLOAK_ACCOUNTS_CLIENT_SECRET" | $kcadm update "clients/$id" -r shop -f - >/dev/null
$kcadm add-roles -r shop --uusername service-account-shop-accounts --cclientid realm-management --rolename view-users
