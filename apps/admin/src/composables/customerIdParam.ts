import type { ListParam } from "@/composables/useListUrlState";

/** The longest id of a customer the API takes. */
const MAX_CUSTOMER_ID_LENGTH = 255;
/** Control characters, and the line and paragraph separators, which the API refuses in a customer id. */
const CONTROL = /[\p{Cc}\u{2028}\u{2029}]/u;

/**
 * The filter of a list by one customer in the address (`customerId`, from the customer card): the API judges the id (an
 * unknown one gives no rows), and an id it would refuse (empty, too long, control characters) is dropped like any other
 * wrong value of the address.
 */
export const customerIdParam = {
  parse: (raw: string) => (raw !== "" && [...raw].length <= MAX_CUSTOMER_ID_LENGTH && !CONTROL.test(raw) ? raw : null),
  fallback: null,
} satisfies ListParam<string, null>;
