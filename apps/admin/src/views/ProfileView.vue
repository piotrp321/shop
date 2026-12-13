<script setup lang="ts">
import { KeyRound, Moon, ShieldCheck, Sun, SunMoon, Trash2, Upload } from "lucide-vue-next";
import { computed, ref } from "vue";
import { toast } from "vue-sonner";
import { getApiClient } from "@/api/client";
import { problemDetail } from "@/api/problem";
import { getUserManager } from "@/auth/userManager";
import FormSection from "@/components/FormSection.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { useTheme } from "@/composables/useTheme";
import { roleLabel } from "@/layout/account";
import { NO_VALUE } from "@/lib/personalData";
import StaffAvatar from "@/profile/StaffAvatar.vue";
import { useAuthStore } from "@/stores/auth";

/** The own profile of a staff member (docs/features/staff-profile/spec.md, „Profil”; Paces „Account Settings”). */
const auth = useAuthStore();
const theme = useTheme();
const THEMES = [
  { value: "light", label: "Jasny", icon: Sun },
  { value: "dark", label: "Ciemny", icon: Moon },
  { value: "auto", label: "Systemowy", icon: SunMoon },
] as const;

const fileInput = ref<HTMLInputElement | null>(null);
const busy = ref(false);
const avatarError = ref<string | null>(null);
const staff = computed(() => auth.staff);

function pick(): void {
  if (!busy.value) {
    fileInput.value?.click();
  }
}

async function upload(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0];
  input.value = "";
  if (!file || busy.value) {
    return;
  }
  busy.value = true;
  avatarError.value = null;
  try {
    const { data, error, response } = await getApiClient().POST("/api/v1/admin/profile/avatar", {
      // The generated type of a binary field is a string; the body serializer turns the File into multipart.
      body: { file: file as unknown as string },
      bodySerializer: (body) => {
        const form = new FormData();
        form.append("file", body.file as unknown as Blob);
        return form;
      },
    });
    if (data && auth.staff) {
      auth.staff.avatar = data;
      toast.success("Zdjęcie profilowe zostało zmienione.");
    } else {
      avatarError.value =
        response.status === 413
          ? "Plik jest za duży."
          : ((response.status === 422 ? problemDetail(error) : null) ?? "Nie udało się zapisać zdjęcia. Spróbuj ponownie.");
    }
  } catch {
    avatarError.value = "Nie udało się zapisać zdjęcia. Spróbuj ponownie.";
  } finally {
    busy.value = false;
  }
}

async function remove(): Promise<void> {
  if (busy.value) {
    return;
  }
  busy.value = true;
  avatarError.value = null;
  try {
    const { response } = await getApiClient().DELETE("/api/v1/admin/profile/avatar");
    if (response.ok && auth.staff) {
      auth.staff.avatar = null;
      toast.success("Przywrócono domyślny awatar.");
    } else {
      avatarError.value = "Nie udało się usunąć zdjęcia. Spróbuj ponownie.";
    }
  } catch {
    avatarError.value = "Nie udało się usunąć zdjęcia. Spróbuj ponownie.";
  } finally {
    busy.value = false;
  }
}

/** Password and TOTP are changed on the pages of Keycloak (application initiated action), then back on the profile. */
async function keycloakAction(action: "UPDATE_PASSWORD" | "CONFIGURE_TOTP"): Promise<void> {
  try {
    await getUserManager().signinRedirect({ extraQueryParams: { kc_action: action }, state: { returnTo: "/profile" } });
  } catch {
    toast.error("Nie udało się przejść do serwera logowania. Spróbuj ponownie.");
  }
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      title="Profil"
      :crumbs="[{ label: 'Profil' }]"
    />

    <Alert
      v-if="auth.error"
      variant="destructive"
    >
      <AlertDescription>{{ auth.error }}</AlertDescription>
    </Alert>
    <Skeleton
      v-else-if="!staff"
      data-testid="profile-loading"
      class="h-80 w-full"
    />

    <div
      v-if="staff"
      class="grid gap-3 xl:grid-cols-2 xl:items-start"
    >
      <FormSection title="Dane osobowe">
        <div class="flex flex-wrap items-center gap-4">
          <StaffAvatar
            :avatar="staff.avatar"
            size="size-24"
          />
          <div class="flex flex-col gap-2">
            <div class="flex flex-wrap gap-2">
              <Button
                type="button"
                data-testid="avatar-upload"
                :aria-disabled="busy || undefined"
                @click="pick"
              >
                <Upload aria-hidden="true" />
                {{ staff.avatar ? "Zmień zdjęcie" : "Dodaj zdjęcie" }}
              </Button>
              <Button
                v-if="staff.avatar"
                type="button"
                variant="outline"
                data-testid="avatar-remove"
                :aria-disabled="busy || undefined"
                @click="remove"
              >
                <Trash2 aria-hidden="true" />
                Usuń zdjęcie
              </Button>
            </div>
            <p class="text-xs text-muted-foreground">
              JPEG, PNG, WebP, AVIF albo HEIC, najwyżej 10 MB.
            </p>
            <input
              ref="fileInput"
              type="file"
              class="sr-only"
              tabindex="-1"
              aria-label="Zdjęcie profilowe"
              accept="image/jpeg,image/png,image/webp,image/avif,image/heic"
              data-testid="avatar-file"
              @change="upload"
            >
          </div>
        </div>
        <p
          role="status"
          data-testid="avatar-error"
          :class="avatarError ? 'text-sm text-status-danger' : 'sr-only'"
        >
          {{ avatarError ?? "" }}
        </p>

        <dl
          data-testid="profile"
          class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-sm"
        >
          <dt class="text-muted-foreground">
            Imię i nazwisko
          </dt>
          <dd
            data-testid="profile-name"
            class="min-w-0 break-words"
          >
            {{ staff.name ?? NO_VALUE }}
          </dd>
          <dt class="text-muted-foreground">
            Login
          </dt>
          <dd class="min-w-0 break-all">
            {{ staff.username }}
          </dd>
          <dt class="text-muted-foreground">
            E-mail
          </dt>
          <dd
            data-testid="profile-email"
            class="min-w-0 break-all"
          >
            {{ staff.email ?? NO_VALUE }}
          </dd>
          <dt class="text-muted-foreground">
            Role
          </dt>
          <dd
            data-testid="profile-roles"
            class="min-w-0"
          >
            {{ staff.roles.length > 0 ? staff.roles.map(roleLabel).join(", ") : NO_VALUE }}
          </dd>
        </dl>
        <p class="text-xs text-muted-foreground">
          Dane osobowe i role zmienia administrator w zakładce Pracownicy.
        </p>
      </FormSection>

      <div class="flex flex-col gap-3">
        <FormSection title="Bezpieczeństwo">
          <p class="text-sm text-muted-foreground">
            Hasło i aplikację uwierzytelniającą zmienisz na stronie serwera logowania; potem wrócisz do profilu.
          </p>
          <div class="flex flex-wrap gap-2">
            <Button
              type="button"
              variant="outline"
              data-testid="change-password"
              @click="keycloakAction('UPDATE_PASSWORD')"
            >
              <KeyRound aria-hidden="true" />
              Zmień hasło
            </Button>
            <Button
              type="button"
              variant="outline"
              data-testid="configure-totp"
              @click="keycloakAction('CONFIGURE_TOTP')"
            >
              <ShieldCheck aria-hidden="true" />
              Skonfiguruj TOTP od nowa
            </Button>
          </div>
        </FormSection>

        <FormSection title="Wygląd">
          <fieldset class="flex flex-wrap gap-2">
            <legend class="sr-only">
              Motyw
            </legend>
            <label
              v-for="choice in THEMES"
              :key="choice.value"
              :class="['flex cursor-pointer items-center gap-2 rounded-md border px-3 py-2 text-sm has-focus-visible:ring-2 has-focus-visible:ring-ring', theme === choice.value ? 'border-interface bg-interface-soft text-foreground' : '']"
            >
              <input
                v-model="theme"
                type="radio"
                name="theme"
                class="sr-only"
                :value="choice.value"
                :data-testid="`theme-${choice.value}`"
              >
              <component
                :is="choice.icon"
                class="size-4"
                aria-hidden="true"
              />
              {{ choice.label }}
            </label>
          </fieldset>
        </FormSection>
      </div>
    </div>
  </div>
</template>
