import { NextRequest } from "next/server";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { SESSION_COOKIE } from "@/auth/cookies";
import { getAuthDeps } from "@/auth/deps";
import { sessionData, signedSessionCookie, testConfig, testDeps } from "@/auth/test-support";
import { CONFIRMATION_COOKIE } from "@/checkout/cookies";
import * as route from "./route";

vi.mock("@/auth/deps", () => ({ getAuthDeps: vi.fn() }));

let setup: ReturnType<typeof testDeps>;

beforeEach(() => {
  setup = testDeps();
  vi.mocked(getAuthDeps).mockResolvedValue(setup.deps);
});

const logoutWithoutDefaultOrigin = (headers: Record<string, string>) =>
  route.POST(new NextRequest("http://0.0.0.0:3000/auth/logout", { method: "POST", headers }));

/** A request from the store's own page (a form POST carries its `Origin`), unless the test sets another one. */
const logout = (headers: Record<string, string> = {}) =>
  logoutWithoutDefaultOrigin({ origin: testConfig.storeUrl, ...headers });

const clearedCookie = (response: Response, name: string) =>
  response.headers.getSetCookie().find((c) => c.startsWith(`${name}=;`) && c.includes("Max-Age=0"));

const clearedSessionCookie = (response: Response) => clearedCookie(response, SESSION_COOKIE);

describe("POST /auth/logout", () => {
  it("answers GET with 405, Allow: POST and no-store, and keeps the session", async () => {
    const id = await setup.deps.sessions.create(sessionData());
    const response = await route.GET();

    expect(response.status).toBe(405);
    expect(response.headers.get("allow")).toBe("POST");
    expect(response.headers.get("cache-control")).toBe("private, no-store");
    expect(setup.sessions.has(id)).toBe(true);
  });

  it("only handles GET (405) and POST", () => {
    expect(Object.keys(route).sort()).toEqual(["GET", "POST"]);
  });

  it("deletes the session and the cookie and ends the Keycloak session with id_token_hint", async () => {
    const id = await setup.deps.sessions.create(sessionData({ idToken: "id-token-7" }));
    const response = await logout({ cookie: signedSessionCookie(id), origin: testConfig.storeUrl });
    const location = new URL(response.headers.get("location")!);

    expect(response.status).toBe(303);
    expect(`${location.origin}${location.pathname}`).toBe(
      `${testConfig.keycloakPublicUrl}/realms/shop/protocol/openid-connect/logout`,
    );
    expect(location.searchParams.get("id_token_hint")).toBe("id-token-7");
    expect(location.searchParams.get("post_logout_redirect_uri")).toBe(`${testConfig.storeUrl}/`);
    expect(setup.sessions.has(id)).toBe(false);
    expect(clearedSessionCookie(response)).toBeDefined();
    expect(response.headers.get("cache-control")).toBe("private, no-store");
  });

  it("revokes the refresh token of the session at Keycloak, so the session there ends without the browser", async () => {
    const id = await setup.deps.sessions.create(sessionData({ refreshToken: "refresh-7" }));
    await logout({ cookie: signedSessionCookie(id) });

    expect(setup.oidc.revoke).toHaveBeenCalledWith("refresh-7");
  });

  it("still deletes the session and sends the browser to end_session when the revocation fails", async () => {
    const id = await setup.deps.sessions.create(sessionData());
    vi.mocked(setup.oidc.revoke).mockRejectedValue(new Error("fetch failed"));
    const response = await logout({ cookie: signedSessionCookie(id) });

    expect(response.headers.get("location")).toContain("/protocol/openid-connect/logout");
    expect(setup.sessions.has(id)).toBe(false);
    expect(clearedSessionCookie(response)).toBeDefined();
  });

  it("deletes the order confirmation cookie too, because it holds the e-mail address of the customer", async () => {
    const id = await setup.deps.sessions.create(sessionData());
    const response = await logout({ cookie: `${signedSessionCookie(id)}; ${CONFIRMATION_COOKIE}=signed-confirmation` });

    expect(clearedCookie(response, CONFIRMATION_COOKIE)).toBeDefined();
    expect(clearedSessionCookie(response)).toBeDefined();
  });

  it("deletes the order confirmation cookie also when the session is already gone or Keycloak is down", async () => {
    const gone = await logout({ cookie: `${signedSessionCookie("expired")}; ${CONFIRMATION_COOKIE}=signed-confirmation` });
    expect(clearedCookie(gone, CONFIRMATION_COOKIE)).toBeDefined();

    const id = await setup.deps.sessions.create(sessionData());
    setup.deps.oidc.mockRejectedValue(new Error("fetch failed"));
    const down = await logout({ cookie: `${signedSessionCookie(id)}; ${CONFIRMATION_COOKIE}=signed-confirmation` });
    expect(clearedCookie(down, CONFIRMATION_COOKIE)).toBeDefined();
  });

  it("redirects to / and clears the cookie when there is no session", async () => {
    const response = await logout({ cookie: signedSessionCookie("expired") });

    expect(response.status).toBe(303);
    expect(response.headers.get("location")).toBe(`${testConfig.storeUrl}/`);
    expect(clearedSessionCookie(response)).toBeDefined();
  });

  it("still ends the local session when Keycloak cannot be discovered", async () => {
    const id = await setup.deps.sessions.create(sessionData());
    setup.deps.oidc.mockRejectedValue(new Error("fetch failed"));
    const response = await logout({ cookie: signedSessionCookie(id) });

    expect(response.headers.get("location")).toBe(`${testConfig.storeUrl}/`);
    expect(setup.sessions.has(id)).toBe(false);
    expect(clearedSessionCookie(response)).toBeDefined();
  });

  it.each([[{}], [{ "sec-fetch-site": "same-origin" }], [{ "sec-fetch-site": "none" }], [{ "sec-fetch-site": "cross-site" }]])(
    "refuses a request without Origin (%j) and keeps the session",
    async (headers) => {
      const id = await setup.deps.sessions.create(sessionData());
      const response = await logoutWithoutDefaultOrigin({ cookie: signedSessionCookie(id), ...headers });

      expect(response.status).toBe(403);
      expect(response.headers.get("cache-control")).toBe("private, no-store");
      expect(setup.sessions.has(id)).toBe(true);
      expect(response.headers.get("set-cookie")).toBeNull();
    },
  );

  it.each([["https://evil.com"], ["null"], ["http://localhost:3001"]])(
    "refuses a cross-origin request from %s and keeps the session",
    async (origin) => {
      const id = await setup.deps.sessions.create(sessionData());
      const response = await logout({ cookie: signedSessionCookie(id), origin });

      expect(response.status).toBe(403);
      expect(response.headers.get("cache-control")).toBe("private, no-store");
      expect(setup.sessions.has(id)).toBe(true);
      expect(response.headers.get("set-cookie")).toBeNull();
    },
  );
});
