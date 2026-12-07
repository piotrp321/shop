// Demo accounts imported with the Keycloak realms (see README, "Konta demo"). The values are public demo data.

export const customerPassword = "Klient-Demo-1";
export const staffPassword = "Pracownik-Demo-1";

export const customers = {
  jan: { email: "jan.kowalski@example.com", password: customerPassword },
  anna: { email: "anna.nowak@example.com", password: customerPassword },
} as const;

// `totpSecret` is the raw (UTF-8) secret; `totp()` turns it into the current code.
export const staff = {
  admin: { username: "admin", password: staffPassword, totpSecret: "demo-totp-admin-0001" },
  support: { username: "support", password: staffPassword, totpSecret: "demo-totp-support-01" },
  warehouse: { username: "warehouse", password: staffPassword, totpSecret: "demo-totp-warehouse1" },
  marketing: { username: "marketing", password: staffPassword, totpSecret: "demo-totp-marketing1" },
} as const;

// Panel accounts with the role totp-exempt in the group panel-test-accounts (the tools log in with the password only), and the
// accounts of the TOTP tests: totp-setup has no OTP credential (its login goes to the setup of the authenticator), totp-target is
// the account whose exemption and reset the panel tests change.
export const testAccountPassword = "Konto-Testowe-1";

export const testStaff = {
  admin: { username: "test-admin", password: testAccountPassword },
  support: { username: "test-support", password: testAccountPassword },
  warehouse: { username: "test-warehouse", password: testAccountPassword },
  marketing: { username: "test-marketing", password: testAccountPassword },
  totpSetup: { username: "totp-setup", password: testAccountPassword },
  totpTarget: { username: "totp-target", password: testAccountPassword },
} as const;
