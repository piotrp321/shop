import {
  allowInsecureRequests,
  authorizationCodeGrant,
  buildAuthorizationUrl,
  buildEndSessionUrl,
  calculatePKCECodeChallenge,
  Configuration,
  customFetch,
  type CustomFetch,
  discovery,
  enableNonRepudiationChecks,
  randomNonce,
  randomPKCECodeVerifier,
  randomState,
  refreshTokenGrant,
  tokenRevocation,
  ResponseBodyError,
  type TokenEndpointResponse,
} from "openid-client";
import { type AuthConfig, CLIENT_ID, REALM } from "./config";
import { RefreshRejectedError, type TokenSet } from "./refresh";

export type LoginChecks = { state: string; nonce: string; codeVerifier: string };

export interface OidcClient {
  /** New random state, nonce and PKCE verifier, and the Keycloak URL (public) to send the browser to. */
  startLogin(): Promise<LoginChecks & { url: URL }>;
  /** Checks the callback and the id_token, then exchanges the code for tokens (internal token endpoint). */
  exchangeCode(callbackQuery: URLSearchParams, checks: LoginChecks): Promise<{ sub: string; tokens: TokenSet }>;
  /** Throws {@link RefreshRejectedError} when Keycloak refuses the refresh token. */
  refresh(refreshToken: string): Promise<TokenSet>;
  /** Revokes the refresh token at Keycloak's internal revocation endpoint, which ends its session of the client. */
  revoke(refreshToken: string): Promise<void>;
  /** RP-initiated logout at Keycloak's (public) end_session endpoint. */
  endSessionUrl(idToken: string): URL;
}

// Seconds, per request. A refresh under the 5 s lock is the token request plus, after a restart, one JWKS
// request for the id_token signature; discovery happens before the lock is taken.
const HTTP_TIMEOUT_SECONDS = 2;

/**
 * The customer's name and e-mail from the claims of the id_token openid-client has just validated (the same claims
 * the API reads from the access token for `GET /api/v1/me`; without a name the e-mail stands for it, as there).
 */
function profileOf(claims: Record<string, unknown> | undefined): TokenSet["profile"] {
  const email = claims?.email;
  if (typeof email !== "string" || email === "") {
    return undefined;
  }
  const name = claims?.name;
  return { name: typeof name === "string" && name !== "" ? name : email, email };
}

function toTokenSet(response: TokenEndpointResponse & { claims(): Record<string, unknown> | undefined }): TokenSet {
  if (!response.refresh_token || typeof response.expires_in !== "number") {
    throw new Error("The token response has no refresh token or no expiry.");
  }
  const refreshExpiresIn = response.refresh_expires_in;
  return {
    accessToken: response.access_token,
    refreshToken: response.refresh_token,
    idToken: response.id_token,
    expiresIn: response.expires_in,
    refreshExpiresIn: typeof refreshExpiresIn === "number" && refreshExpiresIn > 0 ? refreshExpiresIn : undefined,
    profile: profileOf(response.claims()),
  };
}

/**
 * The configuration with the internal revocation endpoint: Keycloak names the public one in the discovery even over the
 * internal URL (only the token, JWKS, introspection and userinfo endpoints follow the request), and the store server
 * does not reach Keycloak at its public address in every deployment.
 */
function withInternalRevocation(configuration: Configuration, config: AuthConfig): Configuration {
  const revocation = new Configuration(
    {
      issuer: configuration.serverMetadata().issuer,
      revocation_endpoint: `${config.keycloakInternalUrl}/realms/${REALM}/protocol/openid-connect/revoke`,
    },
    CLIENT_ID,
    config.clientSecret,
  );
  revocation.timeout = configuration.timeout;
  const fetcher = configuration[customFetch];
  if (fetcher) {
    revocation[customFetch] = fetcher;
  }
  if (new URL(config.keycloakInternalUrl).protocol === "http:") {
    allowInsecureRequests(revocation);
  }
  return revocation;
}

export function createOidcClient(configuration: Configuration, config: AuthConfig): OidcClient {
  const redirectUri = `${config.storeUrl}/auth/callback`;
  const revocation = withInternalRevocation(configuration, config);

  return {
    async startLogin() {
      const state = randomState();
      const nonce = randomNonce();
      const codeVerifier = randomPKCECodeVerifier();
      const url = buildAuthorizationUrl(configuration, {
        redirect_uri: redirectUri,
        scope: "openid",
        code_challenge: await calculatePKCECodeChallenge(codeVerifier),
        code_challenge_method: "S256",
        state,
        nonce,
      });
      return { url, state, nonce, codeVerifier };
    },

    async exchangeCode(callbackQuery, checks) {
      // Built from STORE_URL, never from the request's Host header: openid-client derives redirect_uri from it.
      const currentUrl = new URL(redirectUri);
      currentUrl.search = callbackQuery.toString();
      const response = await authorizationCodeGrant(configuration, currentUrl, {
        expectedState: checks.state,
        expectedNonce: checks.nonce,
        pkceCodeVerifier: checks.codeVerifier,
        idTokenExpected: true,
      });
      const sub = response.claims()?.sub;
      if (!sub) {
        throw new Error("The token response has no id_token subject.");
      }
      return { sub, tokens: toTokenSet(response) };
    },

    async refresh(refreshToken) {
      try {
        return toTokenSet(await refreshTokenGrant(configuration, refreshToken));
      } catch (error) {
        if (error instanceof ResponseBodyError && error.error === "invalid_grant") {
          throw new RefreshRejectedError();
        }
        throw error;
      }
    },

    async revoke(refreshToken) {
      await tokenRevocation(revocation, refreshToken, { token_type_hint: "refresh_token" });
    },

    endSessionUrl(idToken) {
      return buildEndSessionUrl(configuration, {
        id_token_hint: idToken,
        post_logout_redirect_uri: `${config.storeUrl}/`,
      });
    },
  };
}

/**
 * Discovers the `shop` realm over the internal URL. Keycloak answers there with the public issuer and public
 * browser endpoints, but internal token and JWKS endpoints. The issuer is therefore checked against the public
 * URL here instead of against the discovery URL. id_token signatures are verified with the realm's keys.
 */
export async function discoverOidc(config: AuthConfig, options: { fetch?: CustomFetch } = {}): Promise<Configuration> {
  const discoveryUrl = new URL(`${config.keycloakInternalUrl}/realms/${REALM}/.well-known/openid-configuration`);
  const execute = [enableNonRepudiationChecks];
  // Local development runs Keycloak over plain HTTP; with HTTPS URLs openid-client refuses HTTP altogether.
  if ([config.keycloakInternalUrl, config.keycloakPublicUrl].some((url) => new URL(url).protocol === "http:")) {
    execute.push(allowInsecureRequests);
  }
  const configuration = await discovery(discoveryUrl, CLIENT_ID, config.clientSecret, undefined, {
    execute,
    timeout: HTTP_TIMEOUT_SECONDS,
    ...(options.fetch ? { [customFetch]: options.fetch } : {}),
  });

  const expectedIssuer = `${config.keycloakPublicUrl}/realms/${REALM}`;
  if (configuration.serverMetadata().issuer !== expectedIssuer) {
    throw new Error(`Keycloak reports the issuer ${configuration.serverMetadata().issuer}, expected ${expectedIssuer}.`);
  }
  return configuration;
}
