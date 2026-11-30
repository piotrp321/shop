#!/bin/sh
# The temporary service account of make writes with WRITES_AUTH=account (docs/features/perf-writes/spec.md, D1), sourced by
# writes.sh: instead of the owner's login (writes-token), the target creates in the realm backoffice the confidential client
# perf-writes with a service account that has the realm role admin and the audience backoffice-api, puts its client secret into the
# Secret perf-writes-token (key client-secret) and deletes the client at the end. Keycloak generates the secret; it goes from kcadm in
# a pod straight by a pipe into the Secret, never to an argument, a file, the output or a log. The pod runs the image of the
# Deployment keycloak with the secret of the stack (KC_BOOTSTRAP_ADMIN_PASSWORD, as the Job keycloak-config), without a token of the
# Kubernetes API, and is deleted after every call. A client of an earlier run is deleted before the new one is made.
#
# Needs kc (shop-closed.sh); $secret defaults to perf-writes-token.

account_client=perf-writes
: "${secret:=perf-writes-token}"
# The account pods made so far: an interrupt between account_pod and account_pod_delete leaves them to account_pods_delete.
account_pods=""

# The script of the pod: create (prints the client secret alone) or delete. KC_CLI_PASSWORD carries the password of the
# administrator, so it is never an argument.
account_pod_script() {
  cat <<'EOF'
set -eu
kcadm="${KCADM:-/opt/keycloak/bin/kcadm.sh}"
export HOME=/tmp
KC_CLI_PASSWORD="$KC_BOOTSTRAP_ADMIN_PASSWORD" "$kcadm" config credentials --server http://keycloak:8080 --realm master \
  --user "${KC_BOOTSTRAP_ADMIN_USERNAME:-admin}" > /dev/null
existing() { "$kcadm" get clients -r backoffice -q clientId=perf-writes --fields id --format csv --noquotes; }
# An assignment, so a failed listing ends the script (set -e) instead of deleting nothing and passing.
ids="$(existing)"
for id in $ids; do "$kcadm" delete "clients/$id" -r backoffice; done
if [ "$1" != create ]; then
  left="$(existing)"
  [ -z "$left" ] || { echo "writes-account: the client perf-writes is still there after its deletion" >&2; exit 1; }
  exit 0
fi
"$kcadm" create clients -r backoffice -f - > /dev/null <<'JSON'
{
  "clientId": "perf-writes",
  "name": "make writes (temporary)",
  "enabled": true,
  "protocol": "openid-connect",
  "publicClient": false,
  "clientAuthenticatorType": "client-secret",
  "serviceAccountsEnabled": true,
  "standardFlowEnabled": false,
  "implicitFlowEnabled": false,
  "directAccessGrantsEnabled": false,
  "protocolMappers": [
    {
      "name": "backoffice-api audience",
      "protocol": "openid-connect",
      "protocolMapper": "oidc-audience-mapper",
      "consentRequired": false,
      "config": {"included.custom.audience": "backoffice-api", "access.token.claim": "true", "id.token.claim": "false"}
    }
  ]
}
JSON
id="$(existing)"
[ -n "$id" ] || { echo "writes-account: the client perf-writes was not created" >&2; exit 1; }
"$kcadm" add-roles -r backoffice --uusername service-account-perf-writes --rolename admin
"$kcadm" get "clients/$id/client-secret" -r backoffice --fields value --format csv --noquotes | tr -d '\r\n'
EOF
}

# account_pod <name>: a pod of the image of Keycloak, ready once the administrator can log in to Keycloak from it.
account_pod() {
  account_pods="$account_pods $1"
  ap_image="$(kc get deployment keycloak -o 'jsonpath={.spec.template.spec.containers[0].image}' < /dev/null)" &&
    ap_secret="$(kc get deployment keycloak -o 'jsonpath={.spec.template.spec.containers[0].envFrom[0].secretRef.name}' < /dev/null)" &&
    [ -n "$ap_image" ] && [ -n "$ap_secret" ] || { echo "writes-account: the image or the secret of the Deployment keycloak cannot be read" >&2; return 1; }
  {
    printf 'apiVersion: v1\nkind: ConfigMap\nmetadata:\n  name: %s\n  labels: {app.kubernetes.io/name: perf-writes}\ndata:\n  account.sh: |\n' "$1"
    account_pod_script | sed 's/^/    /'
  } | kc apply -f - > /dev/null || return 1
  kc apply -f - > /dev/null <<EOF || return 1
apiVersion: v1
kind: Pod
metadata:
  name: $1
  labels: {app.kubernetes.io/name: perf-writes}
spec:
  restartPolicy: Never
  activeDeadlineSeconds: 600
  # Gone at once when deleted, so a create cut by an interrupt cannot make a client after account_delete listed the clients.
  terminationGracePeriodSeconds: 0
  automountServiceAccountToken: false
  enableServiceLinks: false
  containers:
    - name: account
      image: $ap_image
      # Ready once the administrator logs in (the NetworkPolicy shop-closed refuses the first connections of a new pod).
      command: [/bin/sh, -c, 'export HOME=/tmp; until KC_CLI_PASSWORD="\$KC_BOOTSTRAP_ADMIN_PASSWORD" /opt/keycloak/bin/kcadm.sh config credentials --server http://keycloak:8080 --realm master --user admin > /dev/null 2>&1; do sleep 2; done; touch /tmp/ready; sleep 600']
      env:
        - {name: KC_BOOTSTRAP_ADMIN_USERNAME, value: admin}
      envFrom:
        - secretRef: {name: $ap_secret}
      readinessProbe:
        exec: {command: [test, -e, /tmp/ready]}
        periodSeconds: 2
      resources:
        requests: {cpu: 50m, memory: 128Mi}
        limits: {memory: 512Mi}
      volumeMounts:
        - {name: m, mountPath: /m, readOnly: true}
  volumes:
    - name: m
      configMap: {name: $1}
EOF
  kc wait --for=condition=Ready "pod/$1" --timeout=180s > /dev/null < /dev/null ||
    { echo "writes-account: the pod $1 did not log in to Keycloak in 180 s" >&2; return 1; }
}

account_pod_delete() {
  kc delete pod "$1" --ignore-not-found --wait=false > /dev/null 2>&1 < /dev/null || true
  kc delete configmap "$1" --ignore-not-found > /dev/null 2>&1 < /dev/null || true
}

# account_pods_delete: deletes every account pod of this process (the trap of an interrupt; each one is deleted already otherwise).
account_pods_delete() {
  for apd_pod in $account_pods; do
    account_pod_delete "$apd_pod"
    kc wait --for=delete "pod/$apd_pod" --timeout=60s > /dev/null 2>&1 < /dev/null || true
  done
  account_pods=""
}

# account_create: the client perf-writes and the Secret with its client secret; 1 (with the Secret and the client deleted) when not.
account_create() {
  ac_pod="perf-writes-account-$(date -u +%Y%m%d%H%M%S)-$$-c"
  ac_state="$(mktemp -d)"
  kc delete secret "$secret" --ignore-not-found > /dev/null 2>&1 < /dev/null || true
  if account_pod "$ac_pod"; then
    {
      ac_status=0
      kc exec "$ac_pod" -- /bin/sh /m/account.sh create < /dev/null || ac_status=$?
      echo "$ac_status" > "$ac_state/status"
    } | kc create secret generic "$secret" --from-file=client-secret=/dev/stdin > /dev/null
  fi
  account_pod_delete "$ac_pod"
  ac_length="$(kc get secret "$secret" -o go-template='{{len (index .data "client-secret")}}' < /dev/null 2> /dev/null || echo 0)"
  if [ "$(cat "$ac_state/status" 2> /dev/null)" = 0 ] && case "$ac_length" in "" | 0 | *[!0-9]*) false ;; *) true ;; esac; then
    rm -rf "$ac_state"
    echo "writes: the temporary client $account_client (service account, role admin) is created in the realm backoffice" >&2
    return 0
  fi
  rm -rf "$ac_state"
  echo "writes-account: the client $account_client could not be created (the reason is above)" >&2
  kc delete secret "$secret" --ignore-not-found > /dev/null 2>&1 < /dev/null || true
  account_delete || true
  return 1
}

# account_delete: deletes the client perf-writes (no error when there is none); 1 when it cannot be confirmed.
account_delete() {
  ad_pod="perf-writes-account-$(date -u +%Y%m%d%H%M%S)-$$-d"
  ad_status=1
  if account_pod "$ad_pod" && kc exec "$ad_pod" -- /bin/sh /m/account.sh delete < /dev/null; then
    ad_status=0
    echo "writes: the temporary client $account_client is deleted from the realm backoffice" >&2
  else
    echo "writes-account: the deletion of the client $account_client is not confirmed: run make -C infra/k8s writes-account-delete KUBE_DIR=<directory>" >&2
  fi
  account_pod_delete "$ad_pod"
  return "$ad_status"
}
