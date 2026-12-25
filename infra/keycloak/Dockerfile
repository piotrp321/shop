# Keycloak with the login themes of the realms (themes/: worf-store of shop, worf-panel of backoffice). Compose builds
# this image and so does the deployment (ghcr.io/piotrp321/shop/keycloak): the themes are part of the image, so a pod
# starts with the themes of its revision. The base is pinned by the digest of its multi-arch index; the realms
# (realms/) are not in the image: compose mounts them, the chart carries them in the ConfigMap keycloak-realms.
FROM quay.io/keycloak/keycloak:26.8.4-1@sha256:2fb894a2f22d48cecaf538fa7c552e6cbd8958dbd4f39f5c2718fbdf37778b17
COPY --chown=1000:0 themes /opt/keycloak/themes
