/**
 * What a list says when the API answers 503: no free place for its query in the pod (an expensive list of the panel or
 * the product list without the index, docs/features/overload-protection/spec.md, R1, R4) or another passing overload.
 * The list shows it with „Spróbuj ponownie” in its error (`role="alert"`).
 */
export const OVERLOAD_MESSAGE = "Lista jest chwilowo przeciążona. Spróbuj ponownie za chwilę.";
