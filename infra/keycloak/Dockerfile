# Keycloak with the login themes of the realms (themes/: worf-store of shop, worf-panel of backoffice). Compose builds
# this image and so does the deployment (ghcr.io/piotrp321/shop/keycloak): the themes are part of the image, so a pod
# starts with the themes of its revision. The base is pinned by the digest of its multi-arch index; the realms
# (realms/) are not in the image: compose mounts them, the chart carries them in the ConfigMap keycloak-realms.
FROM quay.io/keycloak/keycloak:26.8.3@sha256:d4b6ba7b426d96b94d4b47d631d6eaa435c86a4857785491522aec92c51bc222
COPY --chown=1000:0 themes /opt/keycloak/themes
