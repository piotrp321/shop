import { NextRequest } from "next/server";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { accountTestDeps, quiet } from "@/account/test-support";
import { getAuthDeps } from "@/auth/deps";
import { sessionData, signedSessionCookie } from "@/auth/test-support";
import { POST as MERGE } from "./merge/route";
import { DELETE, PUT } from "./[productId]/route";
import { GET } from "./route";

vi.mock("@/auth/deps", () => ({ getAuthDeps: vi.fn() }));

let setup: ReturnType<typeof accountTestDeps>;

beforeEach(() => {
  setup = accountTestDeps();
  vi.mocked(getAuthDeps).mockResolvedValue(setup.deps);
  quiet();
});

const API = "/api/v1/me/wishlist";
const URL = "http://0.0.0.0:3000/api/account/wishlist";
const ORIGIN = "http://localhost:3000";
const A = "00000000-0000-4000-8000-00000000000a";
const signedIn = async () => signedSessionCookie(await setup.deps.sessions.create(sessionData({ accessToken: "access-9" })));
const params = (productId: string) => ({ params: Promise.resolve({ productId }) });
const write = (method: string, url: string, cookie: string, body?: string, origin = ORIGIN) =>
  new NextRequest(url, { method, body, headers: { cookie, origin, ...(body === undefined ? {} : { "content-type": "application/json" }) } });

describe("/api/account/wishlist", () => {
  it("reads the list with the token of the session, never cached", async () => {
    const cookie = await signedIn();
    setup.answer(API, () => Response.json({ productIds: [A] }));
    const response = await GET(new NextRequest(URL, { headers: { cookie } }));
    expect(response.status).toBe(200);
    expect(await response.json()).toEqual({ productIds: [A] });
    expect(response.headers.get("cache-control")).toBe("private, no-store");
  });

  it("answers 401 without a session and does not ask the API", async () => {
    expect((await GET(new NextRequest(URL))).status).toBe(401);
    expect(setup.requests).toEqual([]);
  });

  it("adds and removes a product, and refuses a foreign origin and an id that is no UUID without the API", async () => {
    const cookie = await signedIn();
    setup.answer(`${API}/${A}`, () => Response.json({ productIds: [A] }), "PUT");
    setup.answer(`${API}/${A}`, () => Response.json({ productIds: [] }), "DELETE");
    expect((await PUT(write("PUT", `${URL}/${A}`, cookie), params(A))).status).toBe(200);
    expect((await DELETE(write("DELETE", `${URL}/${A}`, cookie), params(A))).status).toBe(200);
    expect((await PUT(write("PUT", `${URL}/${A}`, cookie, undefined, "https://evil.example"), params(A))).status).toBe(403);
    expect((await PUT(write("PUT", `${URL}/x`, cookie), params("x"))).status).toBe(404);
    expect(setup.requests.map((request) => request.method)).toEqual(["PUT", "DELETE"]);
  });

  it("passes a full list on as 409 with its problem", async () => {
    const cookie = await signedIn();
    setup.answer(`${API}/${A}`, () => Response.json({ type: "t", detail: "Pełna." }, { status: 409 }), "PUT");
    const response = await PUT(write("PUT", `${URL}/${A}`, cookie), params(A));
    expect(response.status).toBe(409);
    expect(await response.json()).toEqual({ type: "t", detail: "Pełna." });
  });

  it("merges only a list of UUIDs", async () => {
    const cookie = await signedIn();
    setup.answer(`${API}/merge`, () => Response.json({ productIds: [A] }), "POST");
    expect((await MERGE(write("POST", `${URL}/merge`, cookie, JSON.stringify({ productIds: [A] })))).status).toBe(200);
    expect((await MERGE(write("POST", `${URL}/merge`, cookie, JSON.stringify({ productIds: ["x"] })))).status).toBeGreaterThanOrEqual(400);
    expect((await MERGE(write("POST", `${URL}/merge`, cookie, JSON.stringify({ productIds: Array(501).fill(A) })))).status).toBeGreaterThanOrEqual(400);
    expect(setup.requests).toHaveLength(1);
  });
});
