# Keycloak with the login themes of the realms (themes/: worf-store of shop, worf-panel of backoffice). Compose builds
# this image and so does the deployment (ghcr.io/piotrp321/shop/keycloak): the themes are part of the image, so a pod
# starts with the themes of its revision. The base is pinned by the digest of its multi-arch index; the realms
# (realms/) are not in the image: compose mounts them, the chart carries them in the ConfigMap keycloak-realms.
FROM quay.io/keycloak/keycloak:26.8.2@sha256:b12c63c23040beff917078db3d32acfefae21383dc96362cd4b47dd7a9e3ec43
COPY --chown=1000:0 themes /opt/keycloak/themes
