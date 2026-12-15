<script setup lang="ts">
import { Minus, Pencil, Plus } from "lucide-vue-next";
import { computed, nextTick, ref } from "vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { formatDateTime } from "@/prices/format";
import { historyLines, kindLabel } from "./historyLines";
import type { CatalogGroup } from "./permissionTree";
import { type HistorySubject, useAccessHistory } from "./useAccessHistory";

/**
 * The history of access changes of a role or a staff member, newest first: when, who, what kind of change and its
 * lines. It loads when mounted (the tab content mounts when opened); „Pokaż starsze” reads the next page and keeps the
 * focus on the first entry it added.
 */
const props = defineProps<{ subject: HistorySubject; catalog: CatalogGroup[] | null }>();

const history = useAccessHistory(() => props.subject, true);
const list = ref<HTMLElement | null>(null);
const entries = computed(() =>
  history.items.value.map((change) => ({ change, lines: historyLines(change.before, change.after, props.catalog) })),
);

async function showOlder() {
  const before = history.items.value.length;
  await history.more();
  await nextTick();
  list.value?.querySelectorAll<HTMLElement>("[data-history-entry]")[before]?.focus();
}
</script>

<template>
  <div
    class="flex flex-col gap-3 p-4"
    data-testid="access-history"
  >
    <Alert
      v-if="history.error.value"
      variant="destructive"
      data-testid="history-error"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ history.error.value }}</span>
        <Button
          variant="outline"
          size="sm"
          @click="history.retry()"
        >
          Spróbuj ponownie
        </Button>
      </AlertDescription>
    </Alert>

    <div
      v-if="!history.loaded.value && history.loading.value"
      data-testid="history-loading"
      class="flex flex-col gap-3"
    >
      <Skeleton
        v-for="index in 3"
        :key="index"
        class="h-16"
      />
    </div>
    <p
      v-else-if="history.loaded.value && entries.length === 0"
      data-testid="history-empty"
      class="py-6 text-center text-sm text-muted-foreground"
    >
      Nie ma jeszcze zmian.
    </p>

    <ol
      v-if="entries.length > 0"
      ref="list"
      class="flex flex-col"
      aria-label="Historia zmian"
    >
      <li
        v-for="{ change, lines } in entries"
        :key="change.id"
        data-history-entry
        data-testid="history-entry"
        tabindex="-1"
        class="relative border-l border-separator pb-5 pl-5 outline-none last:pb-0 focus-visible:outline-2"
      >
        <span
          class="absolute top-1 -left-1.25 size-2.5 rounded-full bg-interface"
          aria-hidden="true"
        />
        <p class="text-sm font-semibold text-heading">
          {{ kindLabel(change.action) }}
        </p>
        <p class="text-xs text-muted-foreground">
          <time :datetime="change.occurredAt">{{ formatDateTime(change.occurredAt) }}</time>
          · {{ change.actorName }}
        </p>
        <ul
          v-if="lines.length > 0"
          class="mt-2 flex flex-col gap-1 text-sm"
        >
          <li
            v-for="line in lines"
            :key="line.text"
            class="flex items-start gap-2"
          >
            <Plus
              v-if="line.kind === 'added'"
              class="mt-0.5 size-4 shrink-0 text-status-success"
              aria-hidden="true"
            />
            <Minus
              v-else-if="line.kind === 'removed'"
              class="mt-0.5 size-4 shrink-0 text-destructive"
              aria-hidden="true"
            />
            <Pencil
              v-else
              class="mt-0.5 size-4 shrink-0 text-muted-foreground"
              aria-hidden="true"
            />
            <span class="min-w-0 break-words">{{ line.text }}</span>
          </li>
        </ul>
      </li>
    </ol>

    <div
      v-if="history.hasMore()"
      class="flex justify-center"
    >
      <Button
        variant="outline"
        size="sm"
        data-testid="history-more"
        :aria-disabled="history.loading.value ? 'true' : undefined"
        @click="!history.loading.value && showOlder()"
      >
        {{ history.loading.value ? "Wczytuję…" : "Pokaż starsze" }}
      </Button>
    </div>
  </div>
</template>
