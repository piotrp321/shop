<script setup lang="ts">
import { computed, nextTick, ref, useId } from "vue";
import { toast } from "vue-sonner";
import ConfirmDialog from "@/components/ConfirmDialog.vue";
import FormSection from "@/components/FormSection.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { Switch } from "@/components/ui/switch";
import { focusAfterAction } from "@/lib/focus";
import { useLoginSettings } from "@/staff/useLoginSettings";
import { useAuthStore } from "@/stores/auth";

const { totpRequired, loading, error, forbidden, busy, retry, change } = useLoginSettings();
const auth = useAuthStore();

const section = ref<InstanceType<typeof FormSection> | null>(null);
const retryButton = ref<InstanceType<typeof Button> | null>(null);
const switchId = useId();
const hintId = useId();

// The text of an error is the colour of the status „danger” (#446): the contrast of the default one is lower on the card.
const ERROR_ALERT = "border-status-danger text-status-danger *:data-[slot=alert-description]:text-status-danger";

/** What the dialog says for each target state (docs/features/admin-totp/spec.md, „Panel”). */
const CHANGES = {
  on: {
    title: "Wymagać TOTP od wszystkich pracowników?",
    description:
      "Wszyscy pracownicy zostaną wylogowani, także Ty w tej sesji. Przy następnym logowaniu każdy pracownik bez wyjątku poda kod z aplikacji uwierzytelniającej, a kto jej nie ma, skonfiguruje ją.",
    confirm: "Wymagaj TOTP",
    done: "TOTP jest wymagane od wszystkich pracowników.",
  },
  off: {
    title: "Przestać wymagać TOTP?",
    description:
      "Pracownicy będą logowali się samym hasłem. Ich aplikacje uwierzytelniające zostają zapisane i wrócą do użycia po ponownym włączeniu obowiązku. Sesje trwają dalej.",
    confirm: "Przestań wymagać TOTP",
    done: "TOTP nie jest już wymagane.",
  },
} as const;

const target = ref<boolean | null>(null);
const dialogOpen = ref(false);
const dialogError = ref<string | null>(null);
const dialog = computed(() => CHANGES[target.value ? "on" : "off"]);
const showSkeleton = computed(() => totpRequired.value === null && loading.value && error.value === null);

/** The switch never changes by itself: it shows the state of the API, and a change goes through the dialog. */
function ask(required: boolean): void {
  target.value = required;
  dialogError.value = null;
  dialogOpen.value = true;
}

async function confirm(): Promise<void> {
  const required = target.value;
  if (required === null || busy.value) {
    return;
  }
  dialogError.value = null;
  const outcome = await change(required);
  if (!outcome.ok) {
    dialogError.value = outcome.message;
    return;
  }
  dialogOpen.value = false;
  toast.success(CHANGES[required ? "on" : "off"].done);
  if (required) {
    // Every session has ended, the current one too: the panel goes to the login.
    await auth.logout();
  }
}

function elementOf(target: { $el: unknown } | null): HTMLElement | undefined {
  return (target?.$el as HTMLElement | undefined) ?? undefined;
}

// After a retry the button is gone when it worked, so the focus goes to the heading of the card.
async function retryLoad(): Promise<void> {
  const trigger = elementOf(retryButton.value) ?? null;
  await retry();
  await nextTick();
  focusAfterAction(trigger, section.value?.heading ?? null);
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      title="Ustawienia logowania"
      :crumbs="[{ label: 'Ustawienia logowania' }]"
    />

    <FormSection
      ref="section"
      title="Logowanie pracowników"
      class="max-w-3xl"
    >
      <Skeleton
        v-if="showSkeleton"
        data-testid="settings-loading"
        class="h-16 w-full"
      />

      <Alert
        v-if="error"
        data-testid="settings-error"
        variant="destructive"
        :class="ERROR_ALERT"
      >
        <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
          <span>{{ error }}</span>
          <Button
            v-if="!forbidden"
            ref="retryButton"
            type="button"
            variant="outline"
            size="sm"
            data-testid="retry"
            @click="retryLoad"
          >
            Spróbuj ponownie
          </Button>
        </AlertDescription>
      </Alert>

      <div
        v-if="totpRequired !== null"
        class="flex items-start gap-3"
      >
        <Switch
          :id="switchId"
          data-testid="totp-required"
          class="mt-0.5"
          :model-value="totpRequired"
          :aria-describedby="hintId"
          @update:model-value="(value: boolean) => ask(value)"
        />
        <div class="flex min-w-0 flex-col gap-1">
          <label
            :for="switchId"
            class="text-sm font-semibold text-heading"
          >Wymagaj TOTP od wszystkich pracowników</label>
          <p
            :id="hintId"
            class="text-sm text-muted-foreground"
          >
            Pracownik bez indywidualnego wyjątku loguje się hasłem i kodem z aplikacji uwierzytelniającej. Wyjątki
            nadaje się na karcie pracownika.
          </p>
        </div>
      </div>
    </FormSection>

    <ConfirmDialog
      v-model:open="dialogOpen"
      :title="dialog.title"
      :description="dialog.description"
      :confirm-label="dialog.confirm"
      destructive
      :close-on-confirm="false"
      :busy="busy"
      :error="dialogError"
      :fallback-focus="section?.heading ?? null"
      @confirm="confirm"
    />
  </div>
</template>
