// @vitest-environment jsdom
import { cleanup, fireEvent, render, screen } from "@testing-library/react";
import { afterEach, describe, expect, it } from "vitest";
import { SkipLink } from "./SkipLink";

afterEach(() => {
  cleanup();
  window.history.replaceState(null, "", "/");
});

describe("SkipLink", () => {
  it("moves the focus to the content and keeps the fragment of the address (the token of a guest order)", () => {
    window.history.replaceState(null, "", "/zamowienie/123#token-goscia");
    render(
      <>
        <SkipLink />
        <div id="tresc" tabIndex={-1}>
          Treść
        </div>
      </>,
    );
    Element.prototype.scrollIntoView = () => {};

    const link = screen.getByRole("link", { name: "Przejdź do treści" });
    const followed = fireEvent.click(link);

    expect(followed).toBe(false);
    expect(document.activeElement).toBe(document.getElementById("tresc"));
    expect(window.location.hash).toBe("#token-goscia");
  });
});
