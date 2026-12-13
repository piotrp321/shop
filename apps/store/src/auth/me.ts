import { BFF_TIMEOUT_MS, createApiClient } from "@/api/client";
import { logFailure } from "./responses";

export type MeResult = { kind: "ok"; name: string; email: string } | { kind: "unauthorized" } | { kind: "unavailable" };

/**
 * `GET /api/v1/me` with the session's access token. Only 401 means the token is bad; any other failure
 * (503 when the API cannot fetch Keycloak's keys, no answer within BFF_TIMEOUT_MS, a network error) says nothing about the
 * session.
 */
export async function fetchMe(apiInternalUrl: string, accessToken: string): Promise<MeResult> {
  let answer;
  try {
    answer = await createApiClient({ baseUrl: apiInternalUrl, accessToken, timeoutMs: BFF_TIMEOUT_MS }).GET("/api/v1/me");
  } catch (error) {
    logFailure("Reading the account failed", error);
    return { kind: "unavailable" };
  }
  const { data, response } = answer;
  if (data) {
    return { kind: "ok", name: data.name || data.email, email: data.email };
  }
  return response.status === 401 ? { kind: "unauthorized" } : { kind: "unavailable" };
}
