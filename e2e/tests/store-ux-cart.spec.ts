import { expect, type Locator, type Page, test } from "@playwright/test";
import { waitForOrderEmail } from "../support/mailpit";
import { decideAtSimulator, expectSimulatorPage } from "../support/payment";
import { addVariantOf, chooseDelivery, chooseProvider, fillAddress, tileNamed } from "../support/shop";
import { cartLineOf } from "../support/variants";

// Actions given in the cart while a change is saved (docs/features/cart/spec.md, „UI”, actions while a change is
// saved). Three demo mats of the category "Fitness" > "Trening" (apps/api/fixtures/catalog.yaml), 1 unit each, in the
// cart of a new guest; the tests never order them.
const CATEGORY = "/fitness/trening";
const PRODUCTS = ["Mata do ćwiczeń Lumora Podłoże 6", "Mata do ćwiczeń Lumora Podłoże 10", "Mata do ćwiczeń Dravik Podłoże 6"];

// "Held" in the specification: the request stops in the browser for 3 s before it reaches the server.
const HOLD_MS = 3_000;
const ITEM_URL = "**/api/cart/items/*";

type Line = { name: string; label: string };
type Writes = { PATCH: number; DELETE: number };

async function cartWithThreeLines(page: Page): Promise<[Line, Line, Line]> {
  await page.goto(CATEGORY);
  await expect(page.getByRole("heading", { level: 1, name: "Trening" })).toBeVisible();
  const lines: Line[] = [];
  for (const name of PRODUCTS) {
    const tile = tileNamed(page, name);
    await expect(tile).toHaveCount(1);
    lines.push({ name, label: await addVariantOf(page, tile, 1) });
  }
  await page.goto("/cart");
  // The first read of a cart with three lines asks the API for the offers of all of them: slower than an action.
  await expect(page.getByTestId("cart-total")).toBeVisible({ timeout: 30_000 });
  for (const line of lines) {
    await expect(quantityOf(page, line)).toHaveValue("1");
  }
  const [a, b, c] = lines;
  if (a === undefined || b === undefined || c === undefined) throw new Error("the cart needs three lines");
  return [a, b, c];
}

const rowOf = (page: Page, line: Line): Locator => cartLineOf(page, line.name, line.label);
const quantityOf = (page: Page, line: Line): Locator => rowOf(page, line).getByRole("spinbutton");
const removeOf = (page: Page, line: Line): Locator => rowOf(page, line).getByRole("button", { name: /^Usuń/ });

/** Counts the quantity changes and removals the page sends to the store's cart endpoints. */
function countWrites(page: Page): Writes {
  const writes: Writes = { PATCH: 0, DELETE: 0 };
  page.on("request", (request) => {
    const method = request.method();
    if (/\/api\/cart\/items\/[^/]+$/.test(new URL(request.url()).pathname) && (method === "PATCH" || method === "DELETE")) {
      writes[method]++;
    }
  });
  return writes;
}

/** Holds every quantity change of the cart page in the browser before it goes to the server. */
async function holdQuantityChanges(page: Page): Promise<void> {
  await page.route(ITEM_URL, async (route) => {
    if (route.request().method() === "PATCH") {
      await new Promise((resolve) => setTimeout(resolve, HOLD_MS));
    }
    await route.fallback();
  });
}

type Input = { touch: boolean };

/** Types a quantity into the field the way a customer does, without leaving it. */
async function typeQuantity(field: Locator, value: string, { touch }: Input): Promise<void> {
  if (touch) await field.tap();
  else await field.click();
  await field.fill(value);
}

async function press(button: Locator, { touch }: Input): Promise<void> {
  if (touch) await button.tap();
  else await button.click();
}

const scenarios = [
  { device: "the mouse at 1280 px", touch: false },
];

for (const { device, touch } of scenarios) {
  test.describe(`Usuń right after typing a quantity, with ${device} (criterion 1)`, () => {
    test.use(touch ? { viewport: { width: 375, height: 812 }, hasTouch: true, isMobile: true } : { viewport: { width: 1280, height: 800 } });

    for (const held of [false, true]) {
      test(`removes the chosen line after the change ${held ? "held for 3 s" : "without a delay"}: one PATCH and one DELETE each time`, async ({ page }) => {
        test.setTimeout(90_000);
        const [a, b, c] = await cartWithThreeLines(page);
        const writes = countWrites(page);
        if (held) await holdQuantityChanges(page);

        // Usuń of the line just typed into: that line goes, the other one stays.
        await typeQuantity(quantityOf(page, a), "3", { touch });
        await press(removeOf(page, a), { touch });
        if (held) await expect(removeOf(page, a)).toHaveAttribute("aria-disabled", "true");
        await expect(rowOf(page, a)).toHaveCount(0, { timeout: HOLD_MS + 10_000 });
        await expect(quantityOf(page, b)).toHaveValue("1");
        expect(writes).toEqual({ PATCH: 1, DELETE: 1 });

        // Usuń of another line: the typed quantity is saved and the other line goes.
        await typeQuantity(quantityOf(page, b), "3", { touch });
        await press(removeOf(page, c), { touch });
        await expect(rowOf(page, c)).toHaveCount(0, { timeout: HOLD_MS + 10_000 });
        await expect(quantityOf(page, b)).toHaveValue("3");
        await expect(page.getByTestId("cart-item-count")).toHaveText("3");
        expect(writes).toEqual({ PATCH: 2, DELETE: 2 });

        // The server has what the page shows.
        await page.unroute(ITEM_URL);
        await page.reload();
        await expect(quantityOf(page, b)).toHaveValue("3");
        await expect(rowOf(page, a)).toHaveCount(0);
        await expect(rowOf(page, c)).toHaveCount(0);
        expect(writes).toEqual({ PATCH: 2, DELETE: 2 });
      });
    }
  });
}

const REGION = "cart-status";

/** Adds `count` of the demo mats, 1 unit each, to the cart of a new guest and opens the cart page. */
async function cartWithLines(page: Page, count: number): Promise<Line[]> {
  await page.goto(CATEGORY);
  await expect(page.getByRole("heading", { level: 1, name: "Trening" })).toBeVisible();
  const lines: Line[] = [];
  for (const name of PRODUCTS.slice(0, count)) {
    const tile = tileNamed(page, name);
    await expect(tile).toHaveCount(1);
    lines.push({ name, label: await addVariantOf(page, tile, 1) });
  }
  await page.goto("/cart");
  await expect(page.getByTestId("cart-total")).toBeVisible({ timeout: 30_000 });
  return lines;
}

// "Przejdź do kasy" while changes of the cart are saved (docs/features/cart/spec.md, „UI”, the passage to the
// checkout). The tests of criterion 8 use two products of "Fitness" > "Trening" that no other test orders: the mat
// Dravik Podłoże 10 (32 units of every variant, apps/api/fixtures/stock.yaml) changed to 3 units, and the dumbbells
// Dravik Para 24 (1 unit). The click at 1280 px orders them as a guest and rejects the payment at the simulator: the
// unpaid order expires and gives the units back.
const CHECKOUT_PRODUCTS = ["Mata do ćwiczeń Dravik Podłoże 10", "Hantle regulowane Dravik Para 24"];
const SAVING_TEXT = "Zapisujemy zmiany w koszyku…";

async function cartWithProducts(page: Page, names: string[]): Promise<Line[]> {
  await page.goto(CATEGORY);
  await expect(page.getByRole("heading", { level: 1, name: "Trening" })).toBeVisible();
  const lines: Line[] = [];
  for (const name of names) {
    const tile = tileNamed(page, name);
    await expect(tile).toHaveCount(1);
    lines.push({ name, label: await addVariantOf(page, tile, 1) });
  }
  await page.goto("/cart");
  await expect(page.getByTestId("cart-total")).toBeVisible({ timeout: 30_000 });
  return lines;
}

const checkoutLink = (page: Page): Locator => page.getByRole("main").getByRole("link", { name: "Przejdź do kasy" });
const isOnPath = (page: Page, path: string): boolean => new URL(page.url()).pathname === path;
/** "1 234,56 zł" as 123456. */
const cents = (text: string): number => Number(text.replace(/\D/g, ""));

/**
 * Holds every quantity change in the browser for at least 3 s and until the test releases it; `release` lets it go to
 * the server, `fail` answers it with a 500.
 */
async function holdQuantityChangesUntilReleased(page: Page): Promise<{ release: () => void; fail: () => void }> {
  let settle: (failure: boolean) => void = () => {};
  const released = new Promise<boolean>((resolve) => (settle = resolve));
  await page.route(ITEM_URL, async (route) => {
    if (route.request().method() !== "PATCH") return route.fallback();
    const [failure] = await Promise.all([released, new Promise((resolve) => setTimeout(resolve, HOLD_MS))]);
    if (failure) return route.fulfill({ status: 500, contentType: "application/problem+json", body: "{}" });
    return route.fallback();
  });
  return { release: () => settle(false), fail: () => settle(true) };
}

/** Marks the document of the page; a full load of another page loses the mark, a navigation of the client keeps it. */
const markThePage = (page: Page): Promise<void> =>
  page.evaluate(() => {
    (window as { cartPageMark?: boolean }).cartPageMark = true;
  });
const pageIsMarked = (page: Page): Promise<boolean> => page.evaluate(() => (window as { cartPageMark?: boolean }).cartPageMark === true);

type Way = {
  way: string;
  use: Parameters<typeof test.use>[0];
  touch: boolean;
  /** The first activation of the link, from the quantity field the customer typed into without leaving it. */
  activate: (page: Page, link: Locator) => Promise<void>;
  /** The control activated again while the link waits; Playwright waits for an aria-disabled control to be active. */
  again: (page: Page, control: Locator) => Promise<void>;
  orders: boolean;
};

const DESKTOP = { viewport: { width: 1280, height: 800 } };
const ways: Way[] = [
  {
    way: "a click at 1280 px",
    use: DESKTOP,
    touch: false,
    activate: (_page, link) => link.click(),
    again: (_page, control) => control.click({ force: true }),
    orders: true,
  },
];

for (const { way, use, touch, activate, again, orders } of ways) {
  test.describe(`"Przejdź do kasy" with ${way} while a change is held (criterion 8)`, () => {
    test.use(use);

    test(`waits on the cart with the link inactive and focused, then the checkout shows the saved quantity${orders ? ", and the order has it" : ""}`, async ({ page }) => {
      test.setTimeout(120_000);
      const [a, b] = await cartWithProducts(page, CHECKOUT_PRODUCTS);
      if (a === undefined || b === undefined) throw new Error("the cart needs two lines");
      const unitPrice = cents(await rowOf(page, a).getByTestId("unit-price").innerText());
      const writes = countWrites(page);
      const held = await holdQuantityChangesUntilReleased(page);
      const link = checkoutLink(page);

      await typeQuantity(quantityOf(page, a), "3", { touch });
      await markThePage(page);
      await activate(page, link);

      await expect(link).toHaveAttribute("aria-disabled", "true");
      await expect(link).toHaveAttribute("href", "/checkout");
      await expect(link).toBeFocused();
      expect(isOnPath(page, "/cart")).toBe(true);
      await expect(page.getByTestId(REGION)).toHaveText(SAVING_TEXT);
      await expect(page.getByText(SAVING_TEXT)).toHaveCount(1);
      expect(writes).toEqual({ PATCH: 1, DELETE: 0 });

      // An entry in another field, its Usuń and a second activation of the link change nothing.
      await quantityOf(page, b).focus();
      await page.keyboard.type("5");
      await page.keyboard.press("Tab");
      await expect(quantityOf(page, b)).toHaveValue("1");
      await again(page, removeOf(page, b));
      await again(page, link);
      await page.waitForTimeout(300);
      expect(isOnPath(page, "/cart")).toBe(true);
      await expect(link).toHaveAttribute("aria-disabled", "true");
      await expect(rowOf(page, b)).toHaveCount(1);
      expect(writes).toEqual({ PATCH: 1, DELETE: 0 });

      held.release();

      await expect(page).toHaveURL(/\/checkout$/, { timeout: HOLD_MS + 15_000 });
      await expect(page.getByRole("heading", { level: 1, name: "Kasa" })).toBeVisible();
      // A navigation of the client, like the link without the waiting: the document of the cart page is still there.
      expect(await pageIsMarked(page)).toBe(true);
      const summary = page.getByRole("region", { name: "Podsumowanie zamówienia" });
      const lineA = summary.getByRole("listitem").filter({ hasText: a.name });
      await expect(lineA.getByTestId("checkout-line-quantity")).toHaveText("3 szt.");
      expect(cents(await lineA.getByTestId("checkout-line-total").innerText())).toBe(3 * unitPrice);
      await expect(summary.getByRole("listitem").filter({ hasText: b.name }).getByTestId("checkout-line-quantity")).toHaveText("1 szt.");
      expect(writes).toEqual({ PATCH: 1, DELETE: 0 });
      if (!orders) return;

      const email = `e2e-kasa-po-zapisie+${Date.now()}@example.com`;
      await page.getByLabel("E-mail").fill(email);
      await page.getByLabel("Imię i nazwisko").fill("Anna Testowa");
      await fillAddress(page);
      await chooseDelivery(page);
      await chooseProvider(page, "Szybki przelew (demo)");
      await page.getByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" }).click();
      await expectSimulatorPage(page, "demo-transfer");
      await decideAtSimulator(page, "Odrzuć płatność");
      const number = (await page.getByTestId("order-number").innerText()).trim();
      expect(number).toMatch(/^R-\d{6,}$/);

      const confirmation = await waitForOrderEmail(email, number);
      expect(confirmation.text).toContain(`- ${a.label === "" ? a.name : `${a.name}, ${a.label}`} × 3: `);
      expect(confirmation.text).toContain(`- ${b.label === "" ? b.name : `${b.name}, ${b.label}`} × 1: `);
    });
  });
}

// The checkout opens after the waiting by a navigation of the client, and the cart stays on the screen, with its
// controls active again, until the server answers that navigation. A change given then is one of the changes of this
// cart page (docs/features/cart/spec.md, „UI”, the protection boundary of the passage to the checkout): the checkout
// reads the cart after it. The test orders the mat Dravik Podłoże 10 like the click of criterion 8 and rejects the
// payment.
test.describe("a change given in the cart while the checkout it opened after the waiting loads", () => {
  test.use(DESKTOP);

  // The second change is held until the server placed the order, at most this long: without the order it reaches the
  // server after this time, and the checkout must have waited for it.
  const SECOND_HOLD_MS = 8_000;

  test("is saved before the checkout reads the cart, and the order has its quantity", async ({ page }) => {
    test.setTimeout(150_000);
    const [a] = await cartWithProducts(page, CHECKOUT_PRODUCTS.slice(0, 1));
    if (a === undefined) throw new Error("the cart needs a line");
    // What the browser did, in order: the reads of the cart, the release of the navigation, the answers of the changes.
    const events: string[] = [];
    const answers: { status: number; quantity: number | null }[] = [];
    let orderPlaced: () => void = () => {};
    const placed = new Promise<void>((resolve) => (orderPlaced = resolve));
    let secondAnswered: () => void = () => {};
    const secondAnswer = new Promise<void>((resolve) => (secondAnswered = resolve));
    page.on("request", (request) => {
      if (request.method() === "GET" && new URL(request.url()).pathname === "/api/cart") events.push("cart read");
    });
    page.on("response", async (response) => {
      const method = response.request().method();
      const path = new URL(response.url()).pathname;
      if (method !== "PATCH" || !/^\/api\/cart\/items\/[^/]+$/.test(path)) return;
      // Recorded before the body is read: the page may read the cart meanwhile.
      const answer = { status: response.status(), quantity: null as number | null };
      answers.push(answer);
      events.push(`change ${answers.length} answered`);
      const body = (await response.json().catch(() => null)) as { lines?: { quantity: number }[] } | null;
      answer.quantity = body?.lines?.[0]?.quantity ?? null;
      if (answers.length === 2) secondAnswered();
    });

    // The first change is held until the test releases it, the second one until the server placed the order or 8 s pass.
    let releaseFirst: () => void = () => {};
    const firstReleased = new Promise<void>((resolve) => (releaseFirst = resolve));
    let changes = 0;
    await page.route(ITEM_URL, async (route) => {
      if (route.request().method() !== "PATCH") return route.fallback();
      changes++;
      if (changes === 1) await Promise.all([firstReleased, new Promise((resolve) => setTimeout(resolve, HOLD_MS))]);
      else await Promise.race([placed, new Promise((resolve) => setTimeout(resolve, SECOND_HOLD_MS))]);
      return route.fallback();
    });
    // The answer of the order reaches the page after the answer of the second change: the page goes to the payment
    // next, and a change still held then would be lost with it.
    await page.route(
      (url) => url.pathname === "/api/checkout",
      async (route) => {
        if (route.request().method() !== "POST") return route.fallback();
        const response = await route.fetch();
        orderPlaced();
        await Promise.race([secondAnswer, new Promise((resolve) => setTimeout(resolve, 10_000))]);
        return route.fulfill({ response });
      },
    );
    // The navigation of the client to the checkout (its request of the server components, not a prefetch) is held.
    let releaseNavigation: () => void = () => {};
    const navigationReleased = new Promise<void>((resolve) => (releaseNavigation = resolve));
    let navigationAsked: () => void = () => {};
    const navigationHeld = new Promise<void>((resolve) => (navigationAsked = resolve));
    await page.route(
      (url) => url.pathname === "/checkout",
      async (route) => {
        const headers = route.request().headers();
        if (headers.rsc === "1" && headers["next-router-prefetch"] === undefined) {
          navigationAsked();
          await navigationReleased;
        }
        return route.fallback();
      },
    );

    const link = checkoutLink(page);
    await typeQuantity(quantityOf(page, a), "2", { touch: false });
    await link.click();
    await expect(link).toHaveAttribute("aria-disabled", "true");
    releaseFirst();
    await navigationHeld;

    // The waiting ended and the navigation is on its way: the cart is still there and its controls work again.
    expect(isOnPath(page, "/cart")).toBe(true);
    await expect(link).not.toHaveAttribute("aria-disabled");
    await expect(quantityOf(page, a)).toHaveValue("2");
    await quantityOf(page, a).fill("4");
    await page.keyboard.press("Tab");
    await expect.poll(() => changes).toBe(2);

    events.push("navigation released");
    releaseNavigation();
    await expect(page).toHaveURL(/\/checkout$/, { timeout: 15_000 });
    await expect(page.getByRole("heading", { level: 1, name: "Kasa" })).toBeVisible();
    // The checkout waits for the held change with its loading state.
    await expect(page.getByTestId("checkout-status")).toHaveText("Wczytywanie…");
    const summary = page.getByRole("region", { name: "Podsumowanie zamówienia" });
    const lineA = summary.getByRole("listitem").filter({ hasText: a.name });
    const shown = lineA.getByTestId("checkout-line-quantity");
    await expect(shown).toBeVisible({ timeout: SECOND_HOLD_MS + 15_000 });
    // textContent: the unit is a visually hidden part of the pill, which innerText puts on a line of its own.
    const shownQuantity = await shown.textContent();

    const email = `e2e-kasa-po-zmianie+${Date.now()}@example.com`;
    await page.getByLabel("E-mail").fill(email);
    await page.getByLabel("Imię i nazwisko").fill("Anna Testowa");
    await fillAddress(page);
    await chooseDelivery(page);
    await chooseProvider(page, "Szybki przelew (demo)");
    await page.getByRole("button", { name: "Zamawiam z obowiązkiem zapłaty" }).click();
    await expectSimulatorPage(page, "demo-transfer");
    await decideAtSimulator(page, "Odrzuć płatność");
    const number = (await page.getByTestId("order-number").innerText()).trim();
    expect(number).toMatch(/^R-\d{6,}$/);
    const confirmation = await waitForOrderEmail(email, number);
    const line = new RegExp(`- ${a.label === "" ? a.name : `${a.name}, ${a.label}`} × (\\d+): `).exec(confirmation.text);

    await secondAnswer;
    const server = (await (await page.request.get("/api/cart")).json()) as { lines: { quantity: number }[] };
    const afterNavigation = events.slice(events.indexOf("navigation released"));
    expect({
      shown: shownQuantity,
      ordered: line?.[1] ?? null,
      answers,
      secondChangeBeforeCheckoutRead:
        afterNavigation.includes("cart read") && afterNavigation.indexOf("change 2 answered") < afterNavigation.indexOf("cart read"),
      cartAfterOrder: server.lines,
    }).toEqual({
      shown: "4 szt.",
      ordered: "4",
      answers: [
        { status: 200, quantity: 2 },
        { status: 200, quantity: 4 },
      ],
      secondChangeBeforeCheckoutRead: true,
      cartAfterOrder: [],
    });
  });
});

test.describe("leaving the cart while the link waits for the changes (criterion 11)", () => {
  test.use(DESKTOP);

  test("stays on the page the customer went to, and the server has the changes", async ({ page }) => {
    test.setTimeout(90_000);
    const [a, b] = await cartWithLines(page, 2);
    if (a === undefined || b === undefined) throw new Error("the cart needs two lines");
    const writes = countWrites(page);
    const held = await holdQuantityChangesUntilReleased(page);

    await typeQuantity(quantityOf(page, a), "3", { touch: false });
    await removeOf(page, b).click();
    await checkoutLink(page).click();
    await expect(checkoutLink(page)).toHaveAttribute("aria-disabled", "true");
    await page.getByRole("banner").getByRole("link", { name: "Worf" }).click();
    await page.waitForURL((url) => url.pathname === "/");

    const removed = page.waitForResponse((response) => response.request().method() === "DELETE" && /\/api\/cart\/items\//.test(response.url()));
    held.release();
    await removed;
    // Nothing navigates later.
    await page.waitForTimeout(1_000);
    expect(isOnPath(page, "/")).toBe(true);
    expect(writes).toEqual({ PATCH: 1, DELETE: 1 });

    const server = (await (await page.request.get("/api/cart")).json()) as { lines: { quantity: number; product: { name: string; variantLabel: string } | null }[] };
    const named = (line: Line) => server.lines.filter((saved) => saved.product?.name === line.name && saved.product.variantLabel === line.label);
    expect(named(a).map((saved) => saved.quantity)).toEqual([3]);
    expect(named(b)).toEqual([]);
  });
});

