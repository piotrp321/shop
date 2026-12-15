/** What the role screens say when the API refuses the staff member (403 on a read). */
export const FORBIDDEN_MESSAGE = "Nie masz dostępu do ról i uprawnień.";

/** A change of a role or of access refused by the dominance rule (403 on a write, docs/features/staff-rbac/spec.md). */
export const NO_DOMINANCE_MESSAGE = "Nie możesz tego zmienić: zmiana dotyczy uprawnień, których sam nie masz.";

/** A role or access changed by someone else meanwhile (409 with an old version). */
export const OTHER_CHANGE_MESSAGE = "Ktoś w międzyczasie zmienił te dane. Odśwież widok i spróbuj ponownie.";

export const CONNECTION_MESSAGE = "Nie udało się połączyć z API.";
