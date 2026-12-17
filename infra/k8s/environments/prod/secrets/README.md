# Sealed secrets of the environment

SealedSecret resources written by `infra/k8s/scripts/seal-secrets.sh` (encrypted with the certificate
`../sealed-secrets.pem`; safe to commit). The `secrets` application of Argo CD applies them to the namespace `shop`:

- `shop-secrets.yaml`: the keys of `infra/scripts/init-env.sh`; every container reads only the keys of its set (`shop.secretEnv`);
- `shop-exporter.yaml`: `POSTGRES_EXPORTER_DSN`, the DSN of the role `exporter` (`pg_monitor` only) with the password of `EXPORTER_DB_PASSWORD`,
  and `REDIS_PASSWORD` and `ELASTICSEARCH_EXPORTER_PASSWORD`, the same values as in `shop-secrets.yaml`; the exporters of Postgres, Redis
  and Elasticsearch in Alloy read it (it may not read `shop-secrets.yaml`); sealed together with those keys;
- `shop-brevo-smtp.yaml`: `BREVO_SMTP_LOGIN` and `BREVO_SMTP_PASSWORD`;
- `shop-origin-tls.yaml`: the Cloudflare Origin CA certificate and key (type `kubernetes.io/tls`).

The runbook (`infra/k8s/README.md`) says when each is written. Never put a plain Secret here.
