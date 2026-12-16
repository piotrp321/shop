# schemas

JSON schemas that `make -C infra/k8s check` (step kubeconform) validates the rendered chart against, without network.
Downloaded by `scripts/fetch-schemas.sh` from two sources pinned to a commit; the files are not edited here.

| Directory | Source | Commit | License |
|---|---|---|---|
| `kubernetes/` | [yannh/kubernetes-json-schema](https://github.com/yannh/kubernetes-json-schema), copyright (C) 2017 Gareth Rushgrove and Yanh Hamon | `8f3a9bddccbbf525cf0ec3580f752659011e1fa8` | Apache-2.0, `LICENSE-kubernetes-json-schema` |
| `crds/` | [datreeio/CRDs-catalog](https://github.com/datreeio/CRDs-catalog), copyright (c) 2022 datree.io; the schemas are derived from the CRDs of their projects (Argo CD, Traefik, k3s, Grafana Alloy, Prometheus operator) | `c86448cbf1a840ca62d119259864863897c8748a` | MIT, `LICENSE-CRDs-catalog` |
