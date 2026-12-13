<script setup lang="ts">
import { onMounted, ref, watch } from "vue";
import { RouterLink } from "vue-router";
import { toast } from "vue-sonner";
import { getApiClient } from "@/api/client";
import FormSection from "@/components/FormSection.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { notificationTarget, notificationText, relativeTime, type StaffNotification, useNotificationsStore } from "@/notifications/notifications";
import { formatDateTime } from "@/prices/format";

/** All notifications of the last 30 days, newest first, 20 a page with „Pokaż starsze” (docs/features/staff-profile/spec.md). */
const PAGE = 20;
const store = useNotificationsStore();
const items = ref<StaffNotification[]>([]);
const next = ref<string | null>(null);
const loading = ref(false);
const error = ref<string | null>(null);

// A page answers only if no newer load started since (after "mark all" the list loads again from the first page).
let generation = 0;

async function load(before: string | null): Promise<void> {
  loading.value = true;
  error.value = null;
  const token = store.countToken();
  const page = ++generation;
  let data: { items: StaffNotification[]; unread: number; next?: string | null } | undefined;
  try {
    ({ data } = await getApiClient().GET("/api/v1/admin/notifications", { params: { query: { limit: PAGE, ...(before ? { before } : {}) } } }));
  } catch {
    data = undefined;
  }
  if (page !== generation) {
    return;
  }
  if (data) {
    items.value = before ? [...items.value, ...data.items] : data.items;
    next.value = data.next ?? null;
    store.applyCount(token, data.unread);
  } else {
    error.value = "Nie udało się wczytać powiadomień.";
  }
  loading.value = false;
}

watch(() => store.marks, () => load(null));

async function markAll(): Promise<void> {
  if (!(await store.markAllRead())) {
    toast.error("Nie udało się oznaczyć powiadomień jako przeczytanych.");
  }
}

onMounted(() => load(null));
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      title="Powiadomienia"
      :crumbs="[{ label: 'Powiadomienia' }]"
    />
    <FormSection
      title="Ostatnie 30 dni"
      aria-live="polite"
    >
      <template #actions>
        <Button
          type="button"
          variant="outline"
          data-testid="mark-all"
          :aria-disabled="store.unread === 0 || undefined"
          @click="store.unread > 0 && markAll()"
        >
          Oznacz wszystkie jako przeczytane
        </Button>
      </template>

      <Alert
        v-if="error"
        variant="destructive"
      >
        <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
          <span>{{ error }}</span>
          <Button
            type="button"
            variant="outline"
            size="sm"
            @click="load(items.length > 0 ? next : null)"
          >
            Spróbuj ponownie
          </Button>
        </AlertDescription>
      </Alert>
      <Skeleton
        v-if="loading && items.length === 0"
        class="h-40 w-full"
      />
      <p
        v-else-if="!error && items.length === 0"
        data-testid="empty"
        class="text-sm text-muted-foreground"
      >
        Nie masz powiadomień z ostatnich 30 dni.
      </p>

      <ul
        v-if="items.length > 0"
        class="-mx-5 divide-y"
      >
        <li
          v-for="notification in items"
          :key="notification.id"
          data-testid="notification"
          :data-read="notification.read || undefined"
        >
          <RouterLink
            :to="notificationTarget(notification)"
            class="flex items-start gap-4 px-5 py-3 hover:bg-muted focus-visible:bg-muted focus-visible:outline-2 focus-visible:outline-ring"
          >
            <span
              :class="['mt-1.5 size-2.5 shrink-0 rounded-full', notification.read ? 'bg-transparent' : 'bg-status-success']"
              aria-hidden="true"
            />
            <span class="grow">
              <span :class="['block text-sm', notification.read ? '' : 'font-semibold']">{{ notificationText(notification) }}<span
                v-if="!notification.read"
                class="sr-only"
              > (nieprzeczytane)</span></span>
              <span
                class="block text-xs text-muted-foreground"
                :title="formatDateTime(notification.occurredAt)"
              >{{ relativeTime(notification.occurredAt) }}, {{ formatDateTime(notification.occurredAt) }}</span>
            </span>
          </RouterLink>
        </li>
      </ul>

      <div
        v-if="next && items.length > 0"
        class="flex justify-center"
      >
        <Button
          type="button"
          variant="outline"
          data-testid="more"
          :aria-disabled="loading || undefined"
          @click="!loading && load(next)"
        >
          Pokaż starsze
        </Button>
      </div>
    </FormSection>
  </div>
</template>
