import { expect, test, type APIRequestContext, type Locator, type Page } from "@playwright/test";
import { staff } from "../support/accounts";
import { readToken, removeTestCategories, SLUG_PREFIX, testCategorySlugs } from "../support/categories";
import { createDraftInPanel, newProduct, publishInPanel, receiveStockInPanel, unpublishInPanel } from "../support/catalog-admin";
import { viewports } from "../support/panel-layout";
import { openMenuItem } from "../support/panel-menu";
import { closePanelContexts, go, newPanelPage, signInPanelRoles } from "../support/panel-states";
import { toasts } from "../support/promotions";
import { changePriceInPanel, formatPln, normalize } from "../support/price-change";
import { productHref } from "../support/product-path";
import { loginStaff, waitForBearerToken } from "../support/staff-login";
import { urls } from "../support/urls";

// A change of the product is handled (outbox, RabbitMQ, index, purge of Varnish) within this time; the store page and
// the panel are compared after it at the latest.
const EVENT_WAIT_MS = 20_000;
const RECEIVED_QUANTITY = 10;

type StorePage = { status: number; heading: string | null; price: string | null; level: string | null; photoLoaded: boolean };

/** What a visitor sees at the address of the product (a redirect to its current address is followed): the status, and on a 200 the name, the price, the level and the photo. */
async function visit(page: Page, path: string): Promise<StorePage> {
  const response = await page.goto(path);
  const status = response?.status() ?? 0;
  if (status !== 200) return { status, heading: null, price: null, level: null, photoLoaded: false };
  const text = async (testId: string) => ((await page.getByTestId(testId).count()) === 0 ? null : normalize(await page.getByTestId(testId).first().innerText()));
  const photo = page.getByRole("main").locator("img").first();
  return {
    status,
    heading: await page.getByRole("heading", { level: 1 }).innerText(),
    price: await text("price"),
    level: await text("availability"),
    photoLoaded: (await photo.count()) > 0 && (await photo.evaluate((img: HTMLImageElement) => img.complete && img.naturalWidth > 0)),
  };
}

/** Visits the address until the page satisfies the condition; the message names what was missing. */
async function expectStorePage(page: Page, path: string, message: string, accepted: (seen: StorePage) => boolean): Promise<StorePage> {
  let last: StorePage | undefined;
  try {
    await expect
      .poll(
        async () => {
          last = await visit(page, path);
          return accepted(last);
        },
        { message, timeout: EVENT_WAIT_MS, intervals: [1_000] },
      )
      .toBe(true);
  } catch (error) {
    throw new Error(`${message} within 20 s (last seen: ${JSON.stringify(last)})`, { cause: error });
  }
  return last as StorePage;
}

// Through the HTML cache of the store (Varnish), like a visitor in the cluster.
const getStatus = async (request: APIRequestContext, path: string) => (await request.get(`${urls.storeCache}${path}`)).status();

test("marketing creates and publishes a product, admin prices it and receives stock; it is edited and withdrawn", async ({ page, browser }) => {
  test.setTimeout(6 * EVENT_WAIT_MS + 180_000);
  const product = newProduct("Pelny obieg");

  // marketing: a draft with a photo and a variant, then its publication.
  await loginStaff(page, staff.marketing);
  const saved = await createDraftInPanel(page, product);
  const path = productHref(saved);
  await expect(page.getByTestId("image-alt"), "the alt text of the photo starts as the name of the product").toHaveValue(product.name);
  expect((await page.context().request.get(path)).status(), "a draft is not on sale").toBe(404);
  await publishInPanel(page);

  // admin: the price of the only variant, then a stock receipt.
  const adminContext = await browser.newContext({ locale: "pl-PL", baseURL: urls.store });
  const adminPage = await adminContext.newPage();
  let priceText: string;
  try {
    const change = await changePriceInPanel(adminPage, product.name);
    priceText = formatPln(change.after);
    await receiveStockInPanel(adminPage, product.name, product.variantValue, RECEIVED_QUANTITY);
  } finally {
    await adminContext.close();
  }

  // the product page: name, photo, price and level of the product.
  const store = await page.context().newPage();
  const seen = await expectStorePage(store, path, `the product page did not show the name, the photo, ${priceText} and "Dostępny"`, (page) => page.status === 200 && page.heading === product.name && page.photoLoaded && page.price === priceText && page.level === "Dostępny");
  expect(seen.heading).toBe(product.name);
  await expect(store.getByRole("img", { name: product.name }).first()).toBeVisible();

  // marketing renames it: the new name shows on the page; the address follows the name (the slug is worked out of it), the
  // number stays, and the old address redirects to the new one.
  const renamed = `${product.name} nowa nazwa`;
  await page.getByTestId("name").fill(renamed);
  await page.getByTestId("save").click();
  await expect(page.locator("section[aria-live=polite]").getByText("Produkt zapisany.", { exact: true }), "the save is announced in a toast").toBeVisible();
  await expect(page.getByRole("region", { name: "Zapis formularza" }), "the save bar goes away after the save").toHaveCount(0);
  await expect(page.getByRole("heading", { level: 1 }), "the focus is on the heading after the save").toBeFocused();
  await expect(page.getByTestId("form-error")).toHaveCount(0);
  await expect(page.getByTestId("slug"), "the product has no slug field: the address is worked out of the name").toHaveCount(0);
  await expectStorePage(store, path, `the product page did not show the new name "${renamed}"`, (page) => page.status === 200 && page.heading === renamed);
  expect(store.url(), "the old address redirected to the address of the new name").toBe(`${urls.store}/p${saved.publicId}-${saved.slug}-nowa-nazwa`);

  // marketing withdraws it: the page is a 404.
  await unpublishInPanel(page);
  await expectStorePage(store, path, "the withdrawn product page was not a 404", (page) => page.status === 404);
});

test("an address visited before the publication is a 404 and shows the product page after it", async ({ page, request }) => {
  test.setTimeout(3 * EVENT_WAIT_MS + 120_000);
  const product = newProduct("Cache");

  await loginStaff(page, staff.marketing);
  const path = productHref(await createDraftInPanel(page, product));

  // The 404 is visited twice, so the second answer may come from the cache of the API in Varnish (the 404 page itself
  // is never cached).
  expect(await getStatus(request, path)).toBe(404);
  expect(await getStatus(request, path)).toBe(404);

  await publishInPanel(page);
  await expect
    .poll(() => getStatus(request, path), {
      message: "the product page stayed a 404 for 20 s after the publication (the cached 404 was not invalidated)",
      timeout: EVENT_WAIT_MS,
      intervals: [250],
    })
    .toBe(200);
  const html = await (await request.get(`${urls.storeCache}${path}`)).text();
  expect(html).toContain(product.name);

  // Take the product off the shop again: products cannot be deleted, a published one would stay in the catalog.
  await unpublishInPanel(page);
  await expect
    .poll(() => getStatus(request, path), { message: "the withdrawn product page was not a 404 within 20 s", timeout: EVENT_WAIT_MS, intervals: [250] })
    .toBe(404);
});

type PanelCategory = { id: string; slug: string; path: string; version: number; children?: PanelCategory[] };

/** A category of the panel tree by its path (a fixed path of the demo catalog), or the failure naming the path. */
async function panelCategoryByPath(request: APIRequestContext, headers: Record<string, string>, path: string): Promise<PanelCategory> {
  const response = await request.get(`${urls.api}/api/v1/admin/categories`, { headers });
  expect(response.status(), await response.text()).toBe(200);
  const stack = (await response.json()) as PanelCategory[];
  for (let node = stack.pop(); node !== undefined; node = stack.pop()) {
    if (node.path === path) return node;
    stack.push(...(node.children ?? []));
  }
  throw new Error(`the panel tree has no category "${path}"`);
}

test("an old category address follows the renamed category: 308 to the new address with the query, an unknown address is 404", async ({ page, request }) => {
  test.setTimeout(8 * EVENT_WAIT_MS + 60_000);
  const bearer = waitForBearerToken(page);
  await loginStaff(page, staff.marketing);
  const headers = { Authorization: `Bearer ${await bearer}` };

  // A category of its own on the 4th level, below a leaf of the demo tree: the menu shows 3 levels, the sections of the
  // home page and the footer only the roots, so no other test sees it, and the demo slugs stay as they are.
  const parent = await panelCategoryByPath(request, headers, "bieganie/buty/szosowe");
  const suffix = Date.now().toString(36);
  const oldSlug = `e2e-stara-${suffix}`;
  const newSlug = `e2e-nowa-${suffix}`;
  const oldPath = `${parent.path}/${oldSlug}`;
  const newPath = `${parent.path}/${newSlug}`;
  const query = "?sort=cena-malejaco&o=Kolor%3Aczarny&o=Rozmiar%3A42";

  const created = await request.post(`${urls.api}/api/v1/admin/categories`, { headers, data: { name: `E2E kategoria ${suffix}`, slug: oldSlug, parentId: parent.id } });
  expect(created.status(), await created.text()).toBe(201);
  let category = (await created.json()) as { id: string; version: number };
  let deleted = false;
  const locationOf = async (address: string) => {
    const response = await request.get(`${urls.store}${address}`, { maxRedirects: 0 });
    const header = response.headers().location;
    const target = header === undefined ? null : new URL(header, urls.store);
    return { status: response.status(), location: target === null ? null : target.pathname + target.search };
  };

  try {
    expect(await locationOf(`/${parent.path}/${oldSlug}-nigdy`), "an address that was never a category is a 404, not a redirect").toMatchObject({ status: 404 });

    // Wait until the store has the new category in its tree. A 308 after the change of the slug proves a fresh tree only
    // if the tree before it had the old slug: on a tree from before the creation the old address is outside it, the
    // redirect (read after the change) leads to the new one, and the new one is outside that stale tree as well.
    await expect
      .poll(async () => (await locationOf(`/${oldPath}`)).status, { message: `the new category /${oldPath} was not in the tree of the store within 20 s`, timeout: EVENT_WAIT_MS, intervals: [500] })
      .toBe(200);

    const revised = await request.put(`${urls.api}/api/v1/admin/categories/${category.id}`, {
      headers,
      data: { name: `E2E kategoria ${suffix}`, slug: newSlug, version: category.version },
    });
    expect(revised.status(), await revised.text()).toBe(200);
    category = (await revised.json()) as { id: string; version: number };

    // The change reaches the store through the outbox and the purge of the tag `catalog` in Varnish.
    // Until then the tree still has the old slug (200); the 308 means that the store reads the tree after the change.
    await expect
      .poll(() => locationOf(`/${oldPath}/2${query}`), { message: `the old address did not redirect to /${newPath} with the query within 20 s`, timeout: EVENT_WAIT_MS, intervals: [500] })
      .toEqual({ status: 308, location: `/${newPath}/2${query}` });

    // The new address is the page of the category; the name and the breadcrumbs show it.
    const target = await page.goto(`/${oldPath}?sort=nazwa`);
    expect(page.url(), "the browser follows the redirect to the new address").toBe(`${urls.store}/${newPath}?sort=nazwa`);
    expect(target?.status()).toBe(200);
    await expect(page.getByRole("heading", { level: 1, name: `E2E kategoria ${suffix}` })).toBeVisible();

    // A deleted category takes its old addresses with it.
    const removed = await request.delete(`${urls.api}/api/v1/admin/categories/${category.id}?version=${category.version}`, { headers });
    expect(removed.status(), await removed.text()).toBe(204);
    deleted = true;
    await expect
      .poll(() => locationOf(`/${oldPath}${query}`), { message: "the old address of the deleted category was not a 404 within 20 s", timeout: EVENT_WAIT_MS, intervals: [500] })
      .toMatchObject({ status: 404 });
    // The new address is a 404 once the store has the tree without the category (until then the tree still lists it).
    await expect
      .poll(async () => (await locationOf(`/${newPath}`)).status, { message: `the address /${newPath} of the deleted category was not a 404 within 20 s`, timeout: EVENT_WAIT_MS, intervals: [500] })
      .toBe(404);
  } finally {
    if (!deleted) {
      await request.delete(`${urls.api}/api/v1/admin/categories/${category.id}?version=${category.version}`, { headers });
    }
  }
});

// The category screen (docs/features/admin-features/spec.md, „Kategorie”). The tests make categories of their own, all
// with the slug prefix of `support/categories.ts`, and remove them at the end: the demo categories are not changed, so the
// tree of the store is as it was for the files that run after this one.
test.describe("categories screen", () => {
  const suffix = Date.now().toString(36);
  const rootName = `Zz E2E Kategorie ${suffix}`;
  const rootSlug = `${SLUG_PREFIX}${suffix}`;

  test.beforeAll(async ({ browser }) => {
    test.setTimeout(120_000);
    await signInPanelRoles(browser, ["admin"]);
  });

  test.afterAll(async () => {
    test.setTimeout(60_000);
    try {
      const page = await newPanelPage("admin", viewports.desktop);
      try {
        await removeTestCategories(page.context().request, await readToken(page));
      } finally {
        await page.close();
      }
    } finally {
      await closePanelContexts();
    }
  });

  // A node is named by its name, its slug and its count: the name followed by a space (a longer name that starts with it is another node).
  const treeItem = (page: Page, name: string) => page.getByRole("treeitem", { name: new RegExp(`^${name} `) });
  const toast = (page: Page) => toasts(page);

  /** Fills the window of a category (Nazwa and Slug) and presses its button. */
  async function submitCategory(page: Page, windowName: string, name: string | null, slug: string | null, button: string) {
    const window = page.getByRole("dialog", { name: windowName });
    await expect(window).toBeVisible();
    if (name !== null) await window.getByLabel("Nazwa").fill(name);
    if (slug !== null) await window.getByLabel("Slug").fill(slug);
    await window.getByRole("button", { name: button, exact: true }).click();
  }

  test("admin adds, renames, moves and deletes categories, and an error is said where it belongs", async () => {
    test.setTimeout(180_000);
    const alfa = `Alfa ${suffix}`;
    const beta = `Beta ${suffix}`;
    const page = await newPanelPage("admin", viewports.desktop);
    try {
      await go(page, "/");
      await openMenuItem(page, "Kategorie", "Katalog");
      await expect(page.getByRole("heading", { level: 1, name: "Kategorie" })).toBeVisible();
      const tree = page.getByRole("tree", { name: "Drzewo kategorii" });
      await expect(tree.getByRole("treeitem", { name: /^Turystyka turystyka / }), "the tree of the demo data, with the count").toBeVisible();
      await expect(tree.getByRole("treeitem", { name: /^Turystyka turystyka / }).getByTestId("category-count")).toHaveText(/^(\d+|ponad \d+)$/);

      // A root, then two subcategories of it.
      await page.getByTestId("add-category").click();
      // A slug of a route of the store is refused at the field of the slug; the window stays open and takes the right one.
      await submitCategory(page, "Dodaj kategorię", rootName, "szukaj", "Dodaj");
      const rootWindow = page.getByRole("dialog", { name: "Dodaj kategorię" });
      await expect(rootWindow.getByTestId("slug-error")).toBeVisible();
      await expect(rootWindow.getByLabel("Slug")).toBeFocused();
      await submitCategory(page, "Dodaj kategorię", null, rootSlug, "Dodaj");
      await expect(toast(page)).toContainText(`Dodano kategorię: ${rootName}`);
      await expect(treeItem(page, rootName)).toBeVisible();

      const subcategories: [string, string][] = [
        [alfa, `${rootSlug}-alfa`],
        [beta, `${rootSlug}-beta`],
      ];
      for (const [name, slug] of subcategories) {
        await treeItem(page, rootName).getByRole("button", { name: `Dodaj podkategorię: ${rootName}` }).click();
        await submitCategory(page, "Dodaj podkategorię", name, slug, "Dodaj");
        await expect(treeItem(page, name), "the parent is open, so the new subcategory is seen").toBeVisible();
        await expect(treeItem(page, name)).toHaveAttribute("aria-level", "2");
      }

      // Dragging by the handle (a browser drag, which jsdom has not): Beta before Alfa among the same siblings is saved at once.
      await treeItem(page, beta).getByTestId("drag-handle").dragTo(treeItem(page, alfa), { targetPosition: { x: 200, y: 4 } });
      await expect(toast(page)).toContainText(`Zmieniono kolejność: ${beta}`);
      await expect(treeItem(page, beta)).toHaveAttribute("aria-posinset", "1");
      await expect(treeItem(page, alfa)).toHaveAttribute("aria-posinset", "2");

      // A taken slug is said at the field of the slug, with the focus in it; nothing else changed.
      await treeItem(page, rootName).getByRole("button", { name: `Dodaj podkategorię: ${rootName}` }).click();
      const window = page.getByRole("dialog", { name: "Dodaj podkategorię" });
      await submitCategory(page, "Dodaj podkategorię", `Gamma ${suffix}`, `${rootSlug}-alfa`, "Dodaj");
      await expect(window.getByTestId("slug-error")).toBeVisible();
      await expect(window.getByLabel("Slug")).toBeFocused();
      await window.getByRole("button", { name: "Anuluj" }).click();
      await expect(window).toHaveCount(0);

      // A new name only: no note about the address; a new slug: the old address redirects.
      await treeItem(page, alfa).getByRole("button", { name: `Edytuj: ${alfa}` }).click();
      await expect(page.getByRole("dialog", { name: "Edytuj kategorię" }).getByLabel("Slug")).toHaveValue(`${rootSlug}-alfa`);
      await submitCategory(page, "Edytuj kategorię", `${alfa} nowa`, null, "Zapisz");
      await expect(toast(page)).toContainText(`Zapisano kategorię: ${alfa} nowa`);
      await expect(toast(page)).not.toContainText("przekierowuje");
      await treeItem(page, `${alfa} nowa`).getByRole("button", { name: `Edytuj: ${alfa} nowa` }).click();
      await submitCategory(page, "Edytuj kategorię", null, `${rootSlug}-alfa-2`, "Zapisz");
      await expect(toast(page)).toContainText("Stary adres przekierowuje na nowy.");

      // Move under the other subcategory, which makes the tree three levels deep.
      await treeItem(page, `${alfa} nowa`).getByRole("button", { name: `Więcej akcji: ${alfa} nowa` }).click();
      await page.getByRole("menuitem", { name: "Przenieś…" }).click();
      const moveWindow = page.getByRole("dialog", { name: `Przenieś kategorię ${alfa} nowa` });
      await moveWindow.getByRole("combobox", { name: "Kategoria nadrzędna" }).click();
      await expect(page.getByRole("option", { name: `${rootName} › ${alfa} nowa` }), "the category itself cannot be chosen").toHaveAttribute("aria-disabled", "true");
      await page.getByRole("option", { name: `${rootName} › ${beta}`, exact: true }).click();
      await moveWindow.getByRole("button", { name: "Przenieś", exact: true }).click();
      await expect(toast(page)).toContainText(`Przeniesiono kategorię: ${alfa} nowa. Stary adres przekierowuje na nowy.`);
      await expect(treeItem(page, `${alfa} nowa`)).toHaveAttribute("aria-level", "3");

      // A category with a subcategory is not deleted: the window says why and stays open.
      await treeItem(page, rootName).getByRole("button", { name: `Usuń: ${rootName}` }).click();
      const confirm = page.getByRole("alertdialog", { name: `Usunąć kategorię ${rootName}?` });
      await confirm.getByRole("button", { name: "Usuń kategorię" }).click();
      await expect(confirm.getByRole("alert")).not.toBeEmpty();
      await expect(confirm.getByRole("alert"), "the refusal is read: the focus is on it, not lost on the page").toBeFocused();
      await confirm.getByRole("button", { name: "Wróć" }).click();
      await expect(confirm).toHaveCount(0);

      // Empty categories are deleted, the deepest first.
      for (const name of [`${alfa} nowa`, beta, rootName]) {
        await treeItem(page, name).getByRole("button", { name: `Usuń: ${name}` }).click();
        await page.getByRole("alertdialog", { name: `Usunąć kategorię ${name}?` }).getByRole("button", { name: "Usuń kategorię" }).click();
        await expect(toast(page)).toContainText(`Usunięto kategorię: ${name}`);
        await expect(treeItem(page, name)).toHaveCount(0);
      }
      await expect(page.getByRole("heading", { level: 1, name: "Kategorie" }), "the focus of a deleted row is on the heading").toBeFocused();
      expect(await testCategorySlugs(page.context().request, await readToken(page)), "nothing of the test is left").toEqual([]);
    } finally {
      await page.close();
    }
  });
});

// PRODUCT-DATA: the brand, the description, the parameters of a product and the codes of its variants (docs/features/product-data/spec.md,
// criterion 9). The panel sends them as they are in the draft, and only the comparison of „Sprawdź stan” after a save without
// an answer goes through its copy of the rule of texts of the API (T1–T3, and the capitals of the SKU). The copy and the API
// can differ (the classes of characters of PCRE and of JavaScript do), and this is the one test that puts the two side by
// side: a save that reaches the API, an answer the browser never gets, and the check that must find the saved product equal
// to the form.
test.describe("the brand, the description, the parameters of a product and the codes of its variants", () => {
  const MATCHES = "Stan na serwerze odpowiada formularzowi.";
  const LINE_FEED: [string, string] = ["U+000A", "\n"];

  /** The characters the API trims from the ends of a text (T2) that a one-line field can hold: the list of criterion 9b. */
  const EDGE_CHARACTERS: [string, string][] = [
    ["a space", " "],
    ["U+00A0", "\u{A0}"],
    ["U+2003", "\u{2003}"],
    ["U+202F", "\u{202F}"],
    ["U+3000", "\u{3000}"],
    ["U+180E", "\u{180E}"],
    ["U+200B", "\u{200B}"],
    ["U+2060", "\u{2060}"],
    ["U+FEFF", "\u{FEFF}"],
    ["U+00AD", "\u{AD}"],
  ];
  const ENGLAND = "\u{1F3F4}\u{E0067}\u{E0062}\u{E0065}\u{E006E}\u{E0067}\u{E007F}";

  // The SKU is unique among all the variants: one per run, so a rerun on the same stack never meets the code of an earlier one.
  const RUN = `${Date.now().toString(36)}${Math.random().toString(36).slice(2, 6)}`;
  const SKU_TYPED = `zz-e2e-${RUN}/a_1.b`;
  const SKU_STORED = SKU_TYPED.toUpperCase();
  // The field takes 14 characters, also when a test fills it: an EAN of 8 digits has room for the characters at both its edges.
  const EAN_SHORT = "59012344";

  /**
   * A field of the product form whose text the API normalizes (the fields of the comparison). `kept` is what the API stores
   * when the text has nothing to trim; `typed` what is typed when it differs (the SKU is typed in small letters and stored in
   * capitals); `edges` the characters trimmed from its ends; `inside` a text with characters that must stay inside it (a
   * code has none: its alphabet is closed).
   */
  type ContentField = { name: string; control: (page: Page) => Locator; kept: string; typed?: string; edges: [string, string][]; inside?: string };
  const FIELDS: ContentField[] = [
    { name: "brand", control: (page) => page.getByTestId("brand"), kept: "Marka", edges: EDGE_CHARACTERS, inside: `Ma\u{200B}rka \u{1F469}\u{200D}\u{1F4BB} ${ENGLAND}` },
    {
      name: "description",
      control: (page) => page.getByTestId("description"),
      kept: "Pierwszy akapit.\n\nDrugi akapit.",
      edges: [...EDGE_CHARACTERS, LINE_FEED],
      inside: `Opis \u{1F469}\u{200D}\u{1F4BB}\n\nZ\u{200B}drugim akapitem ${ENGLAND}`,
    },
    { name: "parameter name", control: (page) => page.getByTestId("parameter-name").first(), kept: "Waga", edges: EDGE_CHARACTERS, inside: `Wa\u{200B}ga \u{1F469}\u{200D}\u{1F4BB} ${ENGLAND}` },
    { name: "parameter value", control: (page) => page.getByTestId("parameter-value").first(), kept: "2 kg", edges: EDGE_CHARACTERS, inside: `2\u{200B} kg \u{1F469}\u{200D}\u{1F4BB} ${ENGLAND}` },
    { name: "SKU", control: (page) => page.getByTestId("variant-sku").first(), kept: SKU_STORED, typed: SKU_TYPED, edges: EDGE_CHARACTERS },
    { name: "EAN", control: (page) => page.getByTestId("variant-ean").first(), kept: EAN_SHORT, edges: EDGE_CHARACTERS },
  ];
  /** What the staff member types into the field, without the characters at its edges. */
  const typedOf = (field: ContentField): string => field.typed ?? field.kept;

  const PRODUCT_API = (id: string) => `**/api/v1/admin/products/${id}`;

  /** Fills every field of the list with its text, as given; the typed text goes to the field untouched. */
  async function fill(page: Page, texts: Map<ContentField, string>): Promise<void> {
    for (const [field, text] of texts) await field.control(page).fill(text);
  }

  /**
   * The save that the API does and the browser never hears of: the PUT goes to the API, its answer is thrown away. Returns the
   * statuses of the answers of the API, which the caller checks to prove the save reached it and was not refused.
   */
  async function loseAnswersOfSaves(page: Page, id: string): Promise<number[]> {
    const statuses: number[] = [];
    await page.route(PRODUCT_API(id), async (route) => {
      if (route.request().method() !== "PUT") {
        await route.fallback();
        return;
      }
      const response = await route.fetch();
      statuses.push(response.status());
      await route.abort("failed");
    });
    return statuses;
  }

  /** Saves what the form holds, the answer is lost, and „Sprawdź stan” must find the server equal to the form. */
  async function saveAndCheck(page: Page, statuses: number[], texts: Map<ContentField, string>, expected: Map<ContentField, string>, what: string): Promise<void> {
    const before = statuses.length;
    await fill(page, texts);
    await page.getByTestId("save").click();
    await expect(page.getByTestId("unknown-result"), `${what}: the form does not know whether the save was done`).toBeVisible();
    expect(statuses.length, `${what}: the save reached the API`).toBe(before + 1);
    expect(statuses.at(-1), `${what}: the API accepted the save (a 409 here means the form kept a stale version)`).toBe(200);

    await page.getByTestId("check-state").click();
    await expect(page.getByTestId("safety-status"), `${what}: „Sprawdź stan” says the server equals the form`).toHaveText(MATCHES);
    for (const [field, text] of expected) {
      await expect(field.control(page), `${what}: the ${field.name} is the text the API stored`).toHaveValue(text);
    }
    await expect(page.getByTestId("unknown-result")).toHaveCount(0);
  }

  test("a save the server did, whose answer is lost, is recognized by „Sprawdź stan” for every character the API trims, in the brand, the description and the parameters", async ({ page }) => {
    test.setTimeout(10 * 60_000);
    await loginStaff(page, staff.marketing);
    const { id } = await createDraftInPanel(page, newProduct("Sprawdz stan"));
    await page.getByTestId("add-parameter").click();
    await expect(page.getByTestId("parameter-row")).toHaveCount(1);
    const statuses = await loseAnswersOfSaves(page, id);

    // Every field holds the character at both its edges; the API stores the text without them.
    for (const edge of new Map([...FIELDS.flatMap((field) => field.edges)]).entries()) {
      const [label, character] = edge;
      const typed = new Map(FIELDS.map((field) => [field, field.edges.some(([, candidate]) => candidate === character) ? `${character}${typedOf(field)}${character}` : typedOf(field)] as const));
      await saveAndCheck(page, statuses, typed, new Map(FIELDS.map((field) => [field, field.kept] as const)), `the edges of ${label}`);
    }

    // The characters trimmed from the edge are the same mixed with spaces and the ones inside the text stay (a code has none inside).
    await saveAndCheck(
      page,
      statuses,
      new Map(FIELDS.map((field) => [field, ` \u{200B}${field.inside ?? typedOf(field)}\u{A0} `] as const)),
      new Map(FIELDS.map((field) => [field, field.inside ?? field.kept] as const)),
      "U+200B between letters, U+200D in an emoji and the tags of a flag at the end",
    );

    // A code without a visible character is no code (T3), and the server then has none.
    for (const field of FIELDS.filter((candidate) => candidate.name === "SKU" || candidate.name === "EAN")) {
      for (const [label, text] of [
        ["only white space", " \u{A0}\u{3000} \u{2003}"],
        ["only zero width characters", "\u{200B}\u{2060}\u{FEFF}\u{AD}"],
        ["only U+200D", "\u{200D}"],
      ] as const) {
        await saveAndCheck(page, statuses, new Map([[field, text]]), new Map([[field, ""]]), `a ${field.name} of ${label}`);
        await saveAndCheck(page, statuses, new Map([[field, typedOf(field)]]), new Map([[field, field.kept]]), `the ${field.name} after ${label}`);
      }
    }

    // A description without a visible character is no description (T3): only white space, only U+200D.
    const description = FIELDS[1]!;
    for (const [label, text] of [
      ["only white space", " \u{A0}\u{3000} \n \u{2003}"],
      ["only U+200D", "\u{200D}"],
    ] as const) {
      await saveAndCheck(page, statuses, new Map([[description, description.kept]]), new Map([[description, description.kept]]), `the description before ${label}`);
      await saveAndCheck(page, statuses, new Map([[description, text]]), new Map([[description, ""]]), `a description of ${label}`);
    }

    // The form is still the one of the product: the next save, whose answer arrives, is not refused.
    await page.unroute(PRODUCT_API(id));
    await FIELDS[0]!.control(page).fill("Koniec");
    await page.getByTestId("save").click();
    await expect(toasts(page).getByText("Produkt zapisany.", { exact: true })).toBeVisible();
    await expect(page.getByTestId("form-error")).toHaveCount(0);
  });

  test("a new row of the variants with codes and no identifier, whose save is lost, is recognized by „Sprawdź stan” too", async ({ page }) => {
    test.setTimeout(3 * 60_000);
    await loginStaff(page, staff.marketing);
    const { id } = await createDraftInPanel(page, newProduct("Nowy wiersz"));
    const statuses = await loseAnswersOfSaves(page, id);

    await page.getByTestId("add-variant").click();
    await expect(page.getByTestId("variant-row")).toHaveCount(2);
    await page.getByTestId("variant-value").nth(1).fill("biały");
    await page.getByTestId("variant-sku").nth(1).fill(`\u{A0}zz-e2e-${RUN}/row2\u{200B}`);
    await page.getByTestId("variant-ean").nth(1).fill("\u{3000}59012344\u{FEFF}");
    await page.getByTestId("save").click();
    await expect(page.getByTestId("unknown-result")).toBeVisible();
    expect(statuses.at(-1), "the API accepted the save").toBe(200);

    await page.getByTestId("check-state").click();

    await expect(page.getByTestId("safety-status"), "„Sprawdź stan” says the server equals the form").toHaveText(MATCHES);
    await expect(page.getByTestId("variant-sku").nth(1)).toHaveValue(`ZZ-E2E-${RUN.toUpperCase()}/ROW2`);
    await expect(page.getByTestId("variant-ean").nth(1)).toHaveValue("59012344");
    await expect(page.getByTestId("unknown-result")).toHaveCount(0);
  });
});
