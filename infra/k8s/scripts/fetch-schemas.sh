#!/bin/sh
# Downloads the JSON schemas that the step kubeconform of check.sh reads from schemas/ (the only step that needs this network access,
# and only when this script runs by hand: `make -C infra/k8s check` itself never downloads anything). Run it after a new Kubernetes
# version (K3S_VERSION in tools.sh), a new kind in the chart, or a new pin below, and commit the result:
#
#   sh scripts/fetch-schemas.sh
#
# schemas/kubernetes/v<version>-standalone-strict/<kind>[-<group>]-<version>.json  the built-in kinds (yannh/kubernetes-json-schema)
# schemas/crds/<group>/<kind>_<version>.json                                     the CRDs of Traefik, Argo CD, the Helm controller
#                                                                                of k3s, Alloy and the Prometheus operator (datreeio/CRDs-catalog)
#
# schemas/LICENSE-* are the license files of both sources at the same commits (schemas/README.md names the authors).
# Both sources are pinned to a commit. The previous files of the version are removed first, so a kind no longer listed disappears.
set -eu

here="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=tools.sh
. "$here/tools.sh"

KUBERNETES_SCHEMAS_COMMIT=8f3a9bddccbbf525cf0ec3580f752659011e1fa8
CRDS_CATALOG_COMMIT=c86448cbf1a840ca62d119259864863897c8748a

# The kinds the rendered chart uses (kubeconform names the file of a kind in lower case, with its group but for the core group).
kubernetes_files="
configmap-v1 persistentvolumeclaim-v1 secret-v1 service-v1 serviceaccount-v1
daemonset-apps-v1 deployment-apps-v1 statefulset-apps-v1
cronjob-batch-v1 job-batch-v1
ingress-networking-v1 networkpolicy-networking-v1
clusterrole-rbac-v1 clusterrolebinding-rbac-v1 role-rbac-v1 rolebinding-rbac-v1
"
crd_files="
argoproj.io/application_v1alpha1
collectors.grafana.com/alloy_v1alpha1
helm.cattle.io/helmchart_v1
helm.cattle.io/helmchartconfig_v1
monitoring.coreos.com/prometheusrule_v1
traefik.io/middleware_v1alpha1
"

out="$TOOLS_REPO/infra/k8s/schemas"
version_dir="v$KUBERNETES_VERSION-standalone-strict"
rm -rf "$out/kubernetes/$version_dir" "$out/crds"
mkdir -p "$out/kubernetes/$version_dir"

fetch() { # <url> <file under schemas/>
  mkdir -p "$out/$(dirname "$2")"
  curl --fail --silent --show-error --location --retry 3 --output "/out/$2" "$1" || { echo "fetch-schemas: cannot download $1" >&2; exit 1; }
}
curl() { docker run --rm -u "$(id -u):$(id -g)" -v "$out:/out" "$CURL_IMAGE" "$@"; }

for file in $kubernetes_files; do
  fetch "https://raw.githubusercontent.com/yannh/kubernetes-json-schema/$KUBERNETES_SCHEMAS_COMMIT/$version_dir/$file.json" "kubernetes/$version_dir/$file.json"
done
for file in $crd_files; do
  fetch "https://raw.githubusercontent.com/datreeio/CRDs-catalog/$CRDS_CATALOG_COMMIT/$file.json" "crds/$file.json"
done
fetch "https://raw.githubusercontent.com/yannh/kubernetes-json-schema/$KUBERNETES_SCHEMAS_COMMIT/LICENSE" LICENSE-kubernetes-json-schema
fetch "https://raw.githubusercontent.com/datreeio/CRDs-catalog/$CRDS_CATALOG_COMMIT/LICENSE" LICENSE-CRDs-catalog
echo "fetch-schemas: ok ($out)"
