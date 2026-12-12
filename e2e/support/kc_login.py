#!/usr/bin/env python3
"""Logs a staff member or a demo customer in the way a browser does (Python standard library only): the one login of the tools.

staff:    authorization code + PKCE S256 with the public client `admin` of the realm `backoffice`: the password, and the TOTP
          code of the demo secret only when Keycloak asks for one (the test accounts `test-*` have the role totp-exempt and
          never get the OTP step). Prints the access token for `Authorization: Bearer` on /api/v1/admin, or with --json the
          session: access and refresh token, their lifetimes and the token endpoint (`refresh()` renews it). The password is
          the one of the local realm file unless STAFF_PASSWORD is set (the cluster: the Secret key PANEL_TEST_PASSWORD).
          --keycloak-via sends every request for the Keycloak address to another one with the Host header of the first: a
          pod of the cluster reaches http://keycloak:8080, while the pages of Keycloak point at its public address.
customer: logs in through the store (`/auth/login` -> Keycloak realm `shop` -> `/auth/callback`, which also merges
          the guest cart of `store_cart`); loads and saves a Netscape cookie jar shared with `curl -b/-c`.

Used by: load/panel.sh and load/panel_mix.py, load/writes.sh, the stage shop of infra/k8s/scripts/measure.sh (in a Job),
make -C infra/k8s staff-token (a session of the server for writes.sh and the profiling), and by hand for requests to the API.
Use `localhost` (not 127.0.0.1) for Keycloak, the panel and the store of the stack: Keycloak's hostname is `localhost`, and
its login form posts to that host with cookies set for it; a mismatch makes Keycloak answer 400.
Each login with TOTP uses one code; a code already used in the current 30 s window is rejected once, then the login
waits for the next window. A wrong password is never retried (the rate limit per address of the logins, identity-hardening D1). The password and
the tokens are never written to the standard error.
"""

from __future__ import annotations

import argparse
import base64
import hashlib
import hmac
import html
import json
import http.cookiejar
import os
import re
import secrets
import sys
import time
import urllib.error
import urllib.parse
import urllib.request
from dataclasses import dataclass, field
from html.parser import HTMLParser

# Accounts of the imported realms; the same values as e2e/support/accounts.ts (checked by the tests). The demo accounts have
# TOTP (the raw demo secret), the test accounts are exempt from it; in the cluster only the test accounts exist.
STAFF = {
    "admin": ("admin", "Pracownik-Demo-1", "demo-totp-admin-0001"),
    "support": ("support", "Pracownik-Demo-1", "demo-totp-support-01"),
    "warehouse": ("warehouse", "Pracownik-Demo-1", "demo-totp-warehouse1"),
    "marketing": ("marketing", "Pracownik-Demo-1", "demo-totp-marketing1"),
    "test-admin": ("test-admin", "Konto-Testowe-1", None),
    "test-support": ("test-support", "Konto-Testowe-1", None),
    "test-warehouse": ("test-warehouse", "Konto-Testowe-1", None),
    "test-marketing": ("test-marketing", "Konto-Testowe-1", None),
}
CUSTOMERS = {
    "jan": ("jan.kowalski@example.com", "Klient-Demo-1"),
    "anna": ("anna.nowak@example.com", "Klient-Demo-1"),
}

OTP_PERIOD = 30
# A code this close to the end of its window may expire before Keycloak checks it.
OTP_MIN_REMAINING = 3


class LoginError(Exception):
    pass


def totp(raw_secret: str, now: float) -> str:
    """TOTP (SHA1, 6 digits, 30 s) of a raw UTF-8 secret, as e2e/support/totp.ts computes it."""
    counter = int(now // OTP_PERIOD).to_bytes(8, "big")
    digest = hmac.new(raw_secret.encode("utf-8"), counter, hashlib.sha1).digest()
    offset = digest[-1] & 0x0F
    code = (int.from_bytes(digest[offset : offset + 4], "big") & 0x7FFFFFFF) % 1_000_000
    return f"{code:06d}"


def fresh_totp(raw_secret: str) -> str:
    remaining = OTP_PERIOD - time.time() % OTP_PERIOD
    if remaining < OTP_MIN_REMAINING:
        time.sleep(remaining + 0.1)
    return totp(raw_secret, time.time())


def pkce_pair() -> tuple[str, str]:
    verifier = secrets.token_urlsafe(48)
    challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).rstrip(b"=").decode()
    return verifier, challenge


def origin(url: str) -> str:
    parsed = urllib.parse.urlparse(url)
    return f"{parsed.scheme}://{parsed.netloc}"


@dataclass
class Form:
    action: str
    fields: dict = field(default_factory=dict)


class _FormParser(HTMLParser):
    def __init__(self):
        super().__init__()
        self.forms: list[Form] = []
        self._current: Form | None = None

    def handle_starttag(self, tag, attrs):
        attributes = dict(attrs)
        if tag == "form":
            # HTMLParser already unescapes attribute values (&amp; -> &).
            self._current = Form(action=attributes.get("action") or "")
            self.forms.append(self._current)
        elif tag == "input" and self._current is not None:
            name = attributes.get("name")
            if name and (attributes.get("type") or "text").lower() not in ("submit", "button", "checkbox"):
                self._current.fields[name] = attributes.get("value") or ""

    def handle_endtag(self, tag):
        if tag == "form":
            self._current = None


def find_form(page: str, required_field: str) -> Form | None:
    """The first form of the page that has an input named `required_field`."""
    parser = _FormParser()
    parser.feed(page)
    return next((form for form in parser.forms if required_field in form.fields), None)


def otp_rejected(page: str) -> bool:
    return 'id="input-error-otp"' in page


class CurlCookieJar(http.cookiejar.CookieJar):
    """A Netscape cookie file in the dialect of `curl -b/-c`: `#HttpOnly_` prefix, host `localhost` (the standard
    library keeps it as `localhost.local`) and expiry 0 for session cookies (curl drops a line with an empty one)."""

    HTTPONLY = "#HttpOnly_"

    def __init__(self, filename: str):
        super().__init__()
        self.filename = filename

    def load(self) -> None:
        if not os.path.exists(self.filename):
            return
        with open(self.filename, encoding="utf-8") as jar_file:
            for line in jar_file.read().splitlines():
                http_only = line.startswith(self.HTTPONLY)
                if http_only:
                    line = line[len(self.HTTPONLY):]
                parts = line.split("\t")
                if line.startswith("#") or len(parts) != 7:
                    continue
                domain, _, path, secure, expires, name, value = parts
                if "." not in domain:
                    domain += ".local"
                session = expires in ("", "0")
                self.set_cookie(http.cookiejar.Cookie(
                    0, name, value, None, False, domain, domain.startswith("."), domain.startswith("."), path, True,
                    secure == "TRUE", None if session else int(expires), session, None, None,
                    {"HttpOnly": None} if http_only else {},
                ))

    def save(self) -> None:
        lines = ["# Netscape HTTP Cookie File", ""]
        for cookie in self:
            domain = cookie.domain[: -len(".local")] if cookie.domain.endswith(".local") else cookie.domain
            prefix = self.HTTPONLY if cookie.has_nonstandard_attr("HttpOnly") else ""
            lines.append("\t".join([
                prefix + domain, "TRUE" if domain.startswith(".") else "FALSE", cookie.path,
                "TRUE" if cookie.secure else "FALSE", str(cookie.expires or 0), cookie.name, cookie.value or "",
            ]))
        with open(self.filename, "w", encoding="utf-8") as jar_file:
            jar_file.write("\n".join(lines) + "\n")


class _NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *args, **kwargs):
        return None


class _LocalhostIsSecure(http.cookiejar.DefaultCookiePolicy):
    """Sends `Secure` cookies to http://localhost like browsers and curl do (Keycloak marks its session cookies
    `Secure`; without them the login form POST is answered 400 `cookie_not_found`), and to the --keycloak-via host, which
    stands for the public https address of Keycloak."""

    def __init__(self, secure_hosts=()):
        super().__init__()
        self.secure_hosts = {"localhost", "127.0.0.1", *secure_hosts}

    def return_ok_secure(self, cookie, request):
        host = urllib.parse.urlparse(request.get_full_url()).hostname
        return host in self.secure_hosts or super().return_ok_secure(cookie, request)


class Browser:
    """Cookie-keeping HTTP client that follows redirects by hand and stops at a given URL prefix. With `via`, a request
    for the origin `public` goes to the origin `via` with the Host header of `public` (the cookies are kept for `via`)."""

    def __init__(self, jar: http.cookiejar.CookieJar, public: str | None = None, via: str | None = None):
        self.public = origin(public) if public and via else None
        self.via = origin(via) if public and via else None
        jar.set_policy(_LocalhostIsSecure([urllib.parse.urlparse(self.via).hostname] if self.via else []))
        self.jar = jar
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(jar), _NoRedirect)

    def _target(self, url: str) -> tuple[str, dict]:
        if self.public and origin(url) == self.public:
            return self.via + url[len(self.public):], {"Host": urllib.parse.urlparse(self.public).netloc}
        return url, {}

    def request(self, url: str, data: dict | None = None, stop_at: str | None = None) -> tuple[str, str]:
        """Returns (final URL, body); follows up to 10 redirects, but not into a URL starting with `stop_at`."""
        body = urllib.parse.urlencode(data).encode() if data is not None else None
        for _ in range(10):
            target, headers = self._target(url)
            request = urllib.request.Request(target, data=body, headers=headers)
            if body is not None:
                request.add_header("Content-Type", "application/x-www-form-urlencoded")
            try:
                with self.opener.open(request, timeout=20) as response:
                    return url, response.read().decode("utf-8", "replace")
            except urllib.error.HTTPError as error:
                if error.code not in (301, 302, 303, 307, 308):
                    text = error.read().decode("utf-8", "replace")[:300]
                    raise LoginError(f"HTTP {error.code} from {url.split('?')[0]}: {text}") from None
                url = urllib.parse.urljoin(url, error.headers["Location"])
                body = None
                if stop_at and url.startswith(stop_at):
                    return url, ""
            except urllib.error.URLError as error:
                raise LoginError(f"cannot reach {url.split('?')[0]}: {error.reason}") from None
        raise LoginError("too many redirects")


def keycloak_login(browser: Browser, url: str, page: str, username: str, password: str,
                   totp_secret: str | None, stop_at: str | None) -> tuple[str, str]:
    """Submits the Keycloak login form (and the OTP form when asked); returns where Keycloak sent the browser."""
    form = find_form(page, "username")
    if form is None:
        raise LoginError(f"no Keycloak login form at {url.split('?')[0]}")
    form.fields.update(username=username, password=password)
    url, page = browser.request(form.action, form.fields, stop_at)
    if find_form(page, "username") is not None:
        raise LoginError("Keycloak rejected the username or password (not retried: brute force protection)")
    for attempt in range(2):
        otp_form = find_form(page, "otp")
        if otp_form is None:
            return url, page
        if totp_secret is None:
            raise LoginError("Keycloak asks for a TOTP code, but the account has no TOTP secret")
        if attempt == 1:
            # The rejected code was already used in this window; the next code differs only in the next window.
            time.sleep(OTP_PERIOD - time.time() % OTP_PERIOD + 0.2)
        otp_form.fields["otp"] = fresh_totp(totp_secret)
        url, page = browser.request(otp_form.action, otp_form.fields, stop_at)
        if not otp_rejected(page):
            return url, page
    raise LoginError("Keycloak rejected the TOTP code twice")


def staff_session(keycloak: str, admin: str, account: str, password: str | None = None,
                  keycloak_via: str | None = None) -> dict:
    """Logs `account` in; returns the token response with `token_url` (the token endpoint at the address `keycloak`)."""
    username, default_password, secret = STAFF[account]
    # The one redirect URI of the client admin (identity-hardening D8), the callback route of the panel.
    redirect_uri = admin.rstrip("/") + "/auth/callback"
    verifier, challenge = pkce_pair()
    realm = keycloak.rstrip("/") + "/realms/backoffice/protocol/openid-connect"
    query = urllib.parse.urlencode({
        "client_id": "admin", "response_type": "code", "scope": "openid", "redirect_uri": redirect_uri,
        "state": secrets.token_urlsafe(16), "nonce": secrets.token_urlsafe(16),
        "code_challenge": challenge, "code_challenge_method": "S256",
    })
    browser = Browser(http.cookiejar.CookieJar(), keycloak, keycloak_via)
    url, page = browser.request(f"{realm}/auth?{query}", stop_at=redirect_uri)
    url, _ = keycloak_login(browser, url, page, username, password or default_password, secret, stop_at=redirect_uri)
    code = urllib.parse.parse_qs(urllib.parse.urlparse(url).query).get("code", [None])[0]
    if not url.startswith(redirect_uri) or code is None:
        raise LoginError(f"Keycloak did not return an authorization code (ended at {url.split('?')[0]})")
    _, answer = browser.request(f"{realm}/token", {
        "grant_type": "authorization_code", "client_id": "admin", "code": code,
        "redirect_uri": redirect_uri, "code_verifier": verifier,
    })
    # The cookies of the single sign-on session of Keycloak: with them a client of the load scripts (load/lib/admin.js) gets
    # its own refresh token without the password. Keycloak rotates refresh tokens and ends the session when one is used
    # twice (identity-hardening D3), so the holders of a session never share one.
    sso_cookie = "; ".join(f"{c.name}={c.value}" for c in browser.jar if c.path.startswith("/realms/backoffice"))
    return {**_tokens(answer), "token_url": f"{realm}/token", "redirect_uri": redirect_uri, "sso_cookie": sso_cookie}


def _tokens(answer: str) -> dict:
    try:
        body = json.loads(answer)
    except ValueError:
        raise LoginError("the token endpoint did not answer JSON") from None
    if not isinstance(body, dict) or not body.get("access_token") or not body.get("refresh_token"):
        raise LoginError("token response without access_token or refresh_token")
    return {key: body[key] for key in ("access_token", "refresh_token", "expires_in", "refresh_expires_in") if key in body}


def refresh(session: dict, keycloak_via: str | None = None) -> dict:
    """The session renewed with its refresh token (the access token lives 5 minutes). A refusal (the session ended: 15 min
    without use, 8 h at most, logged out) is a LoginError that says so."""
    browser = Browser(http.cookiejar.CookieJar(), session["token_url"], keycloak_via)
    try:
        _, answer = browser.request(session["token_url"], {
            "grant_type": "refresh_token", "client_id": "admin", "refresh_token": session["refresh_token"],
        })
    except LoginError as error:
        raise LoginError(f"Keycloak refused to renew the session ({error}): log in again") from None
    return {**session, **_tokens(answer)}


def customer_login(store: str, account: str, cookie_jar: str) -> None:
    email, password = CUSTOMERS[account]
    store = store.rstrip("/")
    jar = CurlCookieJar(cookie_jar)
    jar.load()
    browser = Browser(jar)
    url, page = browser.request(f"{store}/auth/login?returnTo=/", stop_at=f"{store}/?")
    url, page = keycloak_login(browser, url, page, email, password, None, stop_at=None)
    if not url.startswith(store):
        raise LoginError(f"the store login did not return to the store (ended at {url.split('?')[0]})")
    if not any(cookie.name in ("store_session", "__Host-store_session") for cookie in jar):
        raise LoginError("the store did not set its session cookie (see the store logs: /auth/callback)")
    jar.save()


def main(argv: list[str]) -> int:
    parser = argparse.ArgumentParser(description=__doc__.split("\n\n")[0])
    commands = parser.add_subparsers(dest="command", required=True)
    staff = commands.add_parser("staff", help="log a staff member in to the realm backoffice")
    staff.add_argument("--keycloak", required=True, help="the address of Keycloak, e.g. http://localhost:<KEYCLOAK_PORT>")
    staff.add_argument("--admin", required=True, help="the address of the panel (redirect_uri of client admin)")
    staff.add_argument("--account", default="test-admin", choices=sorted(STAFF))
    staff.add_argument("--json", action="store_true", help="print the session (tokens, lifetimes, token endpoint, redirect URI, cookies of the SSO session) as JSON")
    staff.add_argument("--keycloak-via", help="send the requests for --keycloak to this address, e.g. http://keycloak:8080")
    customer = commands.add_parser("customer", help="log in through the store into a curl cookie jar")
    customer.add_argument("--store", required=True, help="http://localhost:<STORE_PORT>")
    customer.add_argument("--cookie-jar", required=True, help="Netscape cookie file, read if present and written")
    customer.add_argument("--account", default="jan", choices=sorted(CUSTOMERS))
    args = parser.parse_args(argv)
    try:
        if args.command == "staff":
            session = staff_session(args.keycloak, args.admin, args.account, os.environ.get("STAFF_PASSWORD") or None,
                                    args.keycloak_via)
            print(json.dumps(session) if args.json else session["access_token"])
        else:
            customer_login(args.store, args.account, args.cookie_jar)
    except LoginError as error:
        print(f"kc_login: {error}", file=sys.stderr)
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
