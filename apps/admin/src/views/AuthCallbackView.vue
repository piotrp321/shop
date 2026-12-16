<script setup lang="ts">
import { Loader2, LogIn } from "lucide-vue-next";
import { onMounted, ref } from "vue";
import { useRouter } from "vue-router";
import AuthStatusPage from "@/components/AuthStatusPage.vue";
import { Button } from "@/components/ui/button";
import { getUserManager } from "@/auth/userManager";

const router = useRouter();
const failed = ref(false);

/** Only a path inside the panel is a valid target; anything else (an absolute URL, `//host`) falls back to "/". */
function safeTarget(state: unknown): string {
  const target = (state as { returnTo?: unknown } | undefined)?.returnTo;
  return typeof target === "string" && /^\/(?![/\\])/.test(target) ? target : "/";
}

async function retry() {
  await getUserManager().signinRedirect();
}

onMounted(async () => {
  try {
    const user = await getUserManager().signinRedirectCallback();
    await router.replace(safeTarget(user.state));
  } catch {
    // No automatic redirect here: a failing callback would loop between the panel and Keycloak.
    failed.value = true;
  }
});
</script>

<template>
  <AuthStatusPage :title="failed ? 'Logowanie nie powiodło się' : undefined">
    <p
      v-if="failed"
      data-testid="callback-error"
      role="alert"
      class="text-muted-foreground"
    >
      Nie udało się dokończyć logowania. Spróbuj zalogować się ponownie.
    </p>
    <p
      v-else
      role="status"
      class="flex items-center justify-center gap-2 text-sm text-muted-foreground"
    >
      <Loader2
        class="size-4 animate-spin"
        aria-hidden="true"
      />
      Logowanie…
    </p>
    <template
      v-if="failed"
      #actions
    >
      <Button
        data-testid="retry"
        @click="retry"
      >
        <LogIn aria-hidden="true" />
        Zaloguj ponownie
      </Button>
    </template>
  </AuthStatusPage>
</template>
