"""Basic HTTP checks of the smoke test, run inside the cluster (scripts/smoke.sh pipes this file to `python -` in a pod).

The pod reaches the ingresses through Traefik with the Host header, so no port of the host is involved. After the install and
after the upgrade: the API (/health), the store and the panel answer, the panel gets its configuration, the security headers,
no source maps in the production images, the body limits of the ingress, the realms answer and the realm master and the
administration console are not reachable. Every failed check raises with a message; the exit code is then not zero.
"""

import http.client
import json
import re
import socket
import time
import urllib.error
import urllib.parse
import urllib.request

TRAEFIK = "http://traefik.kube-system.svc.cluster.local"
DOMAIN = "localhost"


def request(method, url, host=None, body=None, headers=None, form=None):
    """Returns (status, headers, text); an HTTP error status is a result, not an exception."""
    data = None
    headers = dict(headers or {})
    if host:
        headers["Host"] = host
    if body is not None:
        data = json.dumps(body).encode()
        headers["Content-Type"] = "application/json"
    if form is not None:
        data = urllib.parse.urlencode(form).encode()
    req = urllib.request.Request(url, data=data, method=method, headers=headers)
    try:
        with urllib.request.urlopen(req, timeout=60) as response:
            return response.status, response.headers, response.read().decode(errors="replace")
    except urllib.error.HTTPError as error:
        return error.code, error.headers, error.read().decode(errors="replace")


def raw_get(path, sub):
    """GET with the path exactly as given (no normalization on the client side). Returns (status, text)."""
    connection = http.client.HTTPConnection(TRAEFIK.split("//", 1)[1], timeout=60)
    try:
        connection.putrequest("GET", path, skip_host=True, skip_accept_encoding=True)
        connection.putheader("Host", f"{sub}.{DOMAIN}" if sub else DOMAIN)
        connection.endheaders()
        response = connection.getresponse()
        return response.status, response.read().decode(errors="replace")
    finally:
        connection.close()


def through_ingress(path, sub="", **kwargs):
    host = f"{sub}.{DOMAIN}" if sub else DOMAIN
    return request(kwargs.pop("method", "GET"), TRAEFIK + path, host=host, **kwargs)


def expect(condition, message):
    if not condition:
        raise AssertionError(message)
    print(f"ok: {message}")


def retry(description, function, seconds=120):
    """Calls function until it returns a truthy value (a page that is built on the first request, a message in transit)."""
    deadline = time.time() + seconds
    last = None
    while time.time() < deadline:
        try:
            last = function()
            if last:
                return last
        except (urllib.error.URLError, OSError, AssertionError) as error:
            last = error
        time.sleep(2)
    raise AssertionError(f"{description}: not satisfied in {seconds} s (last: {last})")


def check_api_and_store():
    status, _, text = through_ingress("/health", "api")
    expect(status == 200 and '"status":"ok"' in text.replace(" ", ""), "the /health of the API answers ok")

    # The page is rendered on the first request (then kept by Varnish) from the catalog the job `initialize` loaded.
    def home():
        status, headers, text = through_ingress("/")
        return (status, headers, text) if status == 200 and re.search(r'href="/p[0-9]+-', text) else None

    status, headers, text = retry("the home page of the store lists products", home)
    expect(True, "the home page of the store lists products")
    # Varnish keeps the HTML (after an upgrade too: the Job purge-caches dropped the pages of the old revision), and every
    # script and stylesheet the page names answers (the files of the revision that rendered it).
    _, cached, page = through_ingress("/")
    expect(cached.get("X-Cache") in ("HIT", "STALE"), f"Varnish answers the home page from its cache (X-Cache {cached.get('X-Cache')})")
    assets = [path for path in SCRIPT_SRC.findall(page) + STYLESHEET_HREF.findall(page) if path.startswith("/_next/static/")]
    expect(len(assets) > 0, f"the home page names its files under /_next/static/ ({len(assets)})")
    for path in assets:
        status, _, _ = through_ingress(path)
        expect(status == 200, f"the store serves {path} (status {status})")
    expect("noindex" in headers.get("X-Robots-Tag", ""), "the store sends X-Robots-Tag with noindex")
    # A search phrase is one path segment in the spelling of encodeURIComponent: an encoded slash or backslash must
    # reach the store through the ingress (docs/features/storefront-urls/spec.md).
    for path in ("/szukaj/a%2Fb", "/szukaj/a%5Cb"):
        status, _ = raw_get(path, "")
        expect(status == 200, f"the ingress passes the search {path} to the store (status {status})")
    status, headers, _ = through_ingress("/", "admin")
    expect(status == 200 and "noindex" in headers.get("X-Robots-Tag", ""), "the panel answers with X-Robots-Tag noindex")


def check_admin_config():
    status, headers, text = through_ingress("/config.js", "admin")
    expect(status == 200, "/config.js of the panel answers")
    for key, sub in (("VITE_API_URL", "api"), ("VITE_KEYCLOAK_URL", "auth"), ("VITE_ADMIN_URL", "admin")):
        expect(f'"{key}": "http://{sub}.{DOMAIN}"' in text, f"/config.js has {key} of the environment")
    # The store is the bare domain (the link "Sklep" of the topbar).
    expect(f'"VITE_STORE_URL": "http://{DOMAIN}"' in text, "/config.js has VITE_STORE_URL of the environment")
    expect("no-cache" in headers.get("Cache-Control", ""), "/config.js is not cached")
    status, _, text = through_ingress("/auth/callback", "admin")
    expect(status == 200 and "<div id=" in text, "the panel serves index.html for /auth/callback")


ADMIN_SECURITY_HEADERS = {
    "X-Content-Type-Options": "nosniff",
    "Referrer-Policy": "strict-origin-when-cross-origin",
    "X-Frame-Options": "DENY",
    "Permissions-Policy": "camera=(), microphone=(), geolocation=()",
    "Content-Security-Policy": "script-src 'self'; frame-ancestors 'none'; object-src 'none'; base-uri 'self'; form-action 'self'",
    "Cross-Origin-Opener-Policy": "same-origin",
}


def check_admin_security_headers():
    """D10: every location of the nginx of the panel sends the security headers, on 200 and on 404 alike. The ingress of
    the profile ci has no TLS, so no HSTS here (tests of the render)."""
    _, _, index = through_ingress("/", "admin")
    scripts = [path for path in re.findall(r'<script[^>]*\ssrc="([^"]+)"', index) if path.startswith("/assets/")]
    expect(len(scripts) == 1, f"index.html of the panel loads one bundle from /assets/ ({scripts})")
    expect(re.search(r"<script(?![^>]*\ssrc=)", index) is None, "index.html of the panel has no inline script")
    for path, status_expected in (("/", 200), ("/config.js", 200), ("/auth/callback", 200), (scripts[0], 200), ("/assets/missing.js", 404)):
        status, headers, _ = through_ingress(path, "admin")
        expect(status == status_expected, f"the panel answers {path} with {status_expected} (got {status})")
        for key, value in ADMIN_SECURITY_HEADERS.items():
            expect(headers.get(key) == value, f"the panel sends {key}: {value} on {path} (got {headers.get(key)})")
        expect(headers.get("Strict-Transport-Security") is None, f"the profile ci sends no HSTS on {path}")
    status, headers, _ = through_ingress(scripts[0], "admin")
    expect("immutable" in headers.get("Cache-Control", ""), "the bundle keeps its long Cache-Control")


SCRIPT_SRC = re.compile(r'<script[^>]*\ssrc="([^"]+)"')
STYLESHEET_HREF = re.compile(r'<link[^>]*\srel="stylesheet"[^>]*\shref="([^"]+)"')
# The comment that points a script or a stylesheet at its map, at the end of the file (where bundlers write it), possibly
# followed by the debug ID comment of Sentry.
SOURCE_MAPPING_COMMENT = re.compile(
    r"(?://[#@]|/\*[#@])\s*sourceMappingURL=[^\s*]+\s*(?:\*/)?\s*(?://# debugId=[0-9a-fA-F-]+\s*)?$"
)


def script_paths(page):
    """The `src` of every script tag of an HTML page."""
    return SCRIPT_SRC.findall(page)


def is_source_map(status, text):
    """A 200 whose body is a JSON object with `mappings`: the 200 with index.html that the panel answers for an unknown
    path (the fallback of the single page application) is not a map."""
    if status != 200:
        return False
    try:
        document = json.loads(text)
    except ValueError:
        return False
    return isinstance(document, dict) and "mappings" in document


def has_source_mapping_comment(text):
    return SOURCE_MAPPING_COMMENT.search(text[-1000:]) is not None


def check_no_source_maps():
    """D10, threat model path 7: the production stages of the store and the panel hold no source map. The pod cannot read
    the file system of an image, so it asks for the map of every script of the home page and of the panel and looks for the
    comment that would point a browser at one (the maps stay in Sentry, uploaded by the build of the images)."""
    for sub, name in (("", "the store"), ("admin", "the panel")):
        _, _, page = through_ingress("/", sub)
        scripts = script_paths(page)
        expect(len(scripts) > 0, f"the home page of {name} loads scripts ({len(scripts)})")
        for path in scripts:
            parts = urllib.parse.urlsplit(path)
            map_path = parts.path + ".map"
            status, _, body = through_ingress(map_path, sub)
            expect(not is_source_map(status, body), f"{name} serves no source map at {map_path} (status {status})")
            status, _, body = through_ingress(path, sub)
            expect(status == 200, f"{name} serves the script {path}")
            expect(not has_source_mapping_comment(body), f"the script {parts.path} of {name} has no sourceMappingURL comment")


MIB = 1024 * 1024
# More stalled bodies than the PHP threads of the API (twice the CPUs of the node, the default of FrankenPHP).
STALLED_BODIES = 128


def open_stalled_bodies(sub, count):
    """Opens `count` connections to the ingress that send the headers and one byte of a body of 1000 bytes, and nothing more."""
    host, _, port = TRAEFIK.split("//", 1)[1].partition(":")
    head = f"POST /api/v1/orders HTTP/1.1\r\nHost: {sub}.{DOMAIN}\r\nContent-Type: application/json\r\nContent-Length: 1000\r\n\r\n{{"
    connections = []
    try:
        for _ in range(count):
            connections.append(socket.create_connection((host, int(port or 80)), timeout=10))
            connections[-1].sendall(head.encode())
    except BaseException:
        close_all(connections)
        raise
    return connections


def post_oversized(path, sub="", size=2 * MIB):
    """POST of `size` bytes of JSON to the ingress as exactly the path says. Returns the status. A server that answers 413 may
    close the connection before it has read the whole body: the failed write is then no failure, the answer is read anyway."""
    host, _, port = TRAEFIK.split("//", 1)[1].partition(":")
    connection = http.client.HTTPConnection(host, int(port or 80), timeout=60)
    try:
        connection.putrequest("POST", path, skip_host=True, skip_accept_encoding=True)
        connection.putheader("Host", f"{sub}.{DOMAIN}" if sub else DOMAIN)
        connection.putheader("Content-Type", "application/json")
        connection.putheader("Content-Length", str(size))
        connection.endheaders()
        try:
            connection.send(b'{"x":"' + b"a" * (size - 8) + b'"}')
        except OSError:
            pass
        return connection.getresponse().status
    finally:
        connection.close()


def close_all(connections):
    for connection in connections:
        try:
            connection.close()
        except OSError:
            pass


def check_request_body_limits():
    """L8, D10: the ingress refuses a body over 1 MiB on the host api and on /api/ of the store (also by paths that only
    look different), and a slow body is held by the ingress, not by the threads of the API."""
    status = post_oversized("/api/v1/orders", "api")
    expect(status == 413, f"2 MiB to /api/v1/orders through the ingress is a 413 (got {status})")
    status = post_oversized("/api/checkout")
    expect(status == 413, f"2 MiB to /api/checkout of the store through the ingress is a 413 (got {status})")
    # The ingress compares the path after the same normalization as the store does: a path that only looks different is limited.
    for path in ("//api/checkout", "/%61pi/checkout", "/api/../api/checkout"):
        status = post_oversized(path)
        expect(status == 413, f"2 MiB to {path} of the store through the ingress is a 413 (got {status})")
    # The upload path of the API: 2 MiB reach the API (its limit there is 71 MiB), which answers 401 without a token.
    status = post_oversized("/api/v1/admin/product-images", "api")
    expect(status == 401, f"2 MiB to the upload path of the API reach it, unauthenticated (got {status})")
    status = post_oversized("/api/v1/admin/product-images/x", "api")
    expect(status == 413, f"2 MiB to a longer path than the upload path is a 413 (got {status})")
    # The exception is the exact path: the same path in other letter case is limited (Caddy, behind it, refuses it too).
    status = post_oversized("/api/v1/admin/Product-Images", "api")
    expect(status == 413, f"2 MiB to the upload path in other letter case is a 413 (got {status})")

    connections = open_stalled_bodies("api", STALLED_BODIES)
    try:
        started = time.time()
        status, _, _ = through_ingress("/health", "api")
        seconds = time.time() - started
        expect(
            status == 200 and seconds < 5,
            f"/health of the API through the ingress answers at once with {STALLED_BODIES} stalled bodies (got {status} after {seconds:.1f} s)",
        )
    finally:
        close_all(connections)
    # The pages of the store are not buffered: the stalled bodies change nothing for them.
    status, _, _ = through_ingress("/")
    expect(status == 200, f"the home page of the store still answers after the stalled bodies (got {status})")


def check_store_and_api_security_headers():
    """D10 on the production images: the store sends the headers of the panel except script-src, the API nosniff."""
    store = {**ADMIN_SECURITY_HEADERS, "Content-Security-Policy": "frame-ancestors 'none'; object-src 'none'; base-uri 'self'"}
    del store["Cross-Origin-Opener-Policy"]
    status, headers, _ = through_ingress("/")
    expect(status == 200, f"the store answers / (got {status})")
    expect("X-Powered-By" not in headers, "the store sends no X-Powered-By (identity-hardening D9)")
    for key, value in store.items():
        expect(headers.get(key) == value, f"the store sends {key}: {value} (got {headers.get(key)})")
    for path in ("/health", "/does-not-exist"):
        _, headers, _ = through_ingress(path, "api")
        expect(headers.get("X-Content-Type-Options") == "nosniff", f"the API sends X-Content-Type-Options: nosniff on {path}")


def check_realms():
    for realm in ("shop", "backoffice"):
        status, _, text = through_ingress(f"/realms/{realm}/.well-known/openid-configuration", "auth")
        expect(status == 200, f"discovery of the realm {realm} answers")
        expect(json.loads(text)["issuer"] == f"http://auth.{DOMAIN}/realms/{realm}", f"the issuer of {realm} is the public address")
    for path in ("/realms/master/.well-known/openid-configuration", "/admin/master/console/", "/", "/admin/realms"):
        status, _, _ = through_ingress(path, "auth")
        expect(status == 404, f"auth.{DOMAIN}{path} is not exposed (got {status})")
    check_auth_bypasses()


AUTH_BYPASSES = (
    "/realms/shop/../master/.well-known/openid-configuration",
    "/realms/shop/%2e%2e/master/.well-known/openid-configuration",
    "/realms/shop/%2E%2E/master/.well-known/openid-configuration",
    "/realms/shop/..%2fmaster/.well-known/openid-configuration",
    "/realms/shop/..%2Fmaster/.well-known/openid-configuration",
    "/realms/shop/%2e%2e%2fmaster/.well-known/openid-configuration",
    "/realms/shop/..;/master/.well-known/openid-configuration",
    "/realms/shop/%252e%252e/master/.well-known/openid-configuration",
    "/realms/shop/..%5cmaster/.well-known/openid-configuration",
    "/realms/shop/./../master/.well-known/openid-configuration",
    "//realms/master/.well-known/openid-configuration",
    "/realms/backoffice/../../admin/master/console/",
    "/realms/backoffice/%2e%2e/%2e%2e/admin/master/console/",
    "/resources/../admin/master/console/",
    "/resources/%2e%2e/admin/master/console/",
    "/resources/..;/admin/master/console/",
)


def check_auth_bypasses():
    for path in AUTH_BYPASSES:
        status, text = raw_get(path, "auth")
        leaked = status == 200 or '"issuer"' in text or "Keycloak Administration" in text
        expect(status in (400, 404) and not leaked, f"auth.{DOMAIN}{path} does not reach the realm master or the console (got {status})")


def main():
    check_api_and_store()
    check_admin_config()
    check_admin_security_headers()
    check_store_and_api_security_headers()
    check_no_source_maps()
    check_request_body_limits()
    check_realms()


if __name__ == "__main__":
    main()
