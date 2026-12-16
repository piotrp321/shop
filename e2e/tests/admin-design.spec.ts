import { expect, test, type Page } from "@playwright/test";
import { documentWidths, expectControlsReachable, expectWithinWidth, viewports, WCAG_TAGS } from "../support/panel-layout";
import { closePanelContexts, go, inState, newPanelPage, type PanelState, signInPanelRoles, violationsOf } from "../support/panel-states";

// The accessibility of representative screens and windows of the panel (docs/features/admin-design/spec.md, criteria 5
// and 21): axe with the rules of WCAG 2.2 AA (colour contrast excluded: the panel does not have to meet it) and the reflow at 320 px.
//
// A staff member logs in once per role (Keycloak asks for the password and the code once); every page after that opens in
// the same browser context and Keycloak's session signs it in without a question, so the tests do not wait for a new
// one-time code.

// A demo product with several saved variants (apps/api/fixtures/catalog.yaml): its form offers the removal of an existing
// variant. The tests only open its form and its dialogs; they change nothing.
const PRODUCT = "Buty trailowe Norvane Hala 500";

let productId = "";
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

test.beforeAll(async ({ browser }) => {
  test.setTimeout(300_000);
  await signInPanelRoles(browser, ["admin"]);

  const page = await newPanelPage("admin", viewports.desktop);
  try {
    await go(page, `/products?q=${encodeURIComponent(PRODUCT)}`);
    const link = page.getByTestId("product-link").filter({ hasText: PRODUCT }).first();
    await expect(link, `the demo product „${PRODUCT}” is in the list`).toBeVisible();
    productId = (await link.getAttribute("href"))!.split("/").pop()!;
    expect(productId, "the id of the demo product").toMatch(UUID);
  } finally {
    await page.close();
  }
});

test.afterAll(closePanelContexts);

// ---------------------------------------------------------------------------------------------------------------------
// The screens and windows checked.

const dialogByName = (page: Page, name: string | RegExp) => page.getByRole("alertdialog", { name });

const states: PanelState[] = [
  {
    name: "the dashboard",
    role: "admin",
    open: async (page) => {
      await go(page, "/");
      await expect(page.getByRole("heading", { level: 1, name: "Pulpit" })).toBeVisible();
      await expect(page.getByTestId("product-count")).toHaveText(/^[\d\s ]+$/);
      await expect(page.getByTestId("updated-at")).toBeVisible();
      return null;
    },
  },
  {
    name: "the list of products",
    role: "admin",
    open: async (page) => {
      await go(page, "/products");
      await expect(page.getByTestId("product-row").first()).toBeVisible();
      return null;
    },
  },
  {
    name: "the form of a product",
    role: "admin",
    open: async (page) => {
      await openProduct(page);
      return null;
    },
  },
  {
    name: "the form of a product with the window of unsaved changes",
    role: "admin",
    overlay: true,
    open: async (page) => {
      await openProduct(page);
      await page.getByTestId("name").fill(`${PRODUCT} (zmiana)`);
      await expect(page.getByRole("region", { name: "Zapis formularza" })).toBeVisible();
      // The breadcrumbs lead away at every width, the menu only at the wide ones.
      await page.getByRole("navigation", { name: "Okruszki" }).getByRole("link", { name: "Pulpit" }).click();
      const dialog = dialogByName(page, "Masz niezapisane zmiany");
      await expect(dialog).toBeVisible();
      return dialog;
    },
  },
  {
    name: "the drawer of the menu",
    role: "admin",
    overlay: true,
    maxWidth: 1023,
    open: async (page) => {
      await go(page, "/products");
      await page.getByRole("button", { name: "Menu", exact: true }).click();
      const drawer = page.getByRole("dialog", { name: "Menu" });
      await expect(drawer).toBeVisible();
      await expect(drawer.getByRole("navigation", { name: "Menu główne" })).toBeVisible();
      return drawer;
    },
  },
  {
    name: "the menu of the account",
    role: "admin",
    overlay: true,
    open: async (page) => {
      await go(page, "/products");
      await page.getByTestId("account").click();
      const menu = page.getByRole("menu");
      await expect(menu).toBeVisible();
      await expect(menu.getByRole("menuitem", { name: "Wyloguj" })).toBeVisible();
      return menu;
    },
  },
];

async function openProduct(page: Page): Promise<void> {
  await go(page, `/products/${productId}/edit`);
  await expect(page.getByRole("heading", { level: 1, name: PRODUCT })).toBeVisible();
  await expect(page.getByTestId("variant-row").first()).toBeVisible();
}

const widthsOf = (state: PanelState, candidates: { width: number; height: number }[]) =>
  candidates.filter(({ width }) => width >= (state.minWidth ?? 0) && width <= (state.maxWidth ?? Infinity));

test.describe("criterion 5: axe with the rules of WCAG 2.2 AA without colour contrast", () => {
  for (const state of states) {
    test(`${state.name} has no violation at 1280 and 768 px`, async () => {
      test.setTimeout(90_000);
      for (const size of widthsOf(state, [viewports.desktop, viewports.tablet])) {
        await inState(state, size, async (page) => {
          expect(await violationsOf(page, WCAG_TAGS), `axe at ${size.width} px`).toEqual([]);
        });
      }
    });
  }
});

test.describe("criterion 21: reflow at 320 x 640 px", () => {
  for (const state of states) {
    test(`${state.name} does not scroll sideways and every control is reachable and wholly visible`, async () => {
      test.setTimeout(90_000);
      if (state.minWidth !== undefined && state.minWidth > viewports.reflow.width) test.skip();
      await inState(state, viewports.reflow, async (page, overlay) => {
        const widths = await documentWidths(page);
        expect(widths.scrollWidth, "the document does not scroll sideways").toBe(widths.clientWidth);
        if (state.name === "the menu of the account") {
          // The items of a menu are moved with the arrow keys (roving focus), so they are checked where they stand.
          for (const item of await overlay!.getByRole("menuitem").all()) await expectWithinWidth(item, viewports.reflow.width, "an item of the menu");
        } else {
          await expectControlsReachable(page, overlay);
        }
        // Scrolling the controls into view must not have made the document scroll sideways either.
        const after = await documentWidths(page);
        expect(after.scrollWidth).toBe(after.clientWidth);
      });
    });
  }
});

