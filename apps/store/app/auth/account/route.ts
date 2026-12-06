import { REALM } from "@/auth/config";
import { redirectTo, withAuthDeps } from "@/auth/responses";

/**
 * The account console of Keycloak (realm `shop`): the customer changes the data of the account and deletes it there
 * ("Delete account"). A redirect, because the address of Keycloak is known only at run time and the pages of the
 * account are prerendered.
 */
export const GET = withAuthDeps(async (_request, { config }) => redirectTo(`${config.keycloakPublicUrl}/realms/${REALM}/account`));
