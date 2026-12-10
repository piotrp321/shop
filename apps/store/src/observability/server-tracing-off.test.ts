import { createServer, get, type Server } from "node:http";
import type { AddressInfo } from "node:net";
import { gunzipSync } from "node:zlib";
import * as Sentry from "@sentry/nextjs";
import { getTracer } from "next/dist/server/lib/trace/tracer";
import { BaseServerSpan } from "next/dist/server/lib/trace/constants";
import { afterAll, beforeAll, beforeEach, describe, expect, it, vi } from "vitest";
import { onRequestError, register } from "../../instrumentation";

/**
 * The server of the store as the chart starts it by default and in `prod` (spec: docs/features/sentry/spec.md, P4):
 * a DSN and no sample rate. Tracing is off, not only unsampled: with any rate, 0 too, the SDK would instrument every
 * request, and without traces Sentry registers no tracer provider for the spans of Next.js. Errors still go to Sentry,
 * each with the scope of its own request (the content of an event: `server.test.ts`).
 */

type Item = { type: string; payload: Sentry.Event };

let items: Item[];
const servers: Server[] = [];

async function listen(handler: Parameters<typeof createServer>[1]): Promise<string> {
  const server = createServer(handler);
  servers.push(server);
  await new Promise<void>((resolve) => server.listen(0, "127.0.0.1", resolve));
  return `http://127.0.0.1:${(server.address() as AddressInfo).port}`;
}

beforeAll(async () => {
  const collector = await listen((request, response) => {
    const chunks: Buffer[] = [];
    request.on("data", (chunk: Buffer) => chunks.push(chunk));
    request.on("end", () => {
      const body = Buffer.concat(chunks);
      const lines = (request.headers["content-encoding"] === "gzip" ? gunzipSync(body) : body).toString("utf8").split("\n").filter(Boolean);
      for (let index = 1; index + 1 < lines.length; index += 2) {
        items.push({ type: (JSON.parse(lines[index]!) as { type: string }).type, payload: JSON.parse(lines[index + 1]!) });
      }
      response.writeHead(200).end("{}");
    });
  });
  vi.stubEnv("NEXT_RUNTIME", "nodejs");
  vi.stubEnv("SENTRY_DSN", `${collector.replace("://", "://public@")}/1`);
  vi.stubEnv("SENTRY_TRACES_SAMPLE_RATE", undefined);
  await register();
});

afterAll(async () => {
  await Sentry.close(2000);
  vi.unstubAllEnvs();
  await Promise.all(servers.map((server) => new Promise((resolve) => server.close(resolve))));
});

beforeEach(() => {
  items = [];
});

const events = () => items.filter((item) => item.type === "event").map((item) => item.payload);

describe("the server without a sample rate", () => {
  it("starts the SDK for errors with tracing off", () => {
    const client = Sentry.getClient();
    expect(client?.getOptions().dsn).toContain("public@127.0.0.1");
    expect(client?.getOptions().tracesSampleRate).toBeUndefined();
  });

  it("makes no span of Sentry from the spans of Next.js", async () => {
    const active = await getTracer().trace(BaseServerSpan.handleRequest, async () => Sentry.getActiveSpan());
    expect(active).toBeUndefined();
  });

  it("still sends the error of a request", async () => {
    await onRequestError(
      new Error("Rendering /p12-buty failed"),
      { path: "/p12-buty", method: "GET", headers: { accept: "text/html" } },
      { routerKind: "App Router", routePath: "/[...path]", routeType: "render", renderSource: "server-rendering", revalidateReason: undefined },
    );
    await Sentry.flush(2000);

    expect(events().map((event) => event.exception?.values?.[0]?.value)).toEqual(["Rendering /p12-buty failed"]);
  });

  it("keeps the scope of each of two concurrent requests apart", async () => {
    // Each request adds a breadcrumb, waits until the other one has added its own, and reports an error.
    let arrived = 0;
    let bothArrived: () => void;
    const together = new Promise<void>((resolve) => (bothArrived = resolve));
    const store = await listen(async (request, response) => {
      Sentry.addBreadcrumb({ message: `visited ${request.url}` });
      if (++arrived === 2) bothArrived();
      await together;
      Sentry.captureException(new Error(`failed ${request.url}`));
      response.writeHead(500).end();
    });
    await Promise.all(
      ["/a", "/b"].map((path) => new Promise((resolve, reject) => get(`${store}${path}`, (response) => resolve(response.resume())).on("error", reject))),
    );
    await Sentry.flush(2000);

    const crumbs = Object.fromEntries(
      events().map((event) => [
        event.exception?.values?.[0]?.value,
        (event.breadcrumbs ?? []).map((breadcrumb) => breadcrumb.message).filter((message) => message?.startsWith("visited")),
      ]),
    );
    expect(crumbs).toEqual({ "failed /a": ["visited /a"], "failed /b": ["visited /b"] });
  });
});
