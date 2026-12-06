// @vitest-environment jsdom
import { fireEvent, render, screen } from "@testing-library/react";
import { describe, expect, it, vi } from "vitest";
import { AccountTitle, LoadFailedAlert } from "./AccountScreen";

describe("LoadFailedAlert", () => {
  it("moves the focus to the title of the screen before the retry removes its button", () => {
    const onRetry = vi.fn(() => expect(document.activeElement).toBe(screen.getByRole("heading", { name: "Zamówienie" })));
    render(
      <main>
        <AccountTitle>Zamówienie</AccountTitle>
        <LoadFailedAlert message="Nie udało się." onRetry={onRetry} />
      </main>,
    );
    const button = screen.getByRole("button", { name: "Spróbuj ponownie" });
    button.focus();

    fireEvent.click(button);

    expect(onRetry).toHaveBeenCalledOnce();
    expect(document.activeElement).toBe(screen.getByRole("heading", { name: "Zamówienie" }));
  });
});
