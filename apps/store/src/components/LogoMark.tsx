/**
 * The sign of the logo: three bars rising from left to right, with slanted tops, like shelves of a warehouse that grows.
 * It stands before the word in the header and the footer and is decorative (the link is named by the word). `inverted`
 * is for the dark surfaces (the footer). The size is set by the height in `className`; the width follows the drawing.
 * The same drawing with fixed colors is the favicon, `app/icon.svg`.
 */
export function LogoMark({ inverted = false, className }: { inverted?: boolean; className?: string }) {
  const light = inverted ? "fill-logo-inverse" : "fill-logo";
  const shade = inverted ? "fill-logo-inverse-shade" : "fill-logo-shade";
  return (
    <svg viewBox="3 4 24 25" aria-hidden="true" focusable="false" className={className}>
      <polygon points="3,23 9,20 9,29 3,29" className={shade} />
      <polygon points="12,17 18,13 18,29 12,29" className={light} />
      <polygon points="21,9 27,4 27,29 21,29" className={light} />
    </svg>
  );
}
