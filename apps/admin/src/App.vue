<script setup lang="ts">
import { LogIn } from "lucide-vue-next";
import AuthStatusPage from "@/components/AuthStatusPage.vue";
import { Button } from "@/components/ui/button";
import { clearLoginProblem, LOGIN_SERVER_MESSAGE, LOGOUT_MESSAGE, loginProblem, reportLoginProblem } from "@/auth/loginProblem";
import { clearSigninAttempt } from "@/auth/signinAttempt";
import { getUserManager } from "@/auth/userManager";
import { useTheme } from "@/composables/useTheme";

// The chosen theme applies on every screen, also before the sign-in.
useTheme();

// A manual sign-in starts a new login cycle, so the one-shot marker of the previous one no longer applies.
async function signInAgain() {
  clearLoginProblem();
  clearSigninAttempt();
  try {
    await getUserManager().signinRedirect({ state: { returnTo: `${location.pathname}${location.search}` } });
  } catch {
    reportLoginProblem(LOGIN_SERVER_MESSAGE);
  }
}
</script>

<template>
  <AuthStatusPage
    v-if="loginProblem"
    data-testid="login-problem-card"
    :title="loginProblem === LOGOUT_MESSAGE ? 'Wylogowanie nie powiodło się' : 'Logowanie nie powiodło się'"
  >
    <p
      data-testid="login-problem"
      role="alert"
      class="text-muted-foreground"
    >
      {{ loginProblem }}
    </p>
    <template #actions>
      <Button
        data-testid="login-retry"
        @click="signInAgain"
      >
        <LogIn aria-hidden="true" />
        Zaloguj ponownie
      </Button>
    </template>
  </AuthStatusPage>
  <RouterView />
</template>
