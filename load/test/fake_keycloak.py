#!/usr/bin/env python3
"""A Keycloak of the login of load/panel_token.py for load/test/panel.sh: the realm backoffice, the client admin, the login form,
the one-time code and the token endpoint, served on 127.0.0.1 like the Keycloak of the cluster behind its public address.

  fake_keycloak.py <public origin> <admin url> <user> <password> <code> <refresh token> [<origin of the form actions>]

Prints the port on the first line of the standard output and serves until it is killed; every request it gets is a line on the
standard error. The origin of the form actions, the public origin by default, is another one to test a client that must not
follow a form to another host. Every form action and the issuer are of
the public origin (KC_HOSTNAME), so a client that does not send the requests of the public origin to this address does not log in;
a request whose Host header is not the host of the public origin, or without X-Forwarded-Proto of its scheme, gets 421. The
cookie of the login is Secure, as the one of Keycloak, and is required by the steps after the first page.
"""
import base64
import hashlib
import json
import sys
import urllib.parse
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer

public, admin_url, user, password, code, refresh = sys.argv[1:7]
action_origin = sys.argv[7] if len(sys.argv) > 7 else public
origin = urllib.parse.urlparse(public)
realm = "/realms/backoffice"
state = {"challenge": None, "redirect": None}


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        sys.stderr.write(f"{self.requestline}\n")
        sys.stderr.flush()

    def reply(self, status, body="", headers=None):
        data = body.encode()
        self.send_response(status)
        for name, value in (headers or {}).items():
            self.send_header(name, value)
        self.send_header("Content-Length", str(len(data)))
        self.end_headers()
        self.wfile.write(data)

    def proxied(self):
        if self.headers.get("Host") != origin.netloc or self.headers.get("X-Forwarded-Proto") != origin.scheme:
            self.reply(421, "not the public host")
            return False
        return True

    def form(self, step, otp=False):
        field = '<input name="otp">' if otp else '<input name="username"><input name="password">'
        return f'<form id="kc-form-login" action="{action_origin}{realm}/login-actions/authenticate?step={step}&amp;x=1" method="post">{field}</form>'

    def do_GET(self):
        if not self.proxied():
            return
        url = urllib.parse.urlparse(self.path)
        if url.path != f"{realm}/protocol/openid-connect/auth":
            self.reply(404)
            return
        query = urllib.parse.parse_qs(url.query)
        state["challenge"] = query["code_challenge"][0]
        state["redirect"] = query["redirect_uri"][0]
        self.reply(200, self.form("password"), {"Set-Cookie": "AUTH_SESSION_ID=s1; Path=/realms/backoffice/; Secure; HttpOnly"})

    def do_POST(self):
        if not self.proxied():
            return
        url = urllib.parse.urlparse(self.path)
        fields = {k: v[0] for k, v in urllib.parse.parse_qs(self.rfile.read(int(self.headers.get("Content-Length", 0))).decode()).items()}
        if url.path == f"{realm}/protocol/openid-connect/token":
            verifier = fields.get("code_verifier", "")
            challenge = base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).rstrip(b"=").decode()
            if fields.get("code") != "the-code" or challenge != state["challenge"] or fields.get("redirect_uri") != state["redirect"]:
                self.reply(400, '{"error":"invalid_grant"}')
                return
            self.reply(200, json.dumps({"access_token": "the-access-token", "refresh_token": refresh, "expires_in": 300}))
            return
        if url.path != f"{realm}/login-actions/authenticate" or "AUTH_SESSION_ID=s1" not in (self.headers.get("Cookie") or ""):
            self.reply(400, "no session")
            return
        step = urllib.parse.parse_qs(url.query).get("step", [""])[0]
        if step == "password":
            if fields.get("username") == user and fields.get("password") == password:
                self.reply(200, self.form("otp", otp=True))
            else:
                self.reply(200, self.form("password"))
            return
        if step == "otp" and fields.get("otp") == code:
            self.reply(302, "", {"Location": f"{state['redirect']}?state=s&code=the-code"})
            return
        self.reply(200, self.form("otp", otp=True))


server = ThreadingHTTPServer(("127.0.0.1", 0), Handler)
print(server.server_port, flush=True)
server.serve_forever()
