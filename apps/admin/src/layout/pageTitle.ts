const DEFAULT_TITLE = "Panel administracyjny";

/** The title of the browser tab: the H1 of the screen and the name of the panel; an empty title (still loading) only the name. */
export function setPageTitle(title: string): void {
  document.title = title.trim() === "" ? DEFAULT_TITLE : `${title} – Panel`;
}
