import { NextRequest } from "next/server";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { SESSION_COOKIE } from "@/auth/cookies";
import { getAuthDeps } from "@/auth/deps";
import { sessionData, signedSessionCookie } from "@/auth/test-support";
import { accountTestDeps, problem, quiet } from "@/account/test-support";
import { DELETE, GET, PUT } from "./route";

vi.mock("@/auth/deps", () => ({ getAuthDeps: vi.fn() }));

let setup: ReturnType<typeof accountTestDeps>;

beforeEach(() => {
  setup = accountTestDeps();
  vi.mocked(getAuthDeps).mockResolvedValue(setup.deps);
  quiet();
});

const API = "/api/v1/me/billing-details";
const URL = "http://0.0.0.0:3000/api/account/billing-details";
const ORIGIN = "http://localhost:3000";
const DETAILS = { type: "company", name: "Firma Żółw", nip: "5260250274", street: "ul. Długa 5/3", postalCode: "90-001", city: "Łódź", country: "PL" };

const signedIn = async (accessToken = "access-9") => {
  const id = await setup.deps.sessions.create(sessionData({ accessToken }));
  return { id, cookie: signedSessionCookie(id) };
};

const read = (cookie?: string) => GET(new NextRequest(URL, { headers: cookie ? { cookie } : {} }));
const save = (body: string, cookie: string, headers: Record<string, string> = {}) =>
  PUT(new NextRequest(URL, { method: "PUT", body, headers: { cookie, origin: ORIGIN, "content-type": "application/json", ...headers } }));
const remove = (cookie: string, headers: Record<string, string> = { origin: ORIGIN }) =>
  DELETE(new NextRequest(URL, { method: "DELETE", headers: { cookie, ...headers } }));

describe("GET /api/account/billing-details", () => {
  it("answers the details of the API, called with the token of the session, never cached", async () => {
    const { cookie } = await signedIn("access-9");
    setup.answer(API, () => Response.json(DETAILS));

    const response = await read(cookie);

    expect(response.status).toBe(200);
    expect(await response.json()).toEqual(DETAILS);
    expect(response.headers.get("cache-control")).toBe("private, no-store");
    expect(setup.requests).toEqual([{ method: "GET", path: API, search: "", authorization: "Bearer access-9" }]);
  });

  it("answers 404 with the detail of the API when the customer has no details", async () => {
    const { cookie } = await signedIn();
    setup.answer(API, () => problem(404, "Brak zapamiętanych danych do faktury."));

    const response = await read(cookie);

    expect(response.status).toBe(404);
    expect(await response.json()).toEqual({ detail: "Brak zapamiętanych danych do faktury." });
    expect(response.headers.get("cache-control")).toBe("private, no-store");
  });

  it("answers 401 without a session and does not ask the API", async () => {
    const response = await read();

    expect(response.status).toBe(401);
    expect(setup.requests).toEqual([]);
  });

  it.each([
    ["500", () => problem(500)],
    ["a body that is no details", () => Response.json({ unexpected: true })],
  ])("answers the generic 503 for %s", async (_name, respond) => {
    const { cookie } = await signedIn();
    setup.answer(API, respond);

    const response = await read(cookie);

    expect(response.status).toBe(503);
    expect(await response.text()).toBe("{}");
  });
});

describe("PUT /api/account/billing-details", () => {
  it("sends only the fields of the details and answers the saved details", async () => {
    const { cookie } = await signedIn("access-9");
    setup.answer(API, () => Response.json(DETAILS), "PUT");
    const sent = { type: "company", name: "Firma Żółw", nip: "526-025-02-74", street: "ul. Długa 5/3", postalCode: "90-001", city: "Łódź" };

    const response = await save(JSON.stringify({ ...sent, country: "DE", customerId: "someone-else" }), cookie);

    expect(response.status).toBe(200);
    expect(await response.json()).toEqual(DETAILS);
    expect(response.headers.get("cache-control")).toBe("private, no-store");
    expect(setup.requests).toEqual([{ method: "PUT", path: API, search: "", authorization: "Bearer access-9", body: sent }]);
  });

  it("answers 422 with the detail and violations of the API and nothing else of the problem", async () => {
    const { cookie } = await signedIn();
    const violations = [{ propertyPath: "nip", title: "NIP ma niepoprawną sumę kontrolną." }];
    setup.answer(
      API,
      () => Response.json({ type: "about:blank", title: "Problem", status: 422, detail: "Dane są niepoprawne.", violations }, { status: 422, headers: { "Content-Type": "application/problem+json" } }),
      "PUT",
    );

    const response = await save(JSON.stringify({ type: "company", nip: "5260250275" }), cookie);

    expect(response.status).toBe(422);
    expect(await response.json()).toEqual({ detail: "Dane są niepoprawne.", violations });
  });

  it.each([
    ["another origin", { origin: "http://evil.example" }],
    ["no JSON content type", { "content-type": "text/plain" }],
  ])("answers 403 for %s without asking the API", async (_name, headers) => {
    const { cookie } = await signedIn();

    const response = await save(JSON.stringify({ type: "person" }), cookie, headers);

    expect(response.status).toBe(403);
    expect(setup.requests).toEqual([]);
  });

  it.each([["an array", "[]"], ["no JSON", "{"]])("answers 422 for a body that is %s without asking the API", async (_name, body) => {
    const { cookie } = await signedIn();

    const response = await save(body, cookie);

    expect(response.status).toBe(422);
    expect(await response.json()).toEqual({ detail: "Nieprawidłowe dane." });
    expect(setup.requests).toEqual([]);
  });

  it("answers 401 and ends the session when the API refuses the token", async () => {
    const { id, cookie } = await signedIn();
    setup.answer(API, () => problem(401), "PUT");

    const response = await save(JSON.stringify({ type: "person" }), cookie);

    expect(response.status).toBe(401);
    expect(response.headers.getSetCookie().some((value) => value.startsWith(`${SESSION_COOKIE}=;`))).toBe(true);
    expect(await setup.deps.sessions.get(id)).toBeNull();
  });
});

describe("DELETE /api/account/billing-details", () => {
  it("forgets the details and answers 204 without a body", async () => {
    const { cookie } = await signedIn("access-9");
    setup.answer(API, () => new Response(null, { status: 204 }), "DELETE");

    const response = await remove(cookie);

    expect(response.status).toBe(204);
    expect(await response.text()).toBe("");
    expect(response.headers.get("cache-control")).toBe("private, no-store");
    expect(setup.requests).toEqual([{ method: "DELETE", path: API, search: "", authorization: "Bearer access-9" }]);
  });

  it("answers 403 for another origin without asking the API", async () => {
    const { cookie } = await signedIn();

    const response = await remove(cookie, { origin: "http://evil.example" });

    expect(response.status).toBe(403);
    expect(setup.requests).toEqual([]);
  });
});
