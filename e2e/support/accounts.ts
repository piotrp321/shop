// Demo accounts imported with the Keycloak realms (see README, "Konta demo"). The values are public demo data. The whole
// suite and every earlier run share them, so the tests only log in with them and read: a test that changes the state
// of a customer account registers its own (registerCustomer, customer-account.ts).

export const customerPassword = "Klient-Demo-1";
export const staffPassword = "Pracownik-Demo-1";

export const customers = {
  jan: { email: "jan.kowalski@example.com", password: customerPassword },
  anna: { email: "anna.nowak@example.com", password: customerPassword },
} as const;

// The panel accounts of the tests: the role of the panel and totp-exempt in the group panel-test-accounts, so they log in with the
// password only (docs/features/admin-totp/spec.md, T12). E2E, k6 and the measurements use them, never the demo accounts.
export const testAccountPassword = "Konto-Testowe-1";

export const staff = {
  admin: { username: "test-admin", password: testAccountPassword },
  support: { username: "test-support", password: testAccountPassword },
  warehouse: { username: "test-warehouse", password: testAccountPassword },
  marketing: { username: "test-marketing", password: testAccountPassword },
} as const;

// The demo accounts with TOTP, for the tests of the TOTP step; `totpSecret` is the raw (UTF-8) secret, `totp()` turns it into
// the current code.
export const demoStaff = {
  admin: { username: "admin", password: staffPassword, totpSecret: "demo-totp-admin-0001" },
  support: { username: "support", password: staffPassword, totpSecret: "demo-totp-support-01" },
  warehouse: { username: "warehouse", password: staffPassword, totpSecret: "demo-totp-warehouse1" },
  marketing: { username: "marketing", password: staffPassword, totpSecret: "demo-totp-marketing1" },
} as const;

// The accounts of the TOTP tests: totp-setup has no OTP credential (its login goes to the setup of the authenticator), totp-target
// is the account whose exemption and reset the panel tests change.
export const totpAccounts = {
  setup: { username: "totp-setup", password: testAccountPassword },
  target: { username: "totp-target", password: testAccountPassword },
} as const;

// The account of the password reminder test: it sets a new password on every run, so nothing else may log in as it.
export const resetAccount = { username: "password-reset", email: "password-reset@test.invalid" } as const;
