// The API (public and panel) and the panel session of the scenarios that call the API of the panel (writes.js, shop.js, panel.js).
// The session is the one of the test account of the panel logged in by e2e/support/kc_login.py (public client `admin` of the realm
// backoffice): PANEL_TOKEN names the file of `kc_login.py staff --json`, read once in the init context. Keycloak rotates refresh tokens
// and ends the session when one is used twice (docs/features/identity-hardening/spec.md, D3), so no two holders share one: every
// PanelSession (the setup, each virtual user) gets its own code with the cookies of the single sign-on session of the file, as a new tab
// of the panel does, and then renews its access token with its own refresh token, in the background before it expires. No account or
// client of its own (load/README.md, "Token").
import crypto from 'k6/crypto';
import encoding from 'k6/encoding';
import { sleep } from 'k6';
import http from 'k6/http';
import { Counter } from 'k6/metrics';
import { text } from './env.js';
import { RENEW_BEFORE_MS, tokenAction } from './write-state.js';

const trimmed = (url) => url.replace(/\/+$/, '');

// Where k6 reaches the API itself (not Varnish: in compose http://api, in the cluster the host `api` of the ingress) and
// Keycloak (http://keycloak:8080; the host `auth`); the Host headers when the address is not the domain of the service.
export const apiUrl = trimmed(text('API_URL'));
const apiHost = text('API_HOST', '');
const keycloakUrl = trimmed(text('KEYCLOAK_URL'));
const keycloakHost = text('KEYCLOAK_HOST', '');
const TOKEN_PATH = '/realms/backoffice/protocol/openid-connect/token';
const AUTH_PATH = '/realms/backoffice/protocol/openid-connect/auth';
// After a failed renewal in the background, the next one starts no sooner than this.
const BACKGROUND_RETRY_MS = 5 * 1000;
// Successful renewals of the access token during the run: kind background (while the token was valid) or blocking (a request
// waited for it). The first token of the run is not counted.
const renewals = new Counter('token_renewals');
// The file of the session; only a script that opens a session needs it (shop.js without writes runs without one).
const tokenFile = __ENV.PANEL_TOKEN ? __ENV.PANEL_TOKEN : null;
const tokenText = tokenFile === null ? null : open(tokenFile);

function headersFor(host, extra) {
  return host === '' ? { ...extra } : { Host: host, ...extra };
}

function refusal(res) {
  let body = {};
  try {
    body = res.json() || {};
  } catch (e) {
    body = {};
  }
  return [body.error, body.error_description].filter(Boolean).join(': ') || (typeof res.body === 'string' ? res.body.slice(0, 200) : '');
}

// The answer of the token endpoint, or the error that explains what to do.
function tokensOf(res) {
  if (res.status === 0) {
    throw new Error(`Keycloak does not answer at ${keycloakUrl} (${res.error}); is KEYCLOAK_URL right?`);
  }
  if (res.status === 400 || res.status === 401) {
    throw new Error(
      `Keycloak refused the refresh token (${res.status} ${refusal(res)}): the session of PANEL_TOKEN expired (15 min without use, 8 h at most), was logged out or its account was disabled; log in again with e2e/support/kc_login.py (load/README.md, "Token")`,
    );
  }
  if (res.status !== 200) {
    throw new Error(`Keycloak answered ${res.status} to the refresh of the token (${refusal(res)})`);
  }
  const body = res.json();
  if (!body.access_token) {
    throw new Error('Keycloak gave no access token for the refresh token');
  }
  return { access: body.access_token, refresh: body.refresh_token || null, expiresAt: Date.now() + Number(body.expires_in || 60) * 1000 };
}

// A code of the single sign-on session of the file (prompt=none, PKCE S256) exchanged for tokens of this holder alone.
function ownTokens(session) {
  const verifier = encoding.b64encode(crypto.randomBytes(32), 'rawurl');
  const query = [
    ['client_id', 'admin'],
    ['response_type', 'code'],
    ['scope', 'openid'],
    ['prompt', 'none'],
    ['redirect_uri', session.redirectUri],
    ['state', encoding.b64encode(crypto.randomBytes(12), 'rawurl')],
    ['code_challenge', crypto.sha256(verifier, 'base64rawurl')],
    ['code_challenge_method', 'S256'],
  ]
    .map(([name, value]) => `${name}=${encodeURIComponent(value)}`)
    .join('&');
  const res = http.get(`${keycloakUrl}${AUTH_PATH}?${query}`, {
    headers: headersFor(keycloakHost, { Cookie: session.ssoCookie }),
    redirects: 0,
    tags: { name: 'token_login' },
    timeout: '30s',
  });
  if (res.status === 0) {
    throw new Error(`Keycloak does not answer at ${keycloakUrl} (${res.error}); is KEYCLOAK_URL right?`);
  }
  const location = res.headers.Location || '';
  const code = (location.match(/[?&]code=([^&#]+)/) || [])[1];
  if (res.status !== 302 || !location.startsWith(session.redirectUri) || code === undefined) {
    throw new Error(
      `Keycloak gave no code for the session of PANEL_TOKEN (${res.status}${/[?&]error=login_required/.test(location) ? ', login_required' : ''}): the session expired (15 min without use, 8 h at most) or was logged out; log in again with e2e/support/kc_login.py (load/README.md, "Token")`,
    );
  }
  const exchange = () =>
    http.post(
      `${keycloakUrl}${TOKEN_PATH}`,
      { grant_type: 'authorization_code', client_id: 'admin', code: decodeURIComponent(code), redirect_uri: session.redirectUri, code_verifier: verifier },
      { headers: headersFor(keycloakHost, {}), tags: { name: 'token_login' }, timeout: '30s' },
    );
  // Through the ingress the token endpoint has a limit per address (30 a minute, a burst of 20: identity-hardening D1), which
  // the holders of a run starting together exceed: a refused exchange waits and is tried again while the code is valid (60 s).
  let exchanged = exchange();
  for (let attempt = 1; exchanged.status === 429 && attempt <= 12; attempt++) {
    sleep(Number(exchanged.headers['Retry-After']) || 4);
    exchanged = exchange();
  }
  return tokensOf(exchanged);
}

function refreshRequest(refreshToken) {
  return [
    `${keycloakUrl}${TOKEN_PATH}`,
    { grant_type: 'refresh_token', client_id: 'admin', refresh_token: refreshToken },
    { headers: headersFor(keycloakHost, {}), tags: { name: 'token_refresh' }, timeout: '30s' },
  ];
}

// The session of the panel: its own tokens (ownTokens), the access token renewed with the newest refresh token. Never logged.
export class PanelSession {
  constructor() {
    if (tokenText === null) {
      throw new Error('PANEL_TOKEN is required: the file of `e2e/support/kc_login.py staff --json` (load/README.md, "Token")');
    }
    let session = null;
    try {
      session = JSON.parse(tokenText);
    } catch (e) {
      session = null;
    }
    if (session === null || typeof session.sso_cookie !== 'string' || session.sso_cookie === '' || typeof session.redirect_uri !== 'string') {
      throw new Error(`${tokenFile} is not the output of \`kc_login.py staff --json\`: it has no sso_cookie or redirect_uri (log in again)`);
    }
    this.ssoCookie = session.sso_cookie;
    this.redirectUri = session.redirect_uri;
    this.refreshToken = null;
    this.tokens = null;
    this.renewing = null;
    this.retryAt = 0;
    this.failedInRow = 0;
  }

  keep(tokens) {
    this.tokens = tokens;
    if (tokens.refresh) {
      this.refreshToken = tokens.refresh;
    }
  }

  // The Authorization header for a synchronous request (the setup, the requests of panel.js): renewed, waiting, in the last
  // RENEW_BEFORE_MS of the token; a renewal of a token that existed is counted as blocking.
  authorizationSync() {
    if (this.tokens === null || this.tokens.expiresAt - Date.now() < RENEW_BEFORE_MS) {
      const first = this.tokens === null;
      if (first) {
        this.keep(ownTokens(this));
      } else {
        const [url, form, params] = refreshRequest(this.refreshToken);
        this.keep(tokensOf(http.post(url, form, params)));
      }
      if (!first) {
        renewals.add(1, { kind: 'blocking' });
      }
    }
    return `Bearer ${this.tokens.access}`;
  }

  // One renewal at a time, shared by every request that waits for it; kind (background or blocking) is counted when it succeeds,
  // a renewal without a token before it is not.
  renew(kind) {
    if (this.renewing === null && this.tokens === null) {
      // The first tokens of this holder: synchronous, as in authorizationSync (not counted).
      this.keep(ownTokens(this));
      return Promise.resolve();
    }
    if (this.renewing === null) {
      const first = this.tokens === null;
      const [url, form, params] = refreshRequest(this.refreshToken);
      this.renewing = http
        .asyncRequest('POST', url, form, params)
        .then((res) => this.keep(tokensOf(res)))
        .then(
          () => {
            this.renewing = null;
            this.failedInRow = 0;
            if (!first) {
              renewals.add(1, { kind });
            }
          },
          (error) => {
            this.renewing = null;
            throw error;
          },
        );
    }
    return this.renewing;
  }

  // The Authorization header for a request of the run (lib/write-state.js, tokenAction): a token valid for longer than
  // VALID_MARGIN_MS is used at once, and in the last RENEW_BEFORE_MS it is renewed in the background, so no write waits for
  // Keycloak while the token is valid. A failed renewal in the background is tried again after BACKGROUND_RETRY_MS; once the token
  // is about to expire, the request waits for the renewal and its error is thrown.
  async authorization() {
    const now = Date.now();
    const action = tokenAction(this.tokens === null ? null : this.tokens.expiresAt, now);
    if (action === 'wait') {
      await this.renew('blocking');
    } else if (action === 'use_and_renew' && this.renewing === null && now >= this.retryAt) {
      this.renew('background').catch((error) => {
        this.retryAt = Date.now() + BACKGROUND_RETRY_MS;
        // The first failure of a series says why (the messages of tokensOf carry no token).
        if (this.failedInRow === 0) {
          console.warn(`the renewal of the access token in the background failed, tried again every ${BACKGROUND_RETRY_MS / 1000} s while the token is valid: ${error.message}`);
        }
        this.failedInRow += 1;
      });
    }
    return `Bearer ${this.tokens.access}`;
  }
}

export function apiParams(name, extra, timeoutSeconds) {
  return { headers: headersFor(apiHost, extra || {}), tags: { name }, timeout: `${timeoutSeconds || 60}s` };
}

function failure(method, path, res) {
  if (res.status === 0) {
    return new Error(`the API does not answer at ${apiUrl} (${method} ${path}: ${res.error}); is API_URL right and the stack running?`);
  }
  if (res.status === 401) {
    return new Error(`the API refused the access token (${method} ${path}: 401)`);
  }
  if (res.status === 403) {
    return new Error(`the staff member of the token may not do this (${method} ${path}: 403); the writes need an administrator`);
  }
  return new Error(`${method} ${path} answered ${res.status}`);
}

// A GET of setup, public or (with a session) of the panel: the JSON, null for a 404 when allowed, else an error.
export function getJson(path, session, allowMissing) {
  const extra = session ? { Authorization: session.authorizationSync() } : {};
  const res = http.get(`${apiUrl}${path}`, apiParams('setup', extra));
  if (res.status === 404 && allowMissing) {
    return null;
  }
  if (res.status !== 200) {
    throw failure('GET', path, res);
  }
  return res.json();
}
