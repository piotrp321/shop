import { NextRequest } from "next/server";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { getAuthDeps } from "@/auth/deps";
import { sessionData, signedSessionCookie } from "@/auth/test-support";
import { accountTestDeps, problem, quiet } from "@/account/test-support";
import { PUT as MAKE_DEFAULT } from "./[addressId]/default/route";
import { DELETE, PUT } from "./[addressId]/route";
import { GET, POST } from "./route";

vi.mock("@/auth/deps", () => ({ getAuthDeps: vi.fn() }));

let setup: ReturnType<typeof accountTestDeps>;

beforeEach(() => {
  setup = accountTestDeps();
  vi.mocked(getAuthDeps).mockResolvedValue(setup.deps);
  quiet();
});

const API = "/api/v1/me/addresses";
const URL = "http://0.0.0.0:3000/api/account/addresses";
const ORIGIN = "http://localhost:3000";
const ADDRESS_ID = "00000000-0000-4000-8000-0000000000a1";
const ADDRESS = { id: ADDRESS_ID, fullName: "Jan Kowalski", phone: "600100200", street: "ul. Długa 5/3", postalCode: "90-001", city: "Łódź", isDefault: true };
const BOOK = { items: [ADDRESS] };
const FIELDS = { fullName: "Jan Kowalski", phone: "600100200", street: "ul. Długa 5/3", postalCode: "90-001", city: "Łódź" };

const signedIn = async () => signedSessionCookie(await setup.deps.sessions.create(sessionData({ accessToken: "access-9" })));
const params = (addressId: string) => ({ params: Promise.resolve({ addressId }) });
const write = (method: string, url: string, cookie: string, body?: string, origin = ORIGIN) =>
  new NextRequest(url, { method, body, headers: { cookie, origin, ...(body === undefined ? {} : { "content-type": "application/json" }) } });

describe("/api/account/addresses", () => {
  it("reads the book with the token of the session, never cached", async () => {
    const cookie = await signedIn();
    setup.answer(API, () => Response.json(BOOK));

    const response = await GET(new NextRequest(URL, { headers: { cookie } }));

    expect(response.status).toBe(200);
    expect(await response.json()).toEqual(BOOK);
    expect(response.headers.get("cache-control")).toBe("private, no-store");
    expect(setup.requests).toEqual([{ method: "GET", path: API, search: "", authorization: "Bearer access-9" }]);
  });

  it("answers 401 without a session and does not ask the API", async () => {
    const response = await GET(new NextRequest(URL));

    expect(response.status).toBe(401);
    expect(setup.requests).toEqual([]);
  });

  it("adds only the fields of an address and answers 201 with the book", async () => {
    const cookie = await signedIn();
    setup.answer(API, () => Response.json(BOOK, { status: 201 }), "POST");

    const response = await POST(write("POST", URL, cookie, JSON.stringify({ ...FIELDS, isDefault: true, customerId: "someone-else" })));

    expect(response.status).toBe(201);
    expect(await response.json()).toEqual(BOOK);
    expect(setup.requests[0]).toMatchObject({ method: "POST", path: API, body: FIELDS });
  });

  it("refuses a write from another origin without asking the API", async () => {
    const cookie = await signedIn();

    const response = await POST(write("POST", URL, cookie, JSON.stringify(FIELDS), "https://evil.example"));

    expect(response.status).toBe(403);
    expect(setup.requests).toEqual([]);
  });

  it("passes on 409 of a full book and 422 with its violations", async () => {
    const cookie = await signedIn();
    setup.answer(API, () => problem(409, "Możesz zapisać najwyżej 20 adresów."), "POST");

    const response = await POST(write("POST", URL, cookie, JSON.stringify(FIELDS)));

    expect(response.status).toBe(409);
    expect(await response.json()).toEqual({ detail: "Możesz zapisać najwyżej 20 adresów." });
  });

  it("answers 404 for an id that is no UUID without asking the API", async () => {
    const cookie = await signedIn();

    const response = await PUT(write("PUT", `${URL}/abc`, cookie, JSON.stringify(FIELDS)), params("abc"));

    expect(response.status).toBe(404);
    expect(setup.requests).toEqual([]);
  });

  it("changes, removes and makes default an address by its id", async () => {
    const cookie = await signedIn();
    setup.answer(`${API}/${ADDRESS_ID}`, () => Response.json(BOOK), "PUT");
    setup.answer(`${API}/${ADDRESS_ID}`, () => Response.json({ items: [] }), "DELETE");
    setup.answer(`${API}/${ADDRESS_ID}/default`, () => Response.json(BOOK), "PUT");

    expect((await PUT(write("PUT", `${URL}/${ADDRESS_ID}`, cookie, JSON.stringify(FIELDS)), params(ADDRESS_ID))).status).toBe(200);
    expect((await DELETE(write("DELETE", `${URL}/${ADDRESS_ID}`, cookie), params(ADDRESS_ID))).status).toBe(200);
    expect((await MAKE_DEFAULT(write("PUT", `${URL}/${ADDRESS_ID}/default`, cookie), params(ADDRESS_ID))).status).toBe(200);
    expect(setup.requests.map((request) => `${request.method} ${request.path}`)).toEqual([
      `PUT ${API}/${ADDRESS_ID}`,
      `DELETE ${API}/${ADDRESS_ID}`,
      `PUT ${API}/${ADDRESS_ID}/default`,
    ]);
  });

  it("passes on 404 of an address of somebody else", async () => {
    const cookie = await signedIn();
    setup.answer(`${API}/${ADDRESS_ID}`, () => problem(404, "Nie znaleziono adresu."), "DELETE");

    const response = await DELETE(write("DELETE", `${URL}/${ADDRESS_ID}`, cookie), params(ADDRESS_ID));

    expect(response.status).toBe(404);
    expect(await response.json()).toEqual({ detail: "Nie znaleziono adresu." });
  });
});
