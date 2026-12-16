import type { components } from "@/api/schema";

export type StaffAccount = components["schemas"]["StaffAccountResponse"];

export function staffAccount(overrides: Partial<StaffAccount> = {}): StaffAccount {
  return {
    id: "6f1d0b8e-6b0e-4c1a-9a43-2f0c4b0e8d11",
    username: "anna.nowak",
    firstName: "Anna",
    lastName: "Nowak",
    email: "anna.nowak@example.com",
    enabled: true,
    superAdmin: false,
    roles: [{ id: "0193b5a0-0000-7000-8000-000000000002", name: "Obsługa klienta" }],
    canManageSecurity: true,
    canManageAccess: true,
    canManageAccount: true,
    avatar: null,
    totpConfigured: true,
    totpExempt: false,
    testAccount: false,
    ...overrides,
  };
}

/** The answer of the mocked client: the data with 200, or the status with an optional problem body. */
export function answer(data: unknown, status = 200, error?: unknown) {
  return typeof data === "number" ? { data: undefined, error, response: { status: data } } : { data, response: { status } };
}

export function screen(wide: boolean) {
  globalThis.matchMedia = ((query: string) => ({
    matches: wide && query === "(min-width: 640px)",
    media: query,
    addEventListener: () => undefined,
    removeEventListener: () => undefined,
    addListener: () => undefined,
    removeListener: () => undefined,
  })) as unknown as typeof globalThis.matchMedia;
}

/** The button of the open confirmation dialog with that text. */
export function dialogButton(label: string): HTMLButtonElement {
  const button = [...document.querySelectorAll<HTMLButtonElement>("[role=alertdialog] button")].find((candidate) => candidate.textContent?.trim() === label);
  if (!button) {
    throw new Error(`No button „${label}” in the dialog.`);
  }
  return button;
}
