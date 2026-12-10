import { expect, type Locator, type Page } from "@playwright/test";

/** The navigation row of the header (wide viewport): „Wszystkie działy” with its panel and the links of the departments. */
export const departmentMenu = (page: Page): Locator => page.getByRole("banner").getByRole("navigation", { name: "Działy" });

/**
 * Opens „Wszystkie działy” and points at a department of its panel; the panel shows its levels 2 and 3 and
 * „Wszystko z działu” beside the list.
 */
export async function openDepartment(page: Page, department: string): Promise<Locator> {
  const button = departmentMenu(page).getByRole("button", { name: "Wszystkie działy" });
  await button.click();
  await expect(button).toHaveAttribute("aria-expanded", "true");
  const panel = departmentMenu(page).locator(`[id="${await button.getAttribute("aria-controls")}"]`);
  await panel.getByRole("link", { name: department, exact: true }).hover();
  await expect(panel.getByRole("link", { name: "Wszystko z działu" })).toBeVisible();
  return panel;
}

/** Goes to a category through the menu: opens the department and follows the link (level 2 or 3) of its panel. */
export async function openCategoryFromMenu(page: Page, department: string, category: string): Promise<void> {
  const panel = await openDepartment(page, department);
  await panel.getByRole("link", { name: category, exact: true }).click();
}
