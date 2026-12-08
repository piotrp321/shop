# Elasticsearch with the Polish analysis plugin (stemmer `polish_stem`) used by the product search index. Compose
# builds this image and so does the deployment (ghcr.io/piotrp321/shop/elasticsearch): the plugin is installed here,
# at build time, never when a container starts. The base is pinned by the digest of its multi-arch index; the plugin
# installed by elasticsearch-plugin always has the version of this Elasticsearch.
FROM docker.elastic.co/elasticsearch/elasticsearch:9.6.0@sha256:af6b869f3145a0f58406a780a6a212e50f54ab52f7eee94b402790d45858cb17
RUN elasticsearch-plugin install --batch analysis-stempel
