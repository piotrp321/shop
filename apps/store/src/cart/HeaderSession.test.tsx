// @vitest-environment jsdom
import { act, cleanup, render, screen } from "@testing-library/react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { type AccountSessionResult, loadAccountSession, loadCartSummary } from "@/api/client";
import { useHeaderAccount } from "@/account/header-account";
import { announceSession } from "@/account/session-events";
import { CartLink, HeaderSession } from "./HeaderSession";
import { announceCartChange } from "./events";

vi.mock("@/api/client", () => ({ loadCartSummary: vi.fn(), loadAccountSession: vi.fn() }));
// The favourites have their own tests; the header only tells them who is signed in.
vi.mock("@/wishlist/wishlist-store", () => ({ startWishlist: vi.fn() }));

const MARKER = "store_present";
const setMarker = (name = MARKER) => {
  document.cookie = `${name}=1; path=/`;
};
const clearMarkers = () => {
  for (const name of [MARKER, `__Host-${MARKER}`]) document.cookie = `${name}=; path=/; max-age=0`;
};

// The presence marker says the browser may have a cart or a session; most tests are about a browser that has.
beforeEach(() => {
  setMarker();
  vi.mocked(loadCartSummary).mockReset();
  vi.mocked(loadAccountSession).mockReset();
  vi.mocked(loadAccountSession).mockResolvedValue({ status: "unavailable" });
});
afterEach(() => {
  cleanup();
  clearMarkers();
});

const count = () => screen.queryByTestId("cart-count")?.textContent ?? null;

describe("HeaderSession and CartLink", () => {
  describe("without the presence marker", () => {
    beforeEach(clearMarkers);

    it("sends no request: an empty cart and nobody signed in", async () => {
      const seen: (AccountSessionResult | null)[] = [];
      function Probe() {
        seen.push(useHeaderAccount());
        return null;
      }
      render(
        <HeaderSession>
          <CartLink />
          <Probe />
        </HeaderSession>,
      );

      await act(async () => {});
      expect(loadCartSummary).not.toHaveBeenCalled();
      expect(loadAccountSession).not.toHaveBeenCalled();
      expect(count()).toBe("0");
      expect(seen.at(-1)).toEqual({ status: "ok", session: null });
    });

    it("still follows a change of the cart and a session announced on the page", async () => {
      const seen: (AccountSessionResult | null)[] = [];
      function Probe() {
        seen.push(useHeaderAccount());
        return null;
      }
      render(
        <HeaderSession>
          <CartLink />
          <Probe />
        </HeaderSession>,
      );

      act(() => announceCartChange(2));
      act(() => announceSession({ name: "Jan", email: "jan.kowalski@example.com", buyer: "buyer-tag-of-jan" }));

      expect(count()).toBe("2");
      expect(seen.at(-1)).toMatchObject({ status: "ok", session: { name: "Jan" } });
      expect(loadCartSummary).not.toHaveBeenCalled();
    });
  });

  it("asks for the summary, and only for it, with the marker", async () => {
    vi.mocked(loadCartSummary).mockResolvedValue({ status: "ok", data: { itemCount: 1, notice: null, session: { name: "Jan", email: "jan.kowalski@example.com", buyer: "buyer-tag-of-jan" } } });
    render(
      <HeaderSession>
        <CartLink />
      </HeaderSession>,
    );

    await screen.findByText("1", { selector: "[data-testid=cart-count]" });
    expect(loadCartSummary).toHaveBeenCalledTimes(1);
    expect(loadAccountSession).not.toHaveBeenCalled();
  });

  it("links to the cart and shows the units from the summary", async () => {
    vi.mocked(loadCartSummary).mockResolvedValue({ status: "ok", data: { itemCount: 3, notice: null, session: null } });
    render(<HeaderSession>
        <CartLink />
      </HeaderSession>);

    expect(screen.getByRole("link", { name: "Koszyk" }).getAttribute("href")).toBe("/cart");
    await screen.findByText("3", { selector: "[data-testid=cart-count]" });
    // The number is heard after the name.
    expect(screen.getByRole("link", { name: "Koszyk 3" })).toBeTruthy();
    expect(count()).toBe("3");
  });

  it("shows no number while the summary is loading", () => {
    vi.mocked(loadCartSummary).mockReturnValue(new Promise(() => {}));
    render(<HeaderSession>
        <CartLink />
      </HeaderSession>);

    expect(screen.getByRole("link", { name: "Koszyk" })).toBeTruthy();
    expect(count()).toBeNull();
  });

  it("updates to the units announced after a change of the cart", async () => {
    vi.mocked(loadCartSummary).mockResolvedValue({ status: "ok", data: { itemCount: 1, notice: null, session: null } });
    render(<HeaderSession>
        <CartLink />
      </HeaderSession>);
    await screen.findByText("1", { selector: "[data-testid=cart-count]" });

    act(() => announceCartChange(4));

    expect(count()).toBe("4");
  });

  it("keeps a number announced while the summary was loading", async () => {
    let finish: (value: Awaited<ReturnType<typeof loadCartSummary>>) => void = () => {};
    vi.mocked(loadCartSummary).mockReturnValue(new Promise((resolve) => (finish = resolve)));
    render(<HeaderSession>
        <CartLink />
      </HeaderSession>);

    act(() => announceCartChange(2));
    await act(async () => finish({ status: "ok", data: { itemCount: 0, notice: null, session: null } }));

    expect(count()).toBe("2");
  });

  it.each([["failed" as const], ["unauthorized" as const]])("hides the number but keeps the link when the summary is %s", async (status) => {
    vi.mocked(loadCartSummary).mockResolvedValue({ status });
    render(<HeaderSession>
        <CartLink />
      </HeaderSession>);

    await act(async () => {});
    expect(count()).toBeNull();
    expect(screen.getByRole("link", { name: "Koszyk" }).getAttribute("href")).toBe("/cart");
  });

  it("shows a number announced after a failed summary", async () => {
    vi.mocked(loadCartSummary).mockResolvedValue({ status: "failed" });
    render(<HeaderSession>
        <CartLink />
      </HeaderSession>);
    await act(async () => {});

    act(() => announceCartChange(1));

    expect(count()).toBe("1");
  });

  it("shows the notice of a guest cart that did not fit when the summary carries it", async () => {
    vi.mocked(loadCartSummary).mockResolvedValue({ status: "ok", data: { itemCount: 99, notice: "merge_truncated", session: null } });
    render(<HeaderSession>
        <CartLink />
      </HeaderSession>);

    expect((await screen.findByRole("status")).textContent).toBe("Część produktów z koszyka gościa nie zmieściła się w koszyku");
    expect(count()).toBe("99");
  });

  it("shows no notice when the summary has none", async () => {
    vi.mocked(loadCartSummary).mockResolvedValue({ status: "ok", data: { itemCount: 2, notice: null, session: null } });
    render(<HeaderSession>
        <CartLink />
      </HeaderSession>);

    await screen.findByText("2", { selector: "[data-testid=cart-count]" });
    expect(screen.queryByText(/nie zmieściła się/)).toBeNull();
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
        <HeaderSession>
          <CartLink />
          <Probe />
        </HeaderSession>,
      );

      await vi.waitFor(() => expect(seen.at(-1)).toEqual(account));
      expect(seen[0]).toBeNull();
      expect(loadCartSummary).toHaveBeenCalledTimes(1);
      expect(loadAccountSession).not.toHaveBeenCalled();
    });

    // The checkout reads the session again after a changed buyer (docs/features/checkout/spec.md, „Zmiana kupującego”):
    // the header shows what it read, without a request of its own (U3).
    describe("after another part of the page read the session", () => {
      const ANNA = { name: "Anna", email: "anna.nowak@example.com", buyer: "buyer-tag-of-anna" };

      it("gives the account announced, then nobody", async () => {
        vi.mocked(loadCartSummary).mockResolvedValue({ status: "ok", data: { itemCount: 1, notice: null, session: JAN } });
        render(<HeaderSession><Probe /></HeaderSession>);
        await vi.waitFor(() => expect(seen.at(-1)).toEqual({ status: "ok", session: JAN }));

        act(() => announceSession(ANNA));
        expect(seen.at(-1)).toEqual({ status: "ok", session: ANNA });
        act(() => announceSession(null));
        expect(seen.at(-1)).toEqual({ status: "ok", session: null });
      });

      it("keeps the session announced while the read of the header was on its way, when that read answers later", async () => {
        let finish: (value: Awaited<ReturnType<typeof loadCartSummary>>) => void = () => {};
        vi.mocked(loadCartSummary).mockReturnValue(new Promise((resolve) => (finish = resolve)));
        render(<HeaderSession><Probe /></HeaderSession>);

        act(() => announceSession(ANNA));
        await act(async () => finish({ status: "ok", data: { itemCount: 1, notice: null, session: JAN } }));
        expect(seen.at(-1)).toEqual({ status: "ok", session: ANNA });
      });

      // The drawer of a phone mounts its account menu only when it opens, after the announcement.
      it("gives the account announced to a menu mounted after the announcement", async () => {
        vi.mocked(loadCartSummary).mockResolvedValue({ status: "ok", data: { itemCount: 1, notice: null, session: JAN } });
        const { rerender } = render(<HeaderSession />);
        await vi.waitFor(() => expect(loadCartSummary).toHaveBeenCalled());
        act(() => announceSession(ANNA));

        rerender(<HeaderSession><Probe /></HeaderSession>);
        expect(seen.at(-1)).toEqual({ status: "ok", session: ANNA });
      });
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
        <HeaderSession>
          <CartLink />
          <Probe />
        </HeaderSession>,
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
        <HeaderSession>
          <CartLink />
          <Probe />
        </HeaderSession>,
      );

      await vi.waitFor(() => expect(seen.at(-1)).toEqual({ status: "ok", session: JAN }));
      expect(seen.some((value) => value?.status === "ok" && value.session === undefined)).toBe(false);
      expect(loadAccountSession).toHaveBeenCalledTimes(1);
      expect(count()).toBe("5");
    });
  });
});
