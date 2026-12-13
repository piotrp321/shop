export const MAX_BRANDS = 20;
export const MAX_BRAND_LENGTH = 60;

/** A brand typed in the field, trimmed; null when it is empty, too long or has a control or line-separator character the API refuses. */
export function validBrand(text: string): string | null {
  const brand = text.trim();
  if (brand === "" || brand.length > MAX_BRAND_LENGTH) {
    return null;
  }
  const forbidden = [...brand].some((character) => {
    const code = character.codePointAt(0) ?? 0;
    return code < 0x20 || code === 0x7f || code === 0x2028 || code === 0x2029;
  });
  return forbidden ? null : brand;
}
