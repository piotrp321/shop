// @vitest-environment jsdom
import { act, cleanup, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { type AccountSessionResult, loadAccountSession, loadCartSummary } from "@/api/client";
import { useHeaderAccount } from "@/account/header-account";
import { CartBadge } from "./CartBadge";
import { announceCartChange } from "./events";

vi.mock("@/api/client", () => ({ loadCartSummary: vi.fn(), loadAccountSession: vi.fn() }));

beforeEach(() => {
  vi.mocked(loadCartSummary).mockReset();
  vi.mocked(loadAccountSession).mockReset();
  vi.mocked(loadAccountSession).mockResolvedValue({ status: "unavailable" });
});
afterEach(cleanup);

const count = () => screen.queryByTestId("cart-count")?.textContent ?? null;

describe("CartBadge", () => {
  it("links to the cart and shows the units from the summary", async () => {
    vi.mocked(loadCartSummary).mockResolvedValue({ status: "ok", data: { itemCount: 3, notice: null, session: null } });
    render(<CartBadge />);

    expect(screen.getByRole("link", { name: /Koszyk/ }).getAttribute("href")).toBe("/cart");
    await screen.findByText("3");
    expect(count()).toBe("3");
  });

  it("shows no number while the summary is loading", () => {
    vi.mocked(loadCartSummary).mockReturnValue(new Promise(() => {}));
    render(<CartBadge />);

    expect(screen.getByRole("link", { name: "Koszyk" })).toBeTruthy();
    expect(count()).toBeNull();
  });

  it("shows 0 for an empty cart", async () => {
    vi.mocked(loadCartSummary).mockResolvedValue({ status: "ok", data: { itemCount: 0, notice: null, session: null } });
    render(<CartBadge />);

    await screen.findByTestId("cart-count");
    expect(count()).toBe("0");
  });

  it("updates to the units announced after a change of the cart", async () => {
    vi.mocked(loadCartSummary).mockResolvedValue({ status: "ok", data: { itemCount: 1, notice: null, session: null } });
    render(<CartBadge />);
    await screen.findByText("1");

    act(() => announceCartChange(4));

    expect(count()).toBe("4");
  });

  it("keeps a number announced while the summary was loading", async () => {
    let finish: (value: Awaited<ReturnType<typeof loadCartSummary>>) => void = () => {};
    vi.mocked(loadCartSummary).mockReturnValue(new Promise((resolve) => (finish = resolve)));
    render(<CartBadge />);

    act(() => announceCartChange(2));
    await act(async () => finish({ status: "ok", data: { itemCount: 0, notice: null, session: null } }));

    expect(count()).toBe("2");
  });

  it.each([["failed" as const], ["unauthorized" as const]])("hides the number but keeps the link when the summary is %s", async (status) => {
    vi.mocked(loadCartSummary).mockResolvedValue({ status });
    render(<CartBadge />);

    await act(async () => {});
    expect(count()).toBeNull();
    expect(screen.getByRole("link", { name: "Koszyk" }).getAttribute("href")).toBe("/cart");
  });

  it("shows a number announced after a failed summary", async () => {
    vi.mocked(loadCartSummary).mockResolvedValue({ status: "failed" });
    render(<CartBadge />);
    await act(async () => {});

    act(() => announceCartChange(1));

    expect(count()).toBe("1");
  });

  it("shows the notice of a guest cart that did not fit when the summary carries it", async () => {
    vi.mocked(loadCartSummary).mockResolvedValue({ status: "ok", data: { itemCount: 99, notice: "merge_truncated", session: null } });
    render(<CartBadge />);

    expect((await screen.findByRole("status")).textContent).toBe("Część produktów z koszyka gościa nie zmieściła się w koszyku");
    expect(count()).toBe("99");
  });

  it("shows no notice when the summary has none", async () => {
    vi.mocked(loadCartSummary).mockResolvedValue({ status: "ok", data: { itemCount: 2, notice: null, session: null } });
    render(<CartBadge />);

    await screen.findByText("2");
    expect(screen.queryByText(/nie zmieściła się/)).toBeNull();
  });

  it("puts the notice in the flow of the header grid as a full-width row, not over the page", async () => {
    vi.mocked(loadCartSummary).mockResolvedValue({ status: "ok", data: { itemCount: 1, notice: "merge_truncated", session: null } });
    render(<CartBadge />);

    const notice = await screen.findByRole("status");
    expect(notice.className).toContain("col-span-full");
    expect(notice.className).not.toMatch(/\b(absolute|fixed)\b/);
  });

  it("renders the link, then its children, then the notice, as siblings, so the notice is the last element of the header in the document", async () => {
    vi.mocked(loadCartSummary).mockResolvedValue({ status: "ok", data: { itemCount: 1, notice: "merge_truncated", session: null } });
    const { container } = render(
      <CartBadge>
        <a href="/auth/login">Zaloguj się</a>
        <form role="search" />
      </CartBadge>,
    );
    await screen.findByRole("status");

    expect([...container.children].map((element) => element.getAttribute("role") ?? element.getAttribute("href"))).toEqual(["/cart", "/auth/login", "search", "status"]);
  });

  describe("the account of the header", () => {
    const JAN = { name: "Jan", email: "jan.kowalski@example.com", buyer: "buyer-tag-of-jan" };
    let seen: (AccountSessionResult | null)[];
    function Probe() {
      seen.push(useHeaderAccount());
      return null;
    }
    beforeEach(() => {
      seen = [];
    });

    it.each<[string, Awaited<ReturnType<typeof loadCartSummary>>, AccountSessionResult]>([
      ["the session of the summary", { status: "ok", data: { itemCount: 1, notice: null, session: JAN } }, { status: "ok", session: JAN }],
      ["nobody for a guest", { status: "ok", data: { itemCount: 0, notice: null, session: null } }, { status: "ok", session: null }],
      ["nobody after a 401, which ended the session", { status: "unauthorized" }, { status: "ok", session: null }],
    ])("gives its children %s, from the one request of the header", async (_name, summary, account) => {
      vi.mocked(loadCartSummary).mockResolvedValue(summary);
      render(
        <CartBadge>
          <Probe />
        </CartBadge>,
      );

      await vi.waitFor(() => expect(seen.at(-1)).toEqual(account));
      expect(seen[0]).toBeNull();
      expect(loadCartSummary).toHaveBeenCalledTimes(1);
      expect(loadAccountSession).not.toHaveBeenCalled();
    });

    // A failure of the cart (its API down, the network) must not take the login link or the logout away: the account is
    // then read on its own, as before the summary carried it.
    it.each<[string, AccountSessionResult]>([
      ["a guest", { status: "ok", session: null }],
      ["a customer", { status: "ok", session: JAN }],
      ["a session that cannot be checked either", { status: "unavailable" }],
    ])("reads the account of %s from /auth/session when the summary failed", async (_name, account) => {
      vi.mocked(loadCartSummary).mockResolvedValue({ status: "failed" });
      vi.mocked(loadAccountSession).mockResolvedValue(account);
      render(
        <CartBadge>
          <Probe />
        </CartBadge>,
      );

      await vi.waitFor(() => expect(seen.at(-1)).toEqual(account));
      expect(loadAccountSession).toHaveBeenCalledTimes(1);
      expect(count()).toBeNull();
    });

    // A summary without `session`: the BFF could not read the account (the cart could), or an older replica answered
    // during a deployment. The count is shown, and the account is read on its own, never passed on as `undefined`.
    it("shows the count and reads the account from /auth/session when the summary carries no session", async () => {
      vi.mocked(loadCartSummary).mockResolvedValue({ status: "ok", data: { itemCount: 5, notice: null } });
      vi.mocked(loadAccountSession).mockResolvedValue({ status: "ok", session: JAN });
      render(
        <CartBadge>
          <Probe />
        </CartBadge>,
      );

      await vi.waitFor(() => expect(seen.at(-1)).toEqual({ status: "ok", session: JAN }));
      expect(seen.some((value) => value?.status === "ok" && value.session === undefined)).toBe(false);
      expect(loadAccountSession).toHaveBeenCalledTimes(1);
      expect(count()).toBe("5");
    });
  });
});
