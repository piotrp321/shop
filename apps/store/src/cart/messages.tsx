export const SAVE_FAILED = "Nie udało się zapisać zmian. Spróbuj ponownie.";
/** An add without an answer may have been made in the API, and an add increases the quantity: a retry could add it twice. */
export const ADD_UNCERTAIN = "Nie udało się potwierdzić dodania do koszyka. Sprawdź koszyk, zanim spróbujesz ponownie.";
/** The limit of cart changes of the API (429 of a write): the cart page and the add button. */
export const CART_RATE_LIMITED = "Zbyt wiele zmian koszyka. Spróbuj ponownie za kilka minut.";
export const PRODUCT_GONE = "Produkt nie jest już dostępny";
export const MERGE_TRUNCATED = "Część produktów z koszyka gościa nie zmieściła się w koszyku";

/** The session ended while the page was open; the login brings the customer back to `returnTo`. */
export function SessionExpired({ returnTo }: { returnTo: string }) {
  return (
    <>
      Twoja sesja wygasła. Zaloguj się ponownie.{" "}
      <a href={`/auth/login?returnTo=${encodeURIComponent(returnTo)}`} className="underline underline-offset-4">
        Zaloguj się
      </a>
    </>
  );
}
