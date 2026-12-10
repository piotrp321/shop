/**
 * The panels of the header (the departments panel, the menu drawer of a phone, the search panel of a phone) are open one
 * at a time: a panel that opens announces itself on `document`, and every other open panel closes. A hover opens the
 * departments panel without a click and without moving the focus, so the click-outside and focus handlers of the
 * others would not see it.
 */
const PANEL_OPENED = "header-panel-opened";

export type HeaderPanel = "departments" | "menu" | "search";

/** Tells the other panels that `panel` opened. */
export function announcePanel(panel: HeaderPanel): void {
  document.dispatchEvent(new CustomEvent<HeaderPanel>(PANEL_OPENED, { detail: panel }));
}

/** Calls `close` when a panel other than `panel` opens; returns the unsubscribe. */
export function onOtherPanel(panel: HeaderPanel, close: () => void): () => void {
  const listener = (event: Event) => {
    if ((event as CustomEvent<HeaderPanel>).detail !== panel) close();
  };
  document.addEventListener(PANEL_OPENED, listener);
  return () => document.removeEventListener(PANEL_OPENED, listener);
}
