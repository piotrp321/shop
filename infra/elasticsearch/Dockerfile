# Elasticsearch with the Polish analysis plugin (stemmer `polish_stem`) used by the product search index. Compose
# builds this image and so does the deployment (ghcr.io/piotrp321/shop/elasticsearch): the plugin is installed here,
# at build time, never when a container starts. The base is pinned by the digest of its multi-arch index; the plugin
# installed by elasticsearch-plugin always has the version of this Elasticsearch.
#
# Security (docs/features/cluster-isolation/spec.md, D2): the static roles are part of the image (roles.yml), the users
# of the file realm are created by entrypoint.sh on every start from the environment of the container.
FROM docker.elastic.co/elasticsearch/elasticsearch:9.6.0@sha256:af6b869f3145a0f58406a780a6a212e50f54ab52f7eee94b402790d45858cb17
# The tag is the newest 9.6 one, but its RHEL layer is older than the security fixes of glibc, openssl and zstd
# (make -C infra/k8s scan-images). `microdnf upgrade` brings them to the current UBI 9 repositories. Drop the upgrade
# when the tag has nothing to upgrade.
USER root
RUN microdnf -y upgrade --refresh --nodocs && microdnf clean all
USER elasticsearch
RUN elasticsearch-plugin install --batch analysis-stempel
COPY --chown=1000:0 --chmod=0660 roles.yml /usr/share/elasticsearch/config/roles.yml
COPY --chmod=0755 entrypoint.sh /usr/local/bin/shop-entrypoint.sh
# The original entrypoint of the image (tini, then the official script) runs last; setting ENTRYPOINT clears CMD, so it is repeated.
ENTRYPOINT ["/bin/tini", "--", "/usr/local/bin/shop-entrypoint.sh"]
CMD ["eswrapper"]
