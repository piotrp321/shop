<script setup lang="ts">
import { RefreshCw } from "lucide-vue-next";
import { nextTick, ref, watch } from "vue";
import { focusAfterAction } from "@/lib/focus";
import CardHeader from "@/components/CardHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { formatFetchTime } from "./useDashboard";

/**
 * The freshness of the data of a dashboard screen (docs/features/dashboard-data-freshness/spec.md): the time of the
 * last successful fetch, „Odśwież”, and the error that names the time of the data still shown.
 */
const props = defineProps<{ updatedAt: Date | null; loading: boolean; error: string | null }>();
const emit = defineEmits<{ refresh: [] }>();

const refreshButton = ref<InstanceType<typeof Button> | null>(null);
const retryButton = ref<InstanceType<typeof Button> | null>(null);
let retryTrigger: HTMLElement | null = null;

// A successful retry removes the message with its button: when the refresh ends, the focus goes back to the button
// while it is still there (the retry failed), otherwise to „Odśwież”, never to the body.
function retry() {
  retryTrigger = (retryButton.value?.$el as HTMLElement | undefined) ?? null;
  emit("refresh");
}

watch(
  () => props.loading,
  async (loading) => {
    if (loading || retryTrigger === null) {
      return;
    }
    const trigger = retryTrigger;
    retryTrigger = null;
    await nextTick();
    focusAfterAction(trigger, (refreshButton.value?.$el as HTMLElement | undefined) ?? null);
  },
);
</script>

<template>
  <Card class="gap-0 py-0">
    <CardHeader
      title="Aktualność danych"
      :class="error ? '' : 'border-b-0!'"
    >
      <template #actions>
        <div
          aria-live="polite"
          aria-atomic="true"
        >
          <span
            v-if="updatedAt"
            data-testid="updated-at"
            class="text-sm text-muted-foreground"
          >Dane z {{ formatFetchTime(updatedAt) }}</span>
        </div>
        <Button
          ref="refreshButton"
          type="button"
          variant="outline"
          data-testid="refresh"
          :aria-busy="loading"
          @click="$emit('refresh')"
        >
          <RefreshCw
            :class="{ 'animate-spin': loading }"
            aria-hidden="true"
          />
          Odśwież
        </Button>
      </template>
    </CardHeader>
    <Alert
      v-if="error"
      variant="destructive"
      data-testid="dashboard-error"
      class="m-5 w-auto"
    >
      <AlertDescription class="flex flex-wrap items-center gap-3">
        <span>{{ error }}</span>
        <Button
          ref="retryButton"
          type="button"
          variant="outline"
          size="sm"
          data-testid="dashboard-retry"
          @click="retry"
        >
          Spróbuj ponownie
        </Button>
      </AlertDescription>
    </Alert>
  </Card>
</template>
