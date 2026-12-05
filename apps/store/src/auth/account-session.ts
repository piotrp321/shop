import type { AccountSession } from "@/api/client";
import { buyerTag } from "./buyer";
import type { AuthDeps } from "./deps";

/** The account of a session whose access token is fresh: `ended` means the session must be deleted and signed out. */
export type AccountRead = { kind: "ok"; session: NonNullable<AccountSession> } | { kind: "ended" } | { kind: "unavailable" };

/**
 * `{ name, email, buyer }` of the session `sessionId`, read after its access token was refreshed (`accessToken`):
 * `name` and `email` as the session keeps them from the id_token of the login or of the last token refresh, `buyer`
 * the tag of the `sub` of the same session (`buyerTag`). Only a session without the name and e-mail (no id_token of it
 * carried an e-mail) asks `GET /api/v1/me`. A session deleted meanwhile and a 401 of the API end it; a failing API is
 * `unavailable`. Redis errors are thrown. Shared by `GET /auth/session` and `GET /api/cart/summary` (the header).
 */
export async function readAccount(
  sessionId: string,
  accessToken: string,
  { config, sessions, fetchMe }: Pick<AuthDeps, "config" | "sessions" | "fetchMe">,
): Promise<AccountRead> {
  // The sub of the session the token came from (a refresh keeps it).
  const session = await sessions.get(sessionId);
  if (!session) {
    return { kind: "ended" };
  }
  const buyer = buyerTag(session.sub, config.sessionSecret);
  if (session.profile) {
    return { kind: "ok", session: { ...session.profile, buyer } };
  }
  const me = await fetchMe(accessToken);
  switch (me.kind) {
    case "ok":
      return { kind: "ok", session: { name: me.name, email: me.email, buyer } };
    case "unauthorized":
      return { kind: "ended" };
    case "unavailable":
      return { kind: "unavailable" };
  }
}
