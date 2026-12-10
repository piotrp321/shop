import AxeBuilder from "@axe-core/playwright";
import { expect, test, type Locator, type Page } from "@playwright/test";
import { addVariantOf, tileNamed } from "../support/shop";

// The entrance of the blocks is tied to the scroll (`anim-fade-up`): a block below the view is transparent until it
// comes in, so axe would measure the contrast of a frame of the motion. These checks look at the page at rest.
test.use({ contextOptions: { reducedMotion: "reduce" } });

// The pages about the demo and the privacy policy, and the notice at the personal data of the checkout
// (docs/features/legal-content/spec.md).

const PRODUCT = "Buty trailowe Norvane Hala 500";

async function expectNoHorizontalScroll(page: Page) {
  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  expect(overflow).toBe(0);
}

for (const viewport of [{ width: 1440, height: 900 }, { width: 375, height: 812 }]) {
  test(`the footer leads to the page about the demo and from it to the privacy policy at ${viewport.width} px`, async ({ page }) => {
    await page.setViewportSize(viewport);
    await page.goto("/");
    const info = page.getByRole("contentinfo").getByRole("navigation", { name: "Informacje" });
    await openFooterSection(info);
    // Enter, not a click: on a phone the indicator of `next dev` covers the bottom left corner.
    await info.getByRole("link", { name: "O demo" }).press("Enter");
    await expect(page).toHaveURL(/\/o-demo$/);
    await expect(page.getByRole("heading", { level: 1, name: "O demo" })).toBeVisible();
    await expect(page).toHaveTitle(/^O demo/);
    await expectNoHorizontalScroll(page);

    await page.getByRole("main").getByRole("link", { name: "polityka prywatności", exact: true }).click();
    await expect(page).toHaveURL(/\/polityka-prywatnosci$/);
    await expect(page.getByRole("heading", { level: 1, name: "Polityka prywatności" })).toBeVisible();
    await expectNoHorizontalScroll(page);
    // The footer of every page has the links, also of these.
    await expect(page.getByRole("contentinfo").getByRole("navigation", { name: "Informacje" }).getByRole("link", { name: "Polityka prywatności" })).toBeVisible();
  });
}

const INFO_PAGES = [
  { nav: "Obsługa klienta", link: "Kontakt", path: "/kontakt" },
  { nav: "Obsługa klienta", link: "Dostawa i płatności", path: "/dostawa-i-platnosci" },
  { nav: "Obsługa klienta", link: "Zwroty i reklamacje", path: "/zwroty-i-reklamacje" },
  { nav: "Informacje", link: "Regulamin", path: "/regulamin" },
];

for (const viewport of [{ width: 1440, height: 900 }, { width: 375, height: 812 }, { width: 320, height: 640 }]) {
  test(`the footer leads to the information pages, each with one h1, no sideways scroll and no serious axe violation at ${viewport.width} px`, async ({ page }) => {
    await page.setViewportSize(viewport);
    for (const { nav, link, path } of INFO_PAGES) {
      await page.goto("/");
      const section = page.getByRole("contentinfo").getByRole("navigation", { name: nav });
      await openFooterSection(section);
      await section.getByRole("link", { name: link, exact: true }).press("Enter");
      await expect(page).toHaveURL(new RegExp(`${path}$`));
      await expect(page.getByRole("heading", { level: 1 })).toHaveText(link);
      await expect(page).toHaveTitle(new RegExp(`^${link}`));
      await expectNoHorizontalScroll(page);
      const results = await new AxeBuilder({ page }).exclude("nextjs-portal").analyze();
      const serious = results.violations.filter((violation) => violation.impact === "serious" || violation.impact === "critical");
      expect(serious.map((violation) => violation.id), path).toEqual([]);
    }
  });
}

test("the checkout asks for no real data and opens the privacy policy in a new tab, keeping what was typed", async ({ page }) => {
  await page.goto("/");
  await addVariantOf(page, tileNamed(page, PRODUCT), 1);
  await page.goto("/checkout");
  await expect(page.getByRole("heading", { level: 1, name: "Kasa" })).toBeVisible();

  const notice = page.getByTestId("checkout-privacy-notice");
  await expect(notice).toContainText("To demo: nie podawaj prawdziwych danych.");
  await page.getByLabel("E-mail").fill("e2e-polityka@example.com");

  const [policy] = await Promise.all([
    page.context().waitForEvent("page"),
    notice.getByRole("link", { name: /Polityka prywatności/ }).click(),
  ]);
  await expect(policy).toHaveURL(/\/polityka-prywatnosci$/);
  await expect(policy.getByRole("heading", { level: 1, name: "Polityka prywatności" })).toBeVisible();
  await policy.close();

  await expect(page).toHaveURL(/\/checkout$/);
  await expect(page.getByLabel("E-mail")).toHaveValue("e2e-polityka@example.com");
});

// On a phone a column of the footer is a closed section: open it with its button, as a visitor does.
async function openFooterSection(section: Locator) {
  const toggle = section.getByRole("button", { expanded: false });
  if (await toggle.isVisible()) await toggle.click();
}
