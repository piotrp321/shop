#!/bin/sh
# The test of scripts/server-bootstrap.sh in a container with Ubuntu 26.04, as root, without k3s and without systemd
# (`make -C infra/k8s check`, step bootstrap, runs it: docker run ... ubuntu:26.04 sh /repo/infra/k8s/tests/bootstrap/test.sh).
#
# Real in the container: the checks (root, the administrative user and its key, os-release, versions, API_ALLOW_FROM), every
# file the script writes (/etc/apt/apt.conf.d, /etc/sysctl.d, /etc/apparmor.d, /etc/ssh/sshd_config.d, /etc/rancher/k3s,
# /var/lib/shop-bootstrap), the ordering and the idempotence of the steps.
# Stubbed (they need the network, the kernel or a running cluster): apt-get, sysctl, apparmor_parser, ufw (it keeps the added
# rules, so `show added` and `delete` answer as the real one), sshd (-t and -T read the drop-in), curl (the installer of k3s,
# which only leaves a stub k3s behind), k3s (its kubectl logs the calls and answers what the script asks for).
set -u

REPO_ROOT=/repo
export REPO_ROOT
# shellcheck source=../../scripts/tools.sh
. /repo/infra/k8s/scripts/tools.sh
k3s_version="v${K3S_VERSION#v}"
k3s_version="$(printf '%s' "$k3s_version" | sed 's/-k3s/+k3s/')"
script=/repo/infra/k8s/scripts/server-bootstrap.sh

fake=/tmp/fake
bin="$fake/bin"
rm -rf "$fake"
mkdir -p "$bin" "$fake/state"
failures=0
ok() { echo "ok   $1"; }
fail() { echo "FAIL $1: $2"; failures=$((failures + 1)); }

cat > "$bin/apt-get" << 'STUB'
#!/bin/sh
echo "apt-get $*" >> /tmp/fake/log
STUB
cat > "$bin/sysctl" << 'STUB'
#!/bin/sh
state=/tmp/fake/state/max_map_count
[ -f "$state" ] || echo 65530 > "$state"
case "$1" in
  -n) cat "$state" ;;
  -w) echo "sysctl $*" >> /tmp/fake/log; echo "${2#*=}" > "$state" ;;
esac
STUB
cat > "$bin/apparmor_parser" << 'STUB'
#!/bin/sh
echo "apparmor_parser $*" >> /tmp/fake/log
STUB
cat > "$bin/systemctl" << 'STUB'
#!/bin/sh
echo "systemctl $*" >> /tmp/fake/log
STUB
cat > "$bin/ufw" << 'STUB'
#!/bin/sh
added=/tmp/fake/state/ufw-added
other=/tmp/fake/state/ufw-other
touch "$added" "$other"
case "$1" in
  show) echo "Added user rules (see 'ufw status' for running firewall):"; sed 's/^/ufw /' "$added"; exit 0 ;;
esac
echo "ufw $*" >> /tmp/fake/log
case "$1" in
  delete) shift; grep -vxF -- "$*" "$added" > "$added.new"; mv "$added.new" "$added" ;;
  allow) grep -qxF -- "$*" "$added" || echo "$*" >> "$added" ;;
  *) echo "$*" >> "$other" ;;
esac
cat "$added" "$other" | sort -u > /tmp/fake/state/ufw-rules
STUB
# sshd: -t checks the config, -T prints it as sshd reads it (lower case). FAKE_SSHD_INVALID: the config is refused;
# FAKE_SSHD_SHADOWED: another file sets PasswordAuthentication first, so the drop-in has no effect on it.
cat > "$bin/sshd" << 'STUB'
#!/bin/sh
echo "sshd $*" >> /tmp/fake/log
case "$1" in
  -t) [ -z "${FAKE_SSHD_INVALID:-}" ] || { echo "/etc/ssh/sshd_config.d/00-shop.conf: bad configuration option" >&2; exit 255; } ;;
  -T)
    if [ -n "${FAKE_SSHD_SHADOWED:-}" ]; then
      echo "passwordauthentication yes"
      tr '[:upper:]' '[:lower:]' < /etc/ssh/sshd_config.d/00-shop.conf | grep -v '^passwordauthentication'
    else
      tr '[:upper:]' '[:lower:]' < /etc/ssh/sshd_config.d/00-shop.conf
    fi ;;
esac
STUB
# curl: the installer of k3s. It records the version it was asked for and leaves a stub k3s on the PATH.
cat > "$bin/curl" << 'STUB'
#!/bin/sh
echo "curl $*" >> /tmp/fake/log
[ -z "${FAKE_CURL_FAIL:-}" ] || { echo "curl: (22) The requested URL returned error: 404" >&2; exit 22; }
while [ $# -gt 0 ]; do [ "$1" = -o ] && out="$2"; shift; done
cat > "$out" << 'INSTALLER'
echo "installer INSTALL_K3S_VERSION=$INSTALL_K3S_VERSION" >> /tmp/fake/log
echo "$INSTALL_K3S_VERSION" > /tmp/fake/state/k3s-version
cp /tmp/fake/k3s-stub /tmp/fake/bin/k3s
INSTALLER
STUB
cat > "$fake/k3s-stub" << 'STUB'
#!/bin/sh
version="$(cat /tmp/fake/state/k3s-version)"
if [ "$1" = --version ]; then
  echo "k3s version $version (abcdef12)"
  echo "go version go1.25.0"
  exit 0
fi
shift # kubectl
echo "kubectl $*" >> /tmp/fake/log
case "$1" in
  apply) shift; [ "$1" = -f ] && echo "applied $(basename "$2") $(sha256sum < "$2" | cut -d' ' -f1)" >> /tmp/fake/log
    # a real apply of a Secret that exists fails on the metadata of another cluster
    if [ "$1" = -f ] && grep -Eq '^[[:space:]-]*(resourceVersion|uid|creationTimestamp): .' "$2"; then echo "stale-metadata $(basename "$2")" >> /tmp/fake/log; fi ;;
  get) [ "$2" = --raw ] && cat /tmp/fake/cert.pem ;;
esac
exit 0
STUB
chmod +x "$bin"/* "$fake/k3s-stub"
printf -- '-----BEGIN CERTIFICATE-----\nMIIDfakecertificate\n-----END CERTIFICATE-----\n' > "$fake/cert.pem"
PATH="$bin:$PATH"
export PATH

payload="$fake/payload"
mkdir -p "$payload"
cp -R /repo/infra/k8s/argocd "$payload/argocd"
keyfile="$fake/key.yaml"
KEY_MATERIAL="PRIVATEKEYMATERIALDONOTPRINT"
cat > "$keyfile" << YAML
apiVersion: v1
kind: Secret
metadata:
  name: sealed-secrets-key
  namespace: kube-system
  labels:
    sealedsecrets.bitnami.com/sealed-secrets-key: active
data:
  tls.key: $KEY_MATERIAL
YAML

# The administrative user the script is run by through sudo, with an SSH key; and users it must refuse.
useradd -m shopadmin
mkdir -p /home/shopadmin/.ssh
# A key with options in front, as sshd accepts it.
echo "no-agent-forwarding ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIFakeKeyOfTheTest shopadmin@test" > /home/shopadmin/.ssh/authorized_keys
useradd -m nokey
useradd -m emptykey
mkdir -p /home/emptykey/.ssh
printf '# no key here: ssh-ed25519 in a comment\n\n' > /home/emptykey/.ssh/authorized_keys
SUDO_USER=shopadmin
export SUDO_USER
sshd_drop_in=/etc/ssh/sshd_config.d/00-shop.conf

touched_files="$sshd_drop_in /etc/apt/apt.conf.d/20auto-upgrades /etc/sysctl.d/90-shop.conf /etc/apparmor.d/shop-runc /etc/apparmor.d/disable/runc /etc/rancher/k3s/config.yaml /var/lib/rancher/k3s/agent/etc/kubelet.conf.d/90-shop.conf /var/lib/shop-bootstrap/sealed-secrets.pem"
clean_system() {
  for file in $touched_files; do rm -f "$file"; done
  rm -f "$fake/log" "$fake/state/"* "$bin/k3s"
  : > "$fake/log"
}
nothing_changed() {
  for file in $touched_files; do [ ! -e "$file" ] || return 1; done
  [ ! -s "$fake/log" ]
}
fingerprint() { for file in $touched_files; do [ -f "$file" ] && sha256sum "$file"; done; cat "$fake/state/ufw-rules" 2> /dev/null; }

run() { K3S_VERSION="$k3s_version" sh "$script" "$@" > "$fake/out" 2>&1; status=$?; }

# --- refusals: before any change -------------------------------------------------------------------------------

clean_system
setpriv --reuid=65534 --regid=65534 --clear-groups env K3S_VERSION="$k3s_version" sh "$script" "$payload" > "$fake/out" 2>&1
status=$?
if [ "$status" -eq 2 ] && grep -q 'must run as root' "$fake/out" && nothing_changed; then ok "without root: refused with exit 2, nothing changed"; else
  fail "no root" "status $status: $(cat "$fake/out")"; fi

cp /etc/os-release "$fake/os-release.orig"
for system in 'ID=debian\nVERSION_ID="12"' 'ID=ubuntu\nVERSION_ID="22.04"' 'ID=ubuntu\nVERSION_ID="24.04"' 'ID=ubuntu\nVERSION_ID="25.10"'; do
  printf '%b\n' "$system" > /etc/os-release
  run "$payload"
  if [ "$status" -eq 2 ] && grep -q 'supports only Ubuntu 26.04' "$fake/out" && nothing_changed; then ok "another system ($(printf '%b' "$system" | tr '\n' ' ')): refused with exit 2, nothing changed"; else
    fail "other system" "status $status: $(cat "$fake/out")"; fi
done
cp "$fake/os-release.orig" /etc/os-release

for version in "" "v1.35.9+k3s1" "v1.36.6-k3s1" "latest" "v1.9.0+k3s1"; do
  K3S_VERSION="$version" sh "$script" "$payload" > "$fake/out" 2>&1
  status=$?
  if [ "$status" -eq 2 ] && nothing_changed; then ok "k3s version '$version' is refused with exit 2, nothing changed"; else
    fail "version" "'$version' status $status: $(cat "$fake/out")"; fi
done

for san in 'a b' 'x;rm -rf /' "\$(id)" '"quoted"'; do
  TLS_SAN="$san" run "$payload"
if   [ "$status" -eq 2 ] && nothing_changed; then ok "TLS_SAN '$san' is refused, nothing changed"; else fail "tls san" "'$san' status $status"; fi
done

for user in "" root nokey emptykey no-such-user; do
  SUDO_USER="$user" run "$payload"
  if [ "$status" -eq 2 ] && nothing_changed; then ok "run by '$user' (root itself, or a user without an SSH key) is refused, nothing changed"; else
    fail "admin user" "'$user' status $status: $(cat "$fake/out")"; fi
done
(unset SUDO_USER; K3S_VERSION="$k3s_version" sh "$script" "$payload" > "$fake/out" 2>&1)
status=$?
if [ "$status" -eq 2 ] && grep -q 'not as root' "$fake/out" && nothing_changed; then ok "run as root without sudo is refused, nothing changed"; else fail "no sudo" "status $status: $(cat "$fake/out")"; fi

for sources in '203.0.113.7;id' "\$(id)" 'office' '0.0.0.0/0' '0.0.0.0/00' '::/0' '203.0.113.7 0.0.0.0/0' '203.0.113.0/24/8' '/24'; do
  API_ALLOW_FROM="$sources" run "$payload"
  if [ "$status" -eq 2 ] && nothing_changed; then ok "API_ALLOW_FROM '$sources' is refused, nothing changed"; else fail "api allow from" "'$sources' status $status: $(cat "$fake/out")"; fi
done

run "$fake/does-not-exist"
if [ "$status" -eq 2 ] && nothing_changed; then ok "a missing payload is refused, nothing changed"; else fail "payload" "status $status"; fi
run
if [ "$status" -eq 2 ] && nothing_changed; then ok "no argument is a usage error, nothing changed"; else fail "usage" "status $status"; fi

cp -R "$payload" "$fake/payload-broken"
rm "$fake/payload-broken/argocd/root.yaml"
run "$fake/payload-broken"
if [ "$status" -eq 2 ] && nothing_changed; then ok "a payload without root.yaml is refused, nothing changed"; else fail "payload file" "status $status"; fi

cp -R "$payload" "$fake/payload-badkey"
echo "kind: Secret" > "$fake/payload-badkey/sealed-secrets-key.yaml"
run "$fake/payload-badkey"
if [ "$status" -eq 2 ] && nothing_changed; then ok "a key backup without the label of the key is refused, nothing changed"; else fail "bad key" "status $status"; fi

# --- the first run -----------------------------------------------------------------------------------------------

clean_system
# What a server prepared by the previous version has: the API of k3s open to every address, and to an address that is no
# longer on the list.
printf '%s\n' "allow 6443/tcp" "allow from 198.51.100.1 to any port 6443 proto tcp" > "$fake/state/ufw-added"
API_ALLOW="203.0.113.50 2001:db8:1::/48"
API_ALLOW_FROM="$API_ALLOW" TLS_SAN=203.0.113.7 run "$payload"
log="$(cat "$fake/log")"
if ! grep -q '^systemctl restart k3s' "$fake/log"; then ok "the first run does not restart a freshly installed k3s"; else fail "first restart" "$(grep systemctl "$fake/log")"; fi
if [ "$(grep -c '^systemctl restart systemd-journald$' "$fake/log")" -eq 1 ]; then ok "the first run restarts journald once for its new config"; else fail "journald restart" "$(grep systemctl "$fake/log")"; fi
if [ "$status" -eq 0 ]; then ok "the first run ends with exit 0"; else fail "first run" "status $status: $(tail -n 15 "$fake/out")"; fi
if grep -q 'APT::Periodic::Unattended-Upgrade "1";' /etc/apt/apt.conf.d/20auto-upgrades; then ok "automatic security updates are configured"; else fail "unattended" "missing"; fi
if [ "$(cat /etc/sysctl.d/90-shop.conf)" = "vm.max_map_count=262144" ] && [ "$(cat "$fake/state/max_map_count")" = 262144 ]; then ok "vm.max_map_count is set now and kept in /etc/sysctl.d"; else fail "sysctl" "wrong"; fi
if grep -qxF 'profile runc /{usr/bin,usr/sbin,var/lib/rancher/k3s/data/*/bin}/runc flags=(unconfined) {' /etc/apparmor.d/shop-runc \
  && [ "$(readlink /etc/apparmor.d/disable/runc)" = /etc/apparmor.d/runc ] && grep -qx 'apparmor_parser -r /etc/apparmor.d/shop-runc' "$fake/log" \
  && [ "$(grep -n -e '^apparmor_parser' -e '^installer ' "$fake/log" | head -n 1 | cut -d: -f2 | cut -d' ' -f1)" = apparmor_parser ]; then ok "one profile named runc covers the runc of k3s, Ubuntu's is disabled, loaded before k3s is installed"; else fail "apparmor" "$(cat /etc/apparmor.d/shop-runc 2>&1; ls -l /etc/apparmor.d/disable 2>&1; grep -e apparmor -e installer "$fake/log")"; fi
rules="$(cat "$fake/state/ufw-rules")"
for rule in "default deny incoming" "allow 22/tcp" "allow from 203.0.113.50 to any port 6443 proto tcp" "allow from 2001:db8:1::/48 to any port 6443 proto tcp" "--force enable"; do
if   printf '%s\n' "$rules" | grep -qxF -- "$rule"; then ok "ufw: $rule"; else fail "ufw" "no '$rule' in: $rules"; fi
done
if [ "$(printf '%s\n' "$rules" | grep -c 6443)" -eq 2 ]; then ok "ufw: the API of k3s is open only to the listed addresses (the rule for every address and the rule of an address off the list are removed)"; else fail "ufw 6443" "$rules"; fi
if [ "$(cat "$sshd_drop_in")" = "$(printf 'PasswordAuthentication no\nKbdInteractiveAuthentication no\nPermitRootLogin no\nPubkeyAuthentication yes')" ]; then ok "sshd takes keys only and no login of root (the drop-in read before the others)"; else fail "sshd drop-in" "$(cat "$sshd_drop_in" 2>&1)"; fi
if [ "$(grep -e '^sshd ' -e '^systemctl reload-or-restart ssh$' "$fake/log" | tr '\n' ';')" = "sshd -t;sshd -T;systemctl reload-or-restart ssh;" ]; then ok "sshd reloads once, after its config was checked and read back"; else fail "sshd reload" "$(grep -e sshd -e 'systemctl' "$fake/log")"; fi
if printf '%s\n' "$rules" | grep -Eq 'allow (80|443)(/tcp)?$'; then fail "ufw" "ports 80 or 443 are opened"; else ok "ufw does not open 80 and 443 (Cloudflare and the ipAllowList guard them)"; fi
if grep -q 'tls-san:' /etc/rancher/k3s/config.yaml && grep -q '^  - 203.0.113.7$' /etc/rancher/k3s/config.yaml; then ok "k3s config has the address of the server in tls-san"; else fail "tls-san" "$(cat /etc/rancher/k3s/config.yaml)"; fi
if ! grep -q 'kubelet-arg' /etc/rancher/k3s/config.yaml; then ok "k3s config does not read the kubelet with kubelet-arg"; else fail "kubelet-arg" "$(cat /etc/rancher/k3s/config.yaml)"; fi
kubelet_drop_in=/var/lib/rancher/k3s/agent/etc/kubelet.conf.d/90-shop.conf
if grep -qx 'containerLogMaxSize: 50Mi' "$kubelet_drop_in" && grep -qx 'containerLogMaxFiles: 2' "$kubelet_drop_in" && grep -qx 'imageMaximumGCAge: 1h' "$kubelet_drop_in"; then ok "the kubelet drop-in keeps 50Mi x 2 of container logs and the image GC"; else fail "kubelet drop-in" "$(cat "$kubelet_drop_in")"; fi
if [ "$(printf '%s\n' "$log" | grep -c '^installer ')" -eq 1 ] && printf '%s\n' "$log" | grep -qx "installer INSTALL_K3S_VERSION=$k3s_version"; then ok "k3s is installed once, in the pinned version $k3s_version"; else fail "installer" "$log"; fi
if printf '%s\n' "$log" | grep -q "curl .*raw.githubusercontent.com/k3s-io/k3s/$(printf '%s' "$k3s_version" | sed 's/+/%2B/')/install.sh"; then ok "the installer comes from the tag of the release, not from a moving URL"; else fail "installer url" "$log"; fi
order="$(printf '%s\n' "$log" | grep '^applied ' | cut -d' ' -f2)"
if [ "$order" = "$(printf 'traefik.yaml\nargocd.yaml\nsealed-secrets.yaml\nroot.yaml')" ]; then ok "applied in order: Traefik, Argo CD, Sealed Secrets, root"; else fail "order" "$order"; fi
if [ "$(cat /var/lib/shop-bootstrap/sealed-secrets.pem)" = "$(cat "$fake/cert.pem")" ]; then ok "the certificate of the controller is in /var/lib/shop-bootstrap"; else fail "cert" "differs"; fi
if grep -q 'no backup of the key given' "$fake/out"; then ok "without a backup the output says the controller makes a new key"; else fail "no backup message" "missing"; fi
first="$(fingerprint)"
first_applied="$(printf '%s\n' "$log" | grep '^applied ')"

# --- the second run: nothing breaks, nothing is done twice -------------------------------------------------------

: > "$fake/log"
API_ALLOW_FROM="$API_ALLOW" TLS_SAN=203.0.113.7 run "$payload"
log2="$(cat "$fake/log")"
if ! grep -q -e '^sshd ' -e '^systemctl reload-or-restart ssh$' "$fake/log"; then ok "the second run leaves sshd alone"; else fail "sshd again" "$(grep -e sshd -e systemctl "$fake/log")"; fi
if [ "$status" -eq 0 ]; then ok "the second run ends with exit 0"; else fail "second run" "status $status: $(tail -n 15 "$fake/out")"; fi
if [ "$(fingerprint)" = "$first" ]; then ok "the second run leaves the files and the firewall rules as they were"; else fail "idempotent" "the state changed"; fi
if printf '%s\n' "$log2" | grep -q '^installer '; then fail "reinstall" "k3s was installed again"; else ok "the second run does not install k3s again"; fi
if printf '%s\n' "$log2" | grep -q '^sysctl -w'; then fail "sysctl again" "set again"; else ok "the second run does not set vm.max_map_count again"; fi
if [ "$(printf '%s\n' "$log2" | grep '^applied ')" = "$first_applied" ]; then ok "the second run applies the same manifests"; else fail "manifests" "differ"; fi
if [ "$(grep -c 'unchanged:' "$fake/out")" -ge 3 ]; then ok "the second run reports the files as unchanged"; else fail "unchanged" "$(cat "$fake/out")"; fi

# --- a different tls-san rewrites only the k3s config ------------------------------------------------------------

TLS_SAN=198.51.100.9 run "$payload"
if grep -q '^  - 198.51.100.9$' /etc/rancher/k3s/config.yaml; then ok "a new address changes the k3s config"; else fail "new san" "$(cat /etc/rancher/k3s/config.yaml)"; fi
if [ "$(grep -c '^systemctl restart k3s$' "$fake/log")" -eq 1 ]; then ok "a changed k3s config (same version) restarts k3s once"; else fail "restart" "$(grep systemctl "$fake/log")"; fi
: > "$fake/log"
TLS_SAN=198.51.100.9 run "$payload"
if ! grep -q '^systemctl' "$fake/log"; then ok "an unchanged k3s config does not restart k3s"; else fail "restart again" "$(grep systemctl "$fake/log")"; fi

# --- no API_ALLOW_FROM: the API of k3s is closed to the internet ---------------------------------------------------

TLS_SAN=198.51.100.9 run "$payload"
if [ "$status" -eq 0 ] && ! grep -q 6443 "$fake/state/ufw-rules" && grep -qxF "allow 22/tcp" "$fake/state/ufw-rules"; then ok "without API_ALLOW_FROM no rule opens 6443, SSH stays open"; else fail "closed api" "status $status: $(cat "$fake/state/ufw-rules")"; fi

# --- a config sshd refuses, or one without effect, is taken back and sshd is not reloaded --------------------------

for case in FAKE_SSHD_INVALID FAKE_SSHD_SHADOWED; do
  clean_system
  env "$case=1" K3S_VERSION="$k3s_version" sh "$script" "$payload" > "$fake/out" 2>&1
  status=$?
  if [ "$status" -eq 1 ] && [ ! -e "$sshd_drop_in" ] && ! grep -q '^systemctl reload-or-restart ssh$' "$fake/log" && ! grep -q '^installer ' "$fake/log" \
    && grep -q 'the previous config of sshd is back' "$fake/out"; then ok "$case: exit 1, the drop-in is removed, sshd is not reloaded, nothing later runs"; else
    fail "$case" "status $status: $(tail -n 3 "$fake/out")"; fi
done
clean_system
printf 'PasswordAuthentication no\n' > "$sshd_drop_in"
FAKE_SSHD_INVALID=1 run "$payload"
if [ "$status" -eq 1 ] && [ "$(cat "$sshd_drop_in")" = "PasswordAuthentication no" ]; then ok "a refused config puts the previous drop-in back"; else fail "sshd restore" "status $status: $(cat "$sshd_drop_in" 2>&1)"; fi

# --- the key from the backup -------------------------------------------------------------------------------------

clean_system
cp -R "$payload" "$fake/payload-key"
cp "$keyfile" "$fake/payload-key/sealed-secrets-key.yaml"
run "$fake/payload-key"
order="$(grep '^applied ' "$fake/log" | cut -d' ' -f2)"
if [ "$status" -eq 0 ] && [ "$order" = "$(printf 'traefik.yaml\nargocd.yaml\nsealed-secrets-key.clean.yaml\nsealed-secrets.yaml\nroot.yaml')" ]; then ok "with a backup the key is applied before the controller"; else fail "key order" "status $status: $order"; fi
if grep -q "$KEY_MATERIAL" "$fake/out" "$fake/log"; then fail "key printed" "the key material is in the output or the log"; else ok "the key material is not printed"; fi

# --- the backup in the format of the command of the runbook (kind: List) ------------------------------------------

clean_system
cp -R "$payload" "$fake/payload-list"
cat > "$fake/payload-list/sealed-secrets-key.yaml" << YAML
apiVersion: v1
items:
- apiVersion: v1
  data:
    tls.crt: AAAA
    tls.key: $KEY_MATERIAL
  kind: Secret
  metadata:
    labels:
      sealedsecrets.bitnami.com/sealed-secrets-key: active
    name: sealed-secrets-key7xk2p
    namespace: kube-system
  type: kubernetes.io/tls
kind: List
metadata:
  resourceVersion: ""
YAML
run "$fake/payload-list"
if [ "$status" -eq 0 ] && grep -q '^applied sealed-secrets-key.clean.yaml' "$fake/log"; then ok "a backup in the format of the runbook (a List of Secrets) is accepted and applied"; else fail "list backup" "status $status: $(tail -n 3 "$fake/out")"; fi

# --- a backup with the metadata of the old cluster is applied without it (a repeated run must not conflict) --------

clean_system
cp -R "$payload" "$fake/payload-meta"
cat > "$fake/payload-meta/sealed-secrets-key.yaml" << YAML
apiVersion: v1
kind: Secret
metadata:
  creationTimestamp: "2026-12-10T10:00:00Z"
  labels:
    sealedsecrets.bitnami.com/sealed-secrets-key: active
  name: sealed-secrets-key7xk2p
  namespace: kube-system
  resourceVersion: "4711"
  uid: 0b9c2a1e-0000-4000-8000-000000000000
data:
  tls.key: $KEY_MATERIAL
YAML
run "$fake/payload-meta"
if [ "$status" -eq 0 ] && grep -q '^applied sealed-secrets-key.clean.yaml' "$fake/log" && ! grep -q '^stale-metadata' "$fake/log"; then ok "resourceVersion, uid and creationTimestamp of the backup are not applied"; else fail "stale metadata" "status $status: $(grep -E 'stale|applied sealed' "$fake/log")"; fi

# --- the certificate of the repository against the controller's, before the root ---------------------------------

clean_system
cp -R "$payload" "$fake/payload-cert"
cp "$fake/cert.pem" "$fake/payload-cert/sealed-secrets.pem"
run "$fake/payload-cert"
if [ "$status" -eq 0 ] && grep -q '^applied root.yaml' "$fake/log"; then ok "the certificate of the repository equals the controller's: the root is applied"; else fail "same cert" "status $status"; fi
clean_system
printf -- '-----BEGIN CERTIFICATE-----\nMIIDanothercert\n-----END CERTIFICATE-----\n' > "$fake/payload-cert/sealed-secrets.pem"
run "$fake/payload-cert"
if [ "$status" -eq 1 ] && grep -q 'NOT the one in the repository' "$fake/out" && ! grep -q '^applied root.yaml' "$fake/log"; then ok "another certificate than the repository's: exit 1 and the root is not applied"; else fail "other cert" "status $status: $(tail -n 3 "$fake/out")"; fi

# --- downgrade and a failing installer --------------------------------------------------------------------------

echo "v1.37.1+k3s1" > "$fake/state/k3s-version"
run "$payload"
if [ "$status" -eq 1 ] && grep -q 'refusing to downgrade' "$fake/out"; then ok "an installed k3s newer than the pinned one is not downgraded"; else fail "downgrade" "status $status: $(tail -n 3 "$fake/out")"; fi

clean_system
FAKE_CURL_FAIL=1 run "$payload"
if [ "$status" -eq 1 ] && grep -q 'could not download the installer' "$fake/out" && ! grep -q '^installer ' "$fake/log"; then ok "a failing download of the installer stops the script with exit 1"; else
  fail "curl fails" "status $status: $(tail -n 3 "$fake/out")"; fi

[ "$failures" -eq 0 ] || { echo "$failures failure(s)"; exit 1; }
echo "all passed"
