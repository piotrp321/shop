import { expect, type BrowserContext, type Page, type Request } from "@playwright/test";
import { totp } from "./totp";
import { urls } from "./urls";

/** A test account (password only: the role totp-exempt) or a demo account with its raw TOTP secret (e2e/support/accounts.ts). */
type StaffAccount = { readonly username: string; readonly password: string; readonly totpSecret?: string };

const OTP_PERIOD_MS = 30_000;
const REALM_COOKIE_PATH = "/realms/backoffice";

type Cookies = Parameters<BrowserContext["addCookies"]>[0];

// The Keycloak session cookies of each account after its first login in this worker (module state: one per Playwright worker, and
// every shard has its own stack). A later login of the same account starts with them, so Keycloak signs the browser in without the
// password and the OTP step, which would otherwise wait for the next 30 s window when the code of the account was used a moment ago.
const sessions = new Map<string, Cookies>();

const sendsBearerToken = (request: Request): boolean =>
  request.url().includes("/api/v1/admin/") && (request.headers()["authorization"] ?? "").startsWith("Bearer ");

/** The `preferred_username` claim of the access token the panel sent (not verified: the test only needs to know whose session it got). */
function tokenUser(request: Request): string | undefined {
  const token = (request.headers()["authorization"] ?? "").slice("Bearer ".length);
  try {
    return JSON.parse(atob((token.split(".")[1] ?? "").replace(/-/g, "+").replace(/_/g, "/"))).preferred_username;
  } catch {
    return undefined;
  }
}

/**
 * Opens the panel with the cookies of an earlier login. Resolves "panel" when the panel then calls the admin API with a token
 * (signed in), "form" when Keycloak shows the password form instead (the session is gone: logged out, expired, or another stack).
 * Throws when the token belongs to another user than `account`: a test must never run as the wrong staff member.
 */
async function openWithSession(page: Page, cookies: Cookies, account: StaffAccount): Promise<"panel" | "form"> {
  await page.context().addCookies(cookies);
  const panel = page.waitForRequest(sendsBearerToken, { timeout: 20_000 }).then((request) => {
    const user = tokenUser(request);
    if (user !== account.username) throw new Error(`the reused Keycloak session signed the panel in as '${user}', not as '${account.username}'`);
    return "panel" as const;
  });
  const form = page.locator("#username").waitFor({ state: "visible", timeout: 20_000 }).then(() => "form" as const);
  // The one that loses is left to time out; its rejection must not be reported as unhandled.
  panel.catch(() => undefined);
  form.catch(() => undefined);
  await page.goto(urls.admin);
  // A panel that signed in as someone else must fail the login: only a timeout of both falls back to the form.
  return Promise.any([panel, form]).catch((error: AggregateError) => {
    const wrongUser = error.errors.find((reason: unknown) => reason instanceof Error && reason.message.startsWith("the reused Keycloak session"));
    if (wrongUser) throw wrongUser;
    return "form" as const;
  });
}

/**
 * Opens the panel and logs in on the Keycloak page of the `backoffice` realm: a test account with the password only, a demo
 * account also with the TOTP code of its fixed secret. Keycloak accepts a code once, so a second login of the same demo account
 * within the same 30 s window (e.g. two consecutive `make e2e` runs) is rejected: then the login waits for the next window and
 * submits the new code. The first login of an account in a worker keeps its Keycloak session cookies; the later ones reuse
 * them and skip the form (a session that is gone shows the form, and the login goes on as the first one).
 */
export async function loginStaff(page: Page, account: StaffAccount): Promise<void> {
  const session = sessions.get(account.username);
  if (session && (await openWithSession(page, session, account)) === "panel") return;
  if (!session) await page.goto(urls.admin);
  await page.locator("#username").fill(account.username);
  await page.locator("#password").fill(account.password);
  await page.locator("#kc-login").click();

  if (account.totpSecret === undefined) {
    await page.waitForURL(/^http:\/\/localhost:\d+\/(?!realms\/)/, { timeout: 15_000 }).catch((error: unknown) => {
      throw new Error(`Keycloak did not open the panel for '${account.username}' with the password only (wrong password, the account disabled or without totp-exempt)`, { cause: error });
    });
  } else if (!(await submitTotp(page, account.totpSecret))) {
    await expect(page.getByRole("heading", { name: "Pulpit" }), "the panel opens after the OTP step").toBeVisible();
    return;
  }
  const cookies = (await page.context().cookies()).filter((cookie) => cookie.path.startsWith(REALM_COOKIE_PATH));
  if (cookies.length > 0) sessions.set(account.username, cookies);
}

/**
 * Submits the current TOTP code of `rawSecret` on the OTP form of Keycloak and resolves true when the browser leaves Keycloak
 * for the panel. Keycloak accepts a code once, so a code used a moment ago (another login of the account in the same 30 s window)
 * is rejected: then it waits for the next window and submits the new code, once.
 */
export async function submitTotp(page: Page, rawSecret: string): Promise<boolean> {
  for (let attempt = 0; attempt < 2; attempt++) {
    const rejection = page.locator("#input-error-otp");
    await page.locator("#otp").fill(await totp(rawSecret));
    // On a retry the previous rejection is still in the DOM; drop it so only a new rejection can resolve the race below.
    await rejection.evaluateAll((elements) => elements.forEach((element) => element.remove()));
    await page.locator("#kc-login").click();
    // Accepted: the browser leaves Keycloak for the panel. Rejected: the OTP form comes back with an error message.
    const accepted = await Promise.race([
      page.waitForURL(/^http:\/\/localhost:\d+\/(?!realms\/)/, { timeout: 15_000 }).then(() => true),
      rejection.waitFor({ timeout: 15_000 }).then(() => false),
    ]);
    if (accepted) return true;
    // Rejected (reused code): the next code differs only in the next window.
    await page.waitForTimeout(OTP_PERIOD_MS - (Date.now() % OTP_PERIOD_MS) + 200);
  }
  return false;
}

/**
 * Starts waiting for the bearer token the panel sends to the admin API (the panel keeps its tokens in memory only) and
 * returns the pending token. Call it before the login, so the first request of the panel after the login is not missed,
 * and await the result after it. It rejects when no such request is made within the timeout or the page closes first.
 */
export function waitForBearerToken(page: Page, timeout = 60_000): Promise<string> {
  let token = "";
  const found = page
    .waitForRequest(
      async (request) => {
        if (!request.url().includes("/api/v1/admin/")) return false;
        const header = await request.headerValue("authorization").catch(() => null);
        if (!header?.startsWith("Bearer ")) return false;
        token = header.slice("Bearer ".length);
        return true;
      },
      { timeout },
    )
    .then(
      () => token,
      (error: unknown) => {
        throw new Error(`the panel sent no request with a bearer token to the admin API within ${timeout / 1000} s`, { cause: error });
      },
    );
  // A login that fails first leaves this promise unawaited: keep its later rejection from being reported as unhandled.
  found.catch(() => undefined);
  return found;
}
