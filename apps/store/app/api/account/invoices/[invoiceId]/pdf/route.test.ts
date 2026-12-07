import { NextRequest } from "next/server";
import { beforeEach, describe, expect, it, vi } from "vitest";
import { SESSION_COOKIE } from "@/auth/cookies";
import { getAuthDeps } from "@/auth/deps";
import { sessionData, signedSessionCookie } from "@/auth/test-support";
import { accountTestDeps, problem, quiet } from "@/account/test-support";
import { GET } from "./route";

vi.mock("@/auth/deps", () => ({ getAuthDeps: vi.fn() }));

let setup: ReturnType<typeof accountTestDeps>;

beforeEach(() => {
  setup = accountTestDeps();
  vi.mocked(getAuthDeps).mockResolvedValue(setup.deps);
  quiet();
});

const INVOICE_ID = "0199a0b0-0000-7000-8000-0000000000bb";
const PATH = `/api/v1/me/invoices/${INVOICE_ID}/pdf`;
const NOT_FOUND = "Nie ma takiego dokumentu.";
const download = (invoiceId: string, cookie?: string) =>
  GET(new NextRequest(`http://0.0.0.0:3000/api/account/invoices/${invoiceId}/pdf`, { headers: cookie ? { cookie } : {} }), {
    params: Promise.resolve({ invoiceId }),
  });

const signedIn = async (accessToken = "access-9") => {
  const id = await setup.deps.sessions.create(sessionData({ accessToken }));
  return { id, cookie: signedSessionCookie(id) };
};

const pdf = (disposition = "attachment; filename=FV-2026-12-000001.pdf") =>
  new Response(new TextEncoder().encode("%PDF-1.7 demo"), {
    headers: { "Content-Type": "application/pdf", "Content-Disposition": disposition, "Cache-Control": "private, no-store" },
  });

describe("GET /api/account/invoices/[invoiceId]/pdf", () => {
  it("passes the PDF of the API on as a download with its file name, called with the token of the session, never cached", async () => {
    const { cookie } = await signedIn("access-9");
    setup.answer(PATH, () => pdf());

    const response = await download(INVOICE_ID, cookie);

    expect(response.status).toBe(200);
    expect(response.headers.get("content-type")).toBe("application/pdf");
    expect(response.headers.get("content-disposition")).toBe('attachment; filename="FV-2026-12-000001.pdf"');
    expect(response.headers.get("cache-control")).toBe("private, no-store");
    expect(new TextDecoder().decode(await response.arrayBuffer())).toBe("%PDF-1.7 demo");
    expect(setup.requests).toEqual([{ method: "GET", path: PATH, search: "", authorization: "Bearer access-9" }]);
  });

  it("does not pass on a file name of another shape", async () => {
    const { cookie } = await signedIn();
    setup.answer(PATH, () => pdf('attachment; filename="../../etc/x y.pdf"'));

    const response = await download(INVOICE_ID, cookie);

    expect(response.headers.get("content-disposition")).toBe('attachment; filename="dokument.pdf"');
  });

  it("answers 404 with one text for a document the API does not give and for an id that is no UUID", async () => {
    const { cookie } = await signedIn();
    setup.answer(PATH, () => problem(404, "Nie ma takiego dokumentu."));

    const unknown = await download(INVOICE_ID, cookie);
    const malformed = await download("..%2Fme", cookie);

    expect([unknown.status, malformed.status]).toEqual([404, 404]);
    expect(await unknown.json()).toEqual({ detail: NOT_FOUND });
    expect(await malformed.json()).toEqual({ detail: NOT_FOUND });
    expect(setup.requests).toHaveLength(1);
  });

  it("answers the 429 of the API with its detail and Retry-After", async () => {
    const { cookie } = await signedIn();
    setup.answer(PATH, () => {
      const response = problem(429, "Zbyt wiele prób. Spróbuj ponownie później.");
      response.headers.set("Retry-After", "120");
      return response;
    });

    const response = await download(INVOICE_ID, cookie);

    expect(response.status).toBe(429);
    expect(response.headers.get("retry-after")).toBe("120");
    expect(await response.json()).toEqual({ detail: "Zbyt wiele prób. Spróbuj ponownie później." });
  });

  it("ends the session when the API refuses its token", async () => {
    const { id, cookie } = await signedIn();
    setup.answer(PATH, () => problem(401));

    const response = await download(INVOICE_ID, cookie);

    expect(response.status).toBe(401);
    expect(response.headers.getSetCookie().some((value) => value.startsWith(`${SESSION_COOKIE}=;`))).toBe(true);
    expect(await setup.deps.sessions.get(id)).toBeNull();
  });

  it.each([
    ["503", () => problem(503)],
    ["a 200 that is no PDF", () => Response.json({})],
  ])("answers the generic 503 for %s and keeps the session", async (_name, respond) => {
    const { id, cookie } = await signedIn();
    setup.answer(PATH, respond);

    const response = await download(INVOICE_ID, cookie);

    expect(response.status).toBe(503);
    expect(await setup.deps.sessions.get(id)).not.toBeNull();
  });
});
