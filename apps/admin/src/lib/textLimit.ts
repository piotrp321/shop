/**
 * The maxlength of a free-text field whose API limit counts code points. The browser counts maxlength in UTF-16
 * units and a code point takes at most two, so twice the limit never cuts a text the API accepts (text over the
 * limit reaches the API and gets its violation at the field), while the body of the request stays far below the
 * 1 MiB limit of the ingress, whose 413 has no CORS headers.
 */
export function utf16MaxLength(codePoints: number): number {
  return 2 * codePoints;
}
