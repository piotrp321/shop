import { expect, test, type Page } from "@playwright/test";
import { staff } from "../support/accounts";
import { createDraftInPanel, newProduct, publishInPanel, receiveStockInPanel, unpublishInPanel } from "../support/catalog-admin";
import { gridTiles } from "../support/listing";
import { openMenuItem } from "../support/panel-menu";
import { changePriceInPanel, formatPln, normalize } from "../support/price-change";
import { productHref } from "../support/product-path";
import { endActivePromotionsOf, offerOf, PanelToken, promotionDetails, toasts, warsawLocal } from "../support/promotions";
import { loginStaff, waitForBearerToken } from "../support/staff-login";
import { urls } from "../support/urls";

// The promotion reaches the store through the boundary message of the worker (PromotionPricesChanged purges the product
// in Varnish): the page and the list show it within this time after it was saved.
const STORE_PROMOTION_WAIT_MS = 70_000;
// The product is new in every run: the Omnibus price is the lowest price of the 30 days before the promotion, so a
// product that an earlier run had promoted would show no discount (R7, R8) and a rerun would fail. A new product has
// a history of its own: the price set below and nothing else. It is the newest of its category, so the list sorted by
// the newest first has it on its first page.
const LIST_PATH = "/fitness/trening?sort=najnowsze";
const LIST_HEADING = "Trening";
const PROMOTION_NAME = "E2E promocja elektrolitów";
const DAY_MS = 86_400_000;

const omnibusText = (grosze: number) => `Najniższa cena z 30 dni przed obniżką: ${formatPln(grosze)}`;

/** What the store shows of the price of the product: the price, whether it has the badge and the Omnibus line. */
async function noticeOf(scope: ReturnType<Page["locator"]>) {
  const badge = scope.getByTestId("promotion-badge");
  const omnibus = scope.getByTestId("omnibus");
  return {
    price: normalize(await scope.getByTestId("price").first().innerText()),
    badge: (await badge.count()) > 0,
    omnibus: (await omnibus.count()) > 0 ? normalize(await omnibus.first().innerText()) : null,
  };
}

const productPageNotice = async (store: Page, path: string) => {
  await store.goto(path);
  return noticeOf(store.getByRole("main"));
};

const listNotice = async (store: Page, productName: string) => {
  await store.reload();
  return noticeOf(gridTiles(store).filter({ has: store.getByRole("heading", { level: 2, name: productName, exact: true }) }));
};

test("a promotion created in the panel shows on the product page and on the list with the Omnibus price", async ({ page, context, browser, request }) => {
  test.setTimeout(2 * STORE_PROMOTION_WAIT_MS + 240_000);
  const product = newProduct("Promocja");
  const PRODUCT_NAME = product.name;

  const pendingToken = waitForBearerToken(page);
  await loginStaff(page, staff.marketing);
  const token = await PanelToken.from(pendingToken);

  // marketing creates and publishes the product, admin gives it a price and stock (the same steps as the catalog tests).
  const saved = await createDraftInPanel(page, product);
  const productAddress = productHref(saved);
  try {
    await publishInPanel(page);
    const adminContext = await browser.newContext({ locale: "pl-PL", baseURL: urls.store });
    try {
      const adminPage = await adminContext.newPage();
      await changePriceInPanel(adminPage, PRODUCT_NAME);
      await receiveStockInPanel(adminPage, PRODUCT_NAME, product.variantValue, 5);
    } finally {
      await adminContext.close();
    }

    // The store before the promotion: the product is on sale, without a promotion.
    const store = await context.newPage();
    await expect
      .poll(
        async () => {
          await store.goto(productAddress);
          return (await store.getByRole("main").getByTestId("price").count()) > 0;
        },
        { message: "the new product did not show a price within 70 s", timeout: STORE_PROMOTION_WAIT_MS, intervals: [1_000] },
      )
      .toBe(true);
    expect((await productPageNotice(store, productAddress)).badge, "a new product has no promotion").toBe(false);
    await store.goto(LIST_PATH);
    await expect(store.getByRole("heading", { level: 1, name: LIST_HEADING })).toBeVisible();

    // The marketing staff member plans a promotion from now on the whole product.
    await openMenuItem(page, "Promocje");
    await page.getByTestId("add-promotion").click();
    await page.getByTestId("name-input").fill(PROMOTION_NAME);
    await page.getByTestId("value-input").fill("20");
    await page.getByTestId("start-now").click();
    await page.getByTestId("ends-input").fill(warsawLocal(Date.now() + DAY_MS));
    await page.getByTestId("open-picker").click();
    await page.getByTestId("picker-search").fill(PRODUCT_NAME);
    // Exactly the two variants of the product: the (debounced) search has been applied.
    await expect(page.getByTestId("picker-row"), "the search narrows the picker to the one variant of the product").toHaveCount(1);
    await page.getByTestId("add-product").click();
    await expect(page.getByTestId("variant-row")).toHaveCount(1);
    await page.getByTestId("save").click();
    await expect(toasts(page).getByText("Promocja zapisana."), "the promotion was rejected (conflict, validation or API error)").toBeVisible();
    const savedAt = Date.now();

    // The panel moves to the page of the new promotion after the save (the route is replaced without waiting), and the
    // toast is in the region of the live announcements.
    await expect(page).toHaveURL(/\/promotions\/[0-9a-f-]{36}$/);
    const id = new URL(page.url()).pathname.split("/").pop() ?? "";
    const promotion = await promotionDetails(request, await token.fresh(page), id);
    const productId = promotion.variants[0]?.productId;
    if (productId === null || productId === undefined) throw new Error("the promotion has no variant of a known product");

    // The API reads the price at the time of the request: the promotion is in force within a couple of seconds.
    await expect
      .poll(async () => (await offerOf(request, productId)).fromPromotion, { message: "the offer did not get the promotion within 20 s", timeout: 20_000, intervals: [500] })
      .not.toBeNull();
    const offer = await offerOf(request, productId);
    const regular = offer.variants[0]?.regularGross;
    const lowestPrior = offer.fromPromotion?.lowestPriorGross;
    if (offer.fromGross === null || regular === null || regular === undefined || lowestPrior === null || lowestPrior === undefined) {
      throw new Error(`the offer has no promotional price or Omnibus price: ${JSON.stringify(offer)}`);
    }
    expect(offer.fromGross, "the promotional price is below the catalog price").toBeLessThan(regular);
    // Read from the API, not a constant: the Omnibus price is what the product has had before.
    const expected = { price: formatPln(offer.fromGross), badge: true, omnibus: omnibusText(lowestPrior) };

    const remaining = () => Math.max(1, STORE_PROMOTION_WAIT_MS - (Date.now() - savedAt));
    await expect
      .poll(() => productPageNotice(store, productAddress), { message: `the product page did not show the promotion ${JSON.stringify(expected)} within 70 s`, timeout: remaining(), intervals: [1_000] })
      .toEqual(expected);
    await store.goto(LIST_PATH);
    await expect
      .poll(() => listNotice(store, PRODUCT_NAME), { message: `the list did not show the promotion ${JSON.stringify(expected)} for "${PRODUCT_NAME}" within 70 s`, timeout: remaining(), intervals: [1_000] })
      .toEqual(expected);
  } finally {
    // The promotion ends and the product leaves the shop, so the stack is as it was (products cannot be deleted).
    await endActivePromotionsOf(request, await token.fresh(page), PRODUCT_NAME);
    await page.goto(`${urls.admin}/products/${saved.id}/edit`);
    await unpublishInPanel(page);
  }
});
