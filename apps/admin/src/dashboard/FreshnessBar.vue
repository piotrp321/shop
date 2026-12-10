<script setup lang="ts">
import { RefreshCw } from "lucide-vue-next";
import CardHeader from "@/components/CardHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { formatFetchTime } from "./useDashboard";

/**
 * The freshness of the data of a dashboard screen (docs/features/dashboard-data-freshness/spec.md): the time of the
 * last successful fetch, „Odśwież”, and the error that names the time of the data still shown.
 */
withDefaults(defineProps<{ updatedAt: Date | null; loading: boolean; error: string | null; title?: string }>(), {
  title: "Aktualność danych",
});
defineEmits<{ refresh: [] }>();
</script>

<template>
  <Card class="gap-0 py-0">
    <CardHeader
      :title="title"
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
      <AlertDescription>{{ error }}</AlertDescription>
    </Alert>
  </Card>
</template>
