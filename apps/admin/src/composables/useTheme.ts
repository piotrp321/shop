import { useColorMode } from "@vueuse/core";

export type ThemeChoice = "light" | "dark" | "auto";

/**
 * The colour theme of the panel: light, dark or the one of the system (`auto`), remembered in localStorage of the
 * browser. The class `dark` on <html> switches the tokens (styles/tokens.css); the Keycloak pages stay light.
 */
export function useTheme() {
  return useColorMode<ThemeChoice>({ storageKey: "worf-admin-theme", emitAuto: true, disableTransition: true });
}
