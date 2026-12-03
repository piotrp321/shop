import { expect, type Page, type Route, test } from "@playwright/test";
import { addVariantOf, chooseDelivery, chooseProvider, fillAddress, tileNamed } from "../support/shop";

// What of the checkout is visible only in a browser: no horizontal scrolling at 320 and 375 px, the layout of the
// missing choices at 375 px with touch, and the native submit by Enter in a field with the focus after the answer.
// The rest of focus, status regions, retries and the lock of the form is asserted in
// apps/store/src/checkout/CheckoutPage.test.tsx.

const PRODUCT = "Buty trailowe Norvane Hala 500";
const LOAD_FAILED = "Nie udało się wczytać kasy";

/** A gate a test opens when it wants the held request to go on. */
function gate(): { opened: Promise<void>; open: () => void } {
  let open!: () => void;
  const opened = new Promise<void>((resolve) => {
    open = resolve;
  });
  return { opened, open };
}

const failure = (route: Route) => route.fulfill({ status: 500, contentType: "application/json", body: "{}" });

/**
 * Opens the checkout with the first read of `url` failed. The reads after that (the retries; `/auth/session` is also
 * read by the header, which is why the first read is not counted but the moment the failure is shown) are held until
 * the returned `release()` and then go on to the server (`success`) or fail again.
 */
async function openFailedCheckout(page: Page, url: string, outcome: "success" | "failure") {
  const held = gate();
  let armed = false;
  let requests = 0;
  await page.route(url, async (route) => {
    if (!armed) return failure(route);
    requests++;
    await held.opened;
    return outcome === "success" ? route.continue() : failure(route);
  });
  await page.goto("/checkout");
  await expect(loadFailure(page)).toBeVisible();
  armed = true;
  return { release: held.open, requests: () => requests };
}

/** Two frames of the browser after a key was pressed: what a handler would have sent has been sent by now. */
const settle = (page: Page) =>
  page.evaluate(() => new Promise<void>((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve()))));

const statusRegion = (page: Page) => page.getByTestId("checkout-status");
const retryButton = (page: Page) => page.getByRole("button", { name: "Spróbuj ponownie" });
const loadFailure = (page: Page) => page.getByRole("alert").filter({ hasText: LOAD_FAILED });

for (const width of [320, 375]) {
  test.describe(`${width} px`, () => {
    test.use({ viewport: { width, height: 800 } });

    test("the retry and its status text cause no horizontal scrolling", async ({ page }) => {
      const reads = await openFailedCheckout(page, "**/api/cart", "failure");
      const overflows = () => page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth);
      expect(await overflows()).toBe(false);

      await retryButton(page).focus();
      await page.keyboard.press("Enter");
      await expect(statusRegion(page)).toHaveText("Wczytywanie…");
      expect(await overflows()).toBe(false);

      reads.release();
      await expect(loadFailure(page)).toBeVisible();
      expect(await overflows()).toBe(false);
    });
  });
}

// The test answers every held order with an error itself, so these tests place no order and take no stock.

const ORDER_BUTTON = "Zamawiam z obowiązkiem zapłaty";
const PLACING = "Składamy zamówienie…";
/** The message of an uncertain result (the server answers 500: the order may have been placed). */
const UNCERTAIN_RESULT = "Nie wiemy, czy zamówienie zostało złożone. „Spróbuj ponownie” wyśle to samo zamówienie: jeśli zostało złożone, nie złożymy go drugi raz.";

const orderButton = (page: Page) => page.getByRole("button", { name: ORDER_BUTTON });
const deliveryGroup = (page: Page) => page.getByRole("group", { name: "Sposób dostawy" });
const providerGroup = (page: Page) => page.getByRole("radiogroup", { name: "Sposób płatności" });
const deliveryOption = (page: Page, name: string) => deliveryGroup(page).getByRole("radio", { name: new RegExp(`^${name}`) });
const orderFailure = (page: Page) => page.getByRole("alert").filter({ hasText: UNCERTAIN_RESULT });
const overflows = (page: Page) => page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth);

/** A guest's cart with one pair of the shoes, then the checkout with the form empty. */
async function openGuestCheckout(page: Page) {
  await page.goto("/");
  const tile = tileNamed(page, PRODUCT);
  await expect(tile).toBeVisible();
  await addVariantOf(page, tile, 1);
  await page.goto("/checkout");
  await expect(page.getByLabel("E-mail")).toBeVisible();
}

/** The whole form of a guest, the standard delivery, the fast transfer and a code typed in but not applied. */
async function fillGuestCheckout(page: Page) {
  await page.getByLabel("E-mail").fill(`e2e-blokada+${Date.now()}@example.com`);
  await page.getByLabel("Imię i nazwisko").fill("Anna Testowa");
  await fillAddress(page);
  await chooseDelivery(page);
  await chooseProvider(page, "Szybki przelew (demo)");
  await page.getByLabel("Kod rabatowy").fill("LATO15");
}

/**
 * Holds every POST /api/checkout until `release(answer)`, which then answers it without the server: no order is placed.
 * `posts()` counts the POSTs that left the page.
 */
async function holdOrders(page: Page) {
  const held = gate();
  let answer: (route: Route) => Promise<void> = failure;
  let posts = 0;
  await page.route("**/api/checkout", async (route) => {
    if (route.request().method() !== "POST") return route.continue();
    posts++;
    await held.opened;
    await answer(route);
  });
  return {
    release: (respond: (route: Route) => Promise<void>) => {
      answer = respond;
      held.open();
    },
    posts: () => posts,
  };
}

// The native submit of the form by Enter in a field, which the Vitest tests replace with a synthetic submit event.
test("an order sent with Enter from „Miejscowość” puts the focus on the message of an uncertain result also when Tab moved it during the request", async ({ page }) => {
  await openGuestCheckout(page);
  await fillGuestCheckout(page);
  const orders = await holdOrders(page);

  await page.getByLabel("Miejscowość").focus();
  await page.keyboard.press("Enter");
  await expect.poll(orders.posts).toBe(1);
  await expect(page.getByLabel("Miejscowość")).toBeFocused();
  await page.keyboard.press("Tab");
  await expect(page.getByLabel("Miejscowość")).not.toBeFocused();

  orders.release(failure);
  await expect(orderFailure(page)).toBeFocused();
  expect(orders.posts()).toBe(1);
});

test.describe("375 px with touch", () => {
  test.use({ viewport: { width: 375, height: 800 }, hasTouch: true });

  test("an empty form with two delivery methods shows both missing choices with one tap, the focus on the first method in view, and orders nothing", async ({ page }) => {
    await openGuestCheckout(page);
    const orders = await holdOrders(page);
    await expect(deliveryGroup(page).getByRole("radio")).toHaveCount(2);

    await orderButton(page).tap();
    const deliveryMessage = deliveryGroup(page).getByText("Wybierz sposób dostawy.");
    const providerMessage = providerGroup(page).getByText("Wybierz sposób płatności.");
    await expect(deliveryMessage).toBeVisible();
    await expect(providerMessage).toBeVisible();
    await expect(deliveryGroup(page)).toHaveAttribute("aria-invalid", "true");
    await expect(deliveryGroup(page)).toHaveAttribute("aria-describedby", (await deliveryMessage.getAttribute("id")) ?? "");
    await expect(providerGroup(page)).toHaveAttribute("aria-invalid", "true");
    await expect(providerGroup(page)).toHaveAttribute("aria-describedby", (await providerMessage.getAttribute("id")) ?? "");
    await expect(deliveryOption(page, "Kurier standardowy")).toBeFocused();
    await expect(deliveryOption(page, "Kurier standardowy")).toBeInViewport();
    await settle(page);
    expect(orders.posts()).toBe(0);
  });
});

for (const width of [320, 375]) {
  test.describe(`${width} px, placing the order`, () => {
    test.use({ viewport: { width, height: 800 } });

    test("the text of the order being placed and both messages of the choices cause no horizontal scrolling", async ({ page }) => {
      await openGuestCheckout(page);
      const orders = await holdOrders(page);

      await orderButton(page).click();
      await expect(deliveryGroup(page).getByText("Wybierz sposób dostawy.")).toBeVisible();
      await expect(providerGroup(page).getByText("Wybierz sposób płatności.")).toBeVisible();
      expect(await overflows(page)).toBe(false);

      await fillGuestCheckout(page);
      await orderButton(page).click();
      await expect(statusRegion(page)).toHaveText(PLACING);
      expect(await overflows(page)).toBe(false);

      orders.release(failure);
      await expect(orderFailure(page)).toBeVisible();
      expect(await overflows(page)).toBe(false);
    });
  });
}
