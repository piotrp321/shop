import { expect, test } from "@playwright/test";
import { staff } from "../support/accounts";
import { openMenuItem } from "../support/panel-menu";
import { loginStaff } from "../support/staff-login";
import { urls } from "../support/urls";

test("admin sees the dashboard and opens „Stan systemu” from the menu", async ({ page }) => {
  await loginStaff(page, staff.admin);

  await expect(page.getByRole("heading", { level: 1, name: "Pulpit" })).toBeVisible();
  await expect(page.getByRole("heading", { level: 2, name: "Produkty", exact: true })).toBeVisible();
  await expect(page.getByTestId("product-count")).toHaveText(/^[\d\s ]+$/);
  await expect(page.getByRole("heading", { level: 2, name: "Do obsługi" })).toBeVisible();
  await expect(page.getByRole("heading", { level: 2, name: "Ostatnie zamówienia" })).toBeVisible();
  // The system status has its own screen: the dashboard does not show it.
  await expect(page.getByTestId("service")).toHaveCount(0);

  await openMenuItem(page, "Stan systemu");

  await expect(page).toHaveURL(`${urls.admin}/system`);
  await expect(page.getByRole("heading", { level: 1, name: "Stan systemu" })).toBeVisible();
  await expect(page.getByTestId("service")).toHaveCount(8);
  for (const status of await page.getByTestId("service-tag").allTextContents()) {
    expect(["Działa", "Nie działa"]).toContain(status.trim());
  }
  await expect(page.getByRole("heading", { level: 2, name: "Zdarzenia czekające na wysłanie" })).toBeVisible();
  await expect(page.getByTestId("outbox-pending")).toHaveText(/^\d+\+?$/);
  // Structure only: what is in `failed` depends on the tests that ran before in the shard.
  await expect(page.getByRole("heading", { level: 2, name: "Wiadomości" })).toBeVisible();
  await expect(page.getByTestId("failed-count")).toHaveText(/^(\d+|1000\+|Brak)$/);
  const transports = page.getByRole("region", { name: "Kolejki w bazie danych" }).getByRole("row");
  await expect(transports).toHaveCount(7);
  await expect(page.getByTestId("transport-name")).toHaveText([
    "Zdarzenia do wysłania",
    "Komendy opóźnione",
    "Webhooki symulatora płatności",
    "Granice promocji",
    "Zadania w tle",
    "Finalizacja przebudowy indeksu",
  ]);
  await expect(page.getByTestId("updated-at")).toContainText("Dane z");
});

