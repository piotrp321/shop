/** What the staff screens say when the API answers 503: Keycloak did not answer or refused the API (docs/features/admin-totp/spec.md, T11). */
export const KEYCLOAK_UNAVAILABLE = "Serwer logowania (Keycloak) nie odpowiada. Spróbuj ponownie za chwilę.";

/** The same for an operation, which may then be done in part: the operations are idempotent, so sending it again is safe. */
export const OPERATION_UNAVAILABLE = "Serwer logowania (Keycloak) nie odpowiedział, więc operacja mogła wykonać się tylko częściowo. Ponowienie jest bezpieczne.";

/** An operation without an answer (the connection): its outcome is unknown, and sending it again is safe. */
export const OPERATION_UNKNOWN = "Nie udało się połączyć z API i nie wiadomo, czy operacja się wykonała. Ponowienie jest bezpieczne.";

export const FORBIDDEN_MESSAGE = "Nie masz dostępu do pracowników i ustawień logowania.";
