#!/bin/sh
# Prepares a clean Ubuntu 26.04 server for the shop (runs ON the server, as root; `make -C infra/k8s bootstrap HOST=...`
# copies it there with argocd/ and runs it). Idempotent: a second run changes nothing that is already right.
#
#   server-bootstrap.sh <payload directory>
#
# Environment (set by bootstrap.sh):
#   K3S_VERSION  the k3s release to install, e.g. v1.36.6+k3s1 (at least v1.36: the chart needs image volumes)
#   TLS_SAN      the address the API of k3s is reached by (added to its certificate), optional
#   API_ALLOW_FROM  the addresses or networks (IPv4 or IPv6, CIDR; separated by spaces) that may reach the API of k3s
#                (port 6443), optional. Empty: the port is closed to the internet, and kubectl works on the server
#                (`ssh ... sudo k3s kubectl`) or through an SSH tunnel. Rules of 6443 for other sources are removed.
# It runs through sudo, as an administrative user who logs in with an SSH key: afterwards sshd takes no password and no
# login of root, so a run as root itself (nobody else could log in then) is refused.
# The payload directory has argocd/ (the manifests of infra/k8s/argocd) and, optionally, sealed-secrets-key.yaml (the
# backup of the key of the Sealed Secrets controller: a Secret or the List that the runbook's command prints; then the
# certificate in the repository stays valid) and, when the repository has it, sealed-secrets.pem (that certificate: when the
# controller's differs, the script stops before it applies the root application).
#
# Before any change it checks: root, the administrative user and its SSH key, Ubuntu 26.04, the k3s version, the
# addresses of API_ALLOW_FROM, the payload. Then: packages, automatic security updates, vm.max_map_count, the AppArmor
# profile runc (also for the runc of k3s), the firewall (ufw: SSH, and the API of k3s only from API_ALLOW_FROM), sshd
# (keys only, no root), journald, k3s (with the kubelet config: image and log retention), Argo CD (the Helm controller of k3s installs
# the pinned chart), the key of Sealed Secrets (from the backup, when given), the Sealed Secrets controller (the same
# Application the root adopts later), the certificate of the controller written to /var/lib/shop-bootstrap/ for
# bootstrap.sh to copy to the repository, and the root application of Argo CD.
# Exit codes: 0 done; 1 a step failed; 2 refused before any change.
set -eu

fail() {
  echo "server-bootstrap: $1" >&2
  exit "${2:-1}"
}
log() { printf '\n== %s\n' "$1"; }

payload="${1:-}"
[ -n "$payload" ] && [ -d "$payload/argocd" ] || fail "usage: server-bootstrap.sh <payload directory with argocd/>" 2

# ---------------------------------------------------------------------------------------------------------------
# Checks before any change
# ---------------------------------------------------------------------------------------------------------------
[ "$(id -u)" -eq 0 ] || fail "must run as root (the user is $(id -un)); nothing was changed" 2

# sshd will refuse root and passwords: the way in that stays is the user who ran this through sudo (bootstrap.sh connects
# with BatchMode, so with a key, and runs sudo -n), and it must be there before anything is closed.
admin_user="${SUDO_USER:-}"
case "$admin_user" in
  "" | root) fail "run it through sudo as an administrative user with an SSH key, not as root (sshd will refuse the login of root): create the user first (infra/k8s/README.md, 0.2); nothing was changed" 2 ;;
esac
admin_home="$(getent passwd "$admin_user" | cut -d: -f6)"
if [ -z "$admin_home" ] || ! grep -Eqs '^([^#]*[[:space:]])?(ssh-|ecdsa-|sk-)' "$admin_home/.ssh/authorized_keys"; then
  fail "the user $admin_user has no SSH key in ~/.ssh/authorized_keys (sshd will refuse passwords): add the key first; nothing was changed" 2
fi

os_release=/etc/os-release
[ -r "$os_release" ] || fail "no $os_release: this is not Ubuntu 26.04; nothing was changed" 2
# Read as text, not sourced: the file is data of the system, not a script to run as root.
os_field() { sed -n "s/^$1=//p" "$os_release" | head -n 1 | tr -d '"'; }
os_id="$(os_field ID)"
os_version="$(os_field VERSION_ID)"
if [ "$os_id" != ubuntu ] || [ "$os_version" != 26.04 ]; then
  fail "supports only Ubuntu 26.04, this is '$os_id $os_version'; nothing was changed" 2
fi

k3s_version="${K3S_VERSION:-}"
case "$k3s_version" in
  v1.[0-9][0-9].[0-9]*+k3s[0-9]*) ;;
  *) fail "K3S_VERSION must look like v1.36.6+k3s1, got '$k3s_version'; nothing was changed" 2 ;;
esac
minor="${k3s_version#v1.}"
minor="${minor%%.*}"
[ "$minor" -ge 36 ] || fail "k3s $k3s_version is older than v1.36 (the chart needs image volumes); nothing was changed" 2

case "${TLS_SAN:-}" in
  *[!A-Za-z0-9.:-]*) fail "TLS_SAN '$TLS_SAN' is not a host name or an address; nothing was changed" 2 ;;
esac

api_allow_from="${API_ALLOW_FROM:-}"
case "$api_allow_from" in
  *[!0-9A-Fa-f.:/\ ]*) fail "API_ALLOW_FROM '$api_allow_from' is not a list of addresses or networks separated by spaces; nothing was changed" 2 ;;
esac
for source in $api_allow_from; do
  case "$source" in
    *[0-9A-Fa-f][.:]*[0-9A-Fa-f] | *[0-9A-Fa-f][.:]*[0-9A-Fa-f]/[0-9] | *[0-9A-Fa-f][.:]*[0-9A-Fa-f]/[0-9][0-9] | *::/[0-9] | *[0-9A-Fa-f][.:]*[0-9A-Fa-f]/1[0-2][0-9]) ;;
    *) fail "API_ALLOW_FROM has '$source', which is not an address or a network (CIDR); nothing was changed" 2 ;;
  esac
  case "$source" in
    */0 | */0[0-9] | /* | */*/*) fail "API_ALLOW_FROM has '$source': the API of k3s is not opened to every address; nothing was changed" 2 ;;
  esac
done

for file in argocd/root.yaml argocd/apps/sealed-secrets.yaml argocd/install/argocd.yaml argocd/install/traefik.yaml; do
  [ -f "$payload/$file" ] || fail "the payload lacks $file; nothing was changed" 2
done
key_file=""
if [ -f "$payload/sealed-secrets-key.yaml" ]; then
  key_file="$payload/sealed-secrets-key.yaml"
  # A Secret, or a List of them (what `kubectl get secret -l ... -o yaml` of the runbook prints: kind: List with the Secrets
  # as items, so `kind: Secret` is indented).
  if ! { grep -q 'sealedsecrets.bitnami.com/sealed-secrets-key' "$key_file" && grep -Eq '^[[:space:]-]*kind: Secret$' "$key_file"; }; then
    fail "sealed-secrets-key.yaml is not a backup of the key of the controller (a Secret, or a List of Secrets, with the label sealedsecrets.bitnami.com/sealed-secrets-key); nothing was changed" 2
  fi
fi

state_dir=/var/lib/shop-bootstrap
kubectl() { k3s kubectl "$@"; }

# wait_until <seconds> <what> <command...>: runs the command every 5 s until it succeeds; fails after the time.
wait_until() {
  limit="$1" what="$2"
  shift 2
  waited=0
  until "$@" > /dev/null 2>&1; do
    [ "$waited" -lt "$limit" ] || fail "timed out after $limit s waiting for $what"
    sleep 5
    waited=$((waited + 5))
  done
}

# write_if_different <path> <mode>: the content on the standard input; leaves a file that is already right alone. Sets
# `written` to 1 when it wrote the file, 0 when it was already right.
write_if_different() {
  new="$(mktemp)"
  cat > "$new"
  if [ -f "$1" ] && cmp -s "$new" "$1"; then
    rm -f "$new"
    written=0
    echo "unchanged: $1"
    return 0
  fi
  written=1
  mkdir -p "$(dirname "$1")"
  install -m "$2" "$new" "$1"
  rm -f "$new"
  echo "written: $1"
}

# ---------------------------------------------------------------------------------------------------------------
log "packages: ufw, unattended-upgrades"
# ---------------------------------------------------------------------------------------------------------------
export DEBIAN_FRONTEND=noninteractive
apt-get update -qq
apt-get install -y -qq ufw unattended-upgrades curl ca-certificates

# ---------------------------------------------------------------------------------------------------------------
log "automatic security updates"
# ---------------------------------------------------------------------------------------------------------------
write_if_different /etc/apt/apt.conf.d/20auto-upgrades 644 << 'EOF2'
APT::Periodic::Update-Package-Lists "1";
APT::Periodic::Unattended-Upgrade "1";
EOF2

# ---------------------------------------------------------------------------------------------------------------
log "vm.max_map_count (Elasticsearch)"
# ---------------------------------------------------------------------------------------------------------------
write_if_different /etc/sysctl.d/90-shop.conf 644 << 'EOF2'
vm.max_map_count=262144
EOF2
if [ "$(sysctl -n vm.max_map_count)" != 262144 ]; then
  sysctl -w vm.max_map_count=262144
fi

# ---------------------------------------------------------------------------------------------------------------
log "AppArmor: the profile runc covers the runc of k3s"
# ---------------------------------------------------------------------------------------------------------------
# The kernel of Ubuntu 26.04 stacks the profile of a container on the label of the runtime that starts it. Ubuntu gives
# its own runc an unconfined profile named runc (/etc/apparmor.d/runc, for /usr/bin/runc only); the runc of k3s is in
# /var/lib/rancher/k3s/data and stays "unconfined", so its containers run as cri-containerd.apparmor.d//&unconfined, which
# denies signals and ptrace between the processes of one container (gosu of Postgres and RabbitMQ hangs, Elasticsearch
# does not start). The profile of a container lets in signals only from runc, crun, unconfined and itself (the template
# of containerd), so the runtime must be labelled exactly runc: one profile named runc for both paths, and Ubuntu's file
# disabled the standard way (a link in /etc/apparmor.d/disable), so that boot does not load two profiles of one name
# (k3s-io/k3s#13625, containerd/containerd#12886). Before k3s: the containers it starts get the right label from the start.
write_if_different /etc/apparmor.d/shop-runc 644 << 'EOF5'
abi <abi/5.0>,
include <tunables/global>

profile runc /{usr/bin,usr/sbin,var/lib/rancher/k3s/data/*/bin}/runc flags=(unconfined) {
  userns,
}
EOF5
mkdir -p /etc/apparmor.d/disable
ln -sf /etc/apparmor.d/runc /etc/apparmor.d/disable/runc
apparmor_parser -r /etc/apparmor.d/shop-runc

# ---------------------------------------------------------------------------------------------------------------
log "firewall: SSH, and the API of k3s only from API_ALLOW_FROM (ufw)"
# ---------------------------------------------------------------------------------------------------------------
# The port of the SSH session this runs in (22 when it is not run over SSH). Ports 80 and 443 are not here: the traffic to
# Traefik is DNAT-ed past the INPUT chain, Cloudflare and the ipAllowList of the chart guard it (D6).
ssh_port="$(printf '%s' "${SSH_CONNECTION:-}" | awk '{print $4}')"
case "$ssh_port" in "" | *[!0-9]*) ssh_port=22 ;; esac
ufw default deny incoming
ufw default allow outgoing
ufw allow "$ssh_port/tcp"
# The API of k3s (6443) is not open to the internet: nothing of the deployment connects to it from outside (Argo CD runs
# in the cluster and pulls), so only the listed addresses of the administrators reach it. The rule of the previous
# versions (every address) and the rules of sources no longer listed are removed; `ufw delete` of a missing rule is not an error.
ufw delete allow 6443/tcp
ufw show added | sed -n 's/^ufw allow from \([^ ]*\) to any port 6443 proto tcp$/\1/p' | while read -r source; do
  case " $api_allow_from " in
    *" $source "*) ;;
    *) ufw delete allow from "$source" to any port 6443 proto tcp ;;
  esac
done
for source in $api_allow_from; do
  ufw allow from "$source" to any port 6443 proto tcp
done
# Pods and services of k3s reach the host (recommended by the k3s documentation for ufw).
ufw allow from 10.42.0.0/16 to any
ufw allow from 10.43.0.0/16 to any
ufw --force enable

# ---------------------------------------------------------------------------------------------------------------
log "sshd: keys only, no login of root"
# ---------------------------------------------------------------------------------------------------------------
# The first value of an option wins in sshd, and the files of sshd_config.d are read in the order of their names before
# the rest of sshd_config: 00- goes before what the image of the provider or cloud-init left there (50-cloud-init.conf may
# say PasswordAuthentication yes). The new config is checked (sshd -t) and read back as sshd sees it (sshd -T) before sshd
# reloads; a config that is wrong or without effect is taken back and sshd keeps running with the old one. Sessions that
# are open stay open: check a new login in a second terminal before closing the one at hand.
sshd_drop_in=/etc/ssh/sshd_config.d/00-shop.conf
sshd_previous="$(mktemp)"
if [ -f "$sshd_drop_in" ]; then cp "$sshd_drop_in" "$sshd_previous"; else rm -f "$sshd_previous"; fi
restore_sshd() {
  if [ -f "$sshd_previous" ]; then install -m 644 "$sshd_previous" "$sshd_drop_in"; else rm -f "$sshd_drop_in"; fi
  rm -f "$sshd_previous"
  fail "$1; the previous config of sshd is back and sshd was not reloaded"
}
write_if_different "$sshd_drop_in" 644 << 'EOF6'
PasswordAuthentication no
KbdInteractiveAuthentication no
PermitRootLogin no
PubkeyAuthentication yes
EOF6
if [ "$written" = 1 ]; then
  sshd -t || restore_sshd "sshd refuses its config with $sshd_drop_in"
  effective="$(sshd -T)" || restore_sshd "sshd could not print its config"
  for option in "passwordauthentication no" "kbdinteractiveauthentication no" "permitrootlogin no" "pubkeyauthentication yes"; do
    printf '%s\n' "$effective" | grep -qix "$option" || restore_sshd "sshd does not take '$option' from $sshd_drop_in (another file sets it first, or sshd_config does not include sshd_config.d)"
  done
  systemctl reload-or-restart ssh
fi
rm -f "$sshd_previous"

# ---------------------------------------------------------------------------------------------------------------
log "journald: the system logs keep at most 200 MB and seven days"
# ---------------------------------------------------------------------------------------------------------------
write_if_different /etc/systemd/journald.conf.d/shop.conf 644 << 'EOF4'
[Journal]
SystemMaxUse=200M
MaxRetentionSec=7day
EOF4
if [ "$written" = 1 ]; then
  systemctl restart systemd-journald
fi

# ---------------------------------------------------------------------------------------------------------------
log "k3s $k3s_version"
# ---------------------------------------------------------------------------------------------------------------
# The kubelet of k3s reads every drop-in in this directory (the recommended place in the k3s documentation, for k3s v1.32
# and later): the garbage collection of unused images and the rotation of the container logs
# (docs/features/deploy-ops/spec.md, "Retencja na serwerze"). The file of the previous version, outside this directory
# and read through kubelet-arg, is removed.
write_if_different /var/lib/rancher/k3s/agent/etc/kubelet.conf.d/90-shop.conf 644 << 'EOF3'
apiVersion: kubelet.config.k8s.io/v1beta1
kind: KubeletConfiguration
imageMaximumGCAge: 1h
imageGCHighThresholdPercent: 75
imageGCLowThresholdPercent: 65
containerLogMaxSize: 50Mi
containerLogMaxFiles: 2
EOF3
kubelet_config_written="$written"
rm -f /etc/rancher/k3s/kubelet.config
write_if_different /etc/rancher/k3s/config.yaml 600 << EOF2
write-kubeconfig-mode: "0600"
${TLS_SAN:+tls-san:
  - $TLS_SAN}
EOF2
k3s_config_written="$written"
wanted="$(printf '%s' "$k3s_version" | sed 's/+/-/')"
installed=""
if command -v k3s > /dev/null 2>&1; then
  installed="$(k3s --version | sed -n 's/^k3s version \(v[^ ]*\).*/\1/p' | head -n 1 | sed 's/+/-/')"
fi
if [ "$installed" = "$wanted" ]; then
  echo "k3s $k3s_version is installed"
  if [ "$k3s_config_written" = 1 ] || [ "$kubelet_config_written" = 1 ]; then
    # k3s and its kubelet read their config only at start. (A fresh install or an upgrade by the installer starts k3s with the new config.)
    echo "the config of k3s changed: restarting k3s"
    systemctl restart k3s
  fi
else
  if [ -n "$installed" ] && [ "$(printf '%s\n%s\n' "$installed" "$wanted" | sort -V | tail -n 1)" = "$installed" ]; then
    fail "k3s $installed is installed, newer than $k3s_version: refusing to downgrade"
  fi
  # The installer of the same release as the binary (the tag of the repository), not whatever get.k3s.io serves today.
  installer="$(mktemp)"
  curl -fsSL "https://raw.githubusercontent.com/k3s-io/k3s/$(printf '%s' "$k3s_version" | sed 's/+/%2B/')/install.sh" -o "$installer" ||
    fail "could not download the installer of k3s $k3s_version"
  INSTALL_K3S_VERSION="$k3s_version" sh "$installer"
  rm -f "$installer"
fi
echo "waiting for the node"
wait_until 300 "the API of k3s" kubectl get nodes
kubectl wait --for=condition=Ready node --all --timeout=300s
wait_until 300 "the Helm controller of k3s" kubectl get crd helmcharts.helm.cattle.io

# ---------------------------------------------------------------------------------------------------------------
log "Traefik: the address of the client is kept (externalTrafficPolicy Local)"
# ---------------------------------------------------------------------------------------------------------------
kubectl apply -f "$payload/argocd/install/traefik.yaml"

# ---------------------------------------------------------------------------------------------------------------
log "Argo CD"
# ---------------------------------------------------------------------------------------------------------------
kubectl apply -f "$payload/argocd/install/argocd.yaml"
wait_until 900 "the CRD of Argo CD" kubectl get crd applications.argoproj.io
kubectl wait --for=condition=Established crd/applications.argoproj.io --timeout=300s
wait_until 900 "the deployments of Argo CD" kubectl -n argocd get deployment argocd-server argocd-repo-server
kubectl -n argocd rollout status deployment/argocd-server --timeout=600s
kubectl -n argocd rollout status deployment/argocd-repo-server --timeout=600s

# ---------------------------------------------------------------------------------------------------------------
log "Sealed Secrets"
# ---------------------------------------------------------------------------------------------------------------
if [ -n "$key_file" ]; then
  # Before the controller starts, so it uses this key instead of making a new one.
  # A copy from the backup of another cluster has its resourceVersion, uid and creationTimestamp, which fail the apply on
  # a repeated run (the Secret exists with others), so they are left out.
  # The copy lives in the payload directory, which bootstrap.sh removes on every exit, also after a failed apply.
  grep -Ev '^[[:space:]-]*(resourceVersion|uid|creationTimestamp):' "$key_file" > "$payload/sealed-secrets-key.clean.yaml" || true
  kubectl apply -f "$payload/sealed-secrets-key.clean.yaml"
  echo "the key of the controller from the backup is in place"
else
  echo "no backup of the key given: the controller makes a new key (the certificate goes to the repository)"
fi
kubectl apply -f "$payload/argocd/apps/sealed-secrets.yaml"
wait_until 900 "the Sealed Secrets controller" kubectl -n kube-system get deployment sealed-secrets-controller
kubectl -n kube-system rollout status deployment/sealed-secrets-controller --timeout=600s
mkdir -p "$state_dir"
chmod 755 "$state_dir"
cert_tmp="$(mktemp)"
kubectl get --raw "/api/v1/namespaces/kube-system/services/http:sealed-secrets-controller:8080/proxy/v1/cert.pem" > "$cert_tmp" ||
  fail "could not read the certificate of the Sealed Secrets controller"
head -n 1 "$cert_tmp" | grep -q -- '-----BEGIN CERTIFICATE-----' || fail "the controller did not return a certificate"
install -m 644 "$cert_tmp" "$state_dir/sealed-secrets.pem"
rm -f "$cert_tmp"
echo "the certificate is in $state_dir/sealed-secrets.pem"
# The sealed secrets of the repository are encrypted with the certificate in the repository: if the controller has another,
# they could not be decrypted, so the root application (and with it the deployment) is not applied.
if [ -f "$payload/sealed-secrets.pem" ] && ! cmp -s "$payload/sealed-secrets.pem" "$state_dir/sealed-secrets.pem"; then
  fail "the certificate of the controller is NOT the one in the repository (infra/k8s/environments/prod/sealed-secrets.pem): the sealed secrets of the repository could not be decrypted. The root application was not applied. Restore the key from the backup (SEALED_KEY_FILE) or seal the secrets again (see the runbook)"
fi

# ---------------------------------------------------------------------------------------------------------------
log "the root application of Argo CD (app-of-apps, branch deploy-images)"
# ---------------------------------------------------------------------------------------------------------------
kubectl apply -f "$payload/argocd/root.yaml"

echo
echo "server-bootstrap: done"
