<script setup lang="ts">
import { Bell, CircleX, ClipboardCheck, Download, MessageSquareText, RotateCcw, TriangleAlert, Undo2, Upload } from "lucide-vue-next";
import { computed, onMounted, ref } from "vue";
import { useRouter } from "vue-router";
import { toast } from "vue-sonner";
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from "@/components/ui/dropdown-menu";
import { countLabel, notificationTarget, notificationText, relativeTime, type StaffNotification, useNotificationsStore } from "./notifications";

/** The bell of the topbar (Paces Minimal, notification dropdown; docs/features/staff-profile/spec.md, „Powiadomienia”). */
const { buttonClass } = defineProps<{ buttonClass: string }>();

const store = useNotificationsStore();
const router = useRouter();
const open = ref(false);

onMounted(() => store.startPolling());

const ICONS = {
  review_pending: MessageSquareText,
  return_request_submitted: Undo2,
  refund_required: RotateCcw,
  export_finished: Download,
  export_failed: TriangleAlert,
  export_cancelled: CircleX,
  import_awaiting_approval: ClipboardCheck,
  import_finished: Upload,
  import_finished_with_errors: TriangleAlert,
  import_failed: TriangleAlert,
  import_cancelled: CircleX,
} as const;

const name = computed(() => (store.unread > 0 ? `Powiadomienia, nieprzeczytane: ${countLabel(store.unread)}` : "Powiadomienia"));

function toggled(value: boolean): void {
  open.value = value;
  if (value) {
    void store.loadRecent();
  }
}

async function follow(notification: StaffNotification): Promise<void> {
  await router.push(notificationTarget(notification));
}

async function markAll(): Promise<void> {
  if (!(await store.markAllRead())) {
    toast.error("Nie udało się oznaczyć powiadomień jako przeczytanych.");
  }
}
</script>

<template>
  <DropdownMenu
    :modal="false"
    :open="open"
    @update:open="toggled"
  >
    <DropdownMenuTrigger
      data-testid="notifications"
      :aria-label="name"
      :class="['relative', buttonClass]"
    >
      <Bell
        class="size-5.5"
        aria-hidden="true"
      />
      <span
        v-if="store.unread > 0"
        data-testid="notifications-count"
        aria-hidden="true"
        class="absolute -top-1.5 -right-1.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-destructive px-1 text-menu-title leading-none font-semibold text-destructive-foreground"
      >{{ countLabel(store.unread) }}</span>
    </DropdownMenuTrigger>
    <DropdownMenuContent
      align="end"
      class="w-80 max-w-[calc(100vw-1rem)] p-0"
    >
      <div class="flex items-center justify-between border-b px-3 py-2">
        <h2 class="text-base font-semibold">
          Powiadomienia
        </h2>
        <span
          v-if="store.unread > 0"
          class="rounded bg-status-success-soft px-1.5 py-0.5 text-xs font-semibold text-status-success"
        >{{ countLabel(store.unread) }} nowych</span>
      </div>

      <div
        class="max-h-75 overflow-y-auto"
        aria-live="polite"
      >
        <p
          v-if="store.error"
          data-testid="notifications-error"
          class="px-4.5 py-3 text-sm text-status-danger"
        >
          {{ store.error }}
        </p>
        <p
          v-else-if="store.loading && store.recent.length === 0"
          class="px-4.5 py-3 text-sm text-muted-foreground"
        >
          Wczytywanie…
        </p>
        <p
          v-else-if="store.recent.length === 0"
          data-testid="notifications-empty"
          class="px-4.5 py-3 text-sm text-muted-foreground"
        >
          Nie masz powiadomień.
        </p>
        <DropdownMenuItem
          v-for="notification in store.recent"
          :key="notification.id"
          data-testid="notification"
          :data-read="notification.read || undefined"
          class="items-start gap-4 rounded-none px-4.5 py-3 whitespace-normal"
          @select="follow(notification)"
        >
          <span class="relative shrink-0">
            <span class="flex size-9 items-center justify-center rounded-full bg-muted">
              <component
                :is="ICONS[notification.type]"
                class="size-4.5"
                aria-hidden="true"
              />
            </span>
            <span
              v-if="!notification.read"
              class="absolute -top-1 -right-1 size-3 rounded-full border-2 border-popover bg-status-success"
            />
          </span>
          <span class="grow text-muted-foreground">
            <span :class="['text-foreground', notification.read ? '' : 'font-semibold']">{{ notificationText(notification) }}</span>
            <span
              v-if="!notification.read"
              class="sr-only"
            > (nieprzeczytane)</span>
            <br>
            <span class="text-xs">{{ relativeTime(notification.occurredAt) }}</span>
          </span>
        </DropdownMenuItem>
      </div>

      <DropdownMenuSeparator class="m-0" />
      <div class="flex">
        <DropdownMenuItem
          data-testid="notifications-mark-all"
          class="flex-1 justify-center rounded-none py-3 font-semibold"
          :disabled="store.unread === 0"
          @select.prevent="markAll"
        >
          Oznacz wszystkie jako przeczytane
        </DropdownMenuItem>
      </div>
      <DropdownMenuItem
        data-testid="notifications-all"
        class="justify-center rounded-none border-t py-3 font-bold underline underline-offset-2"
        @select="router.push({ name: 'notifications' })"
      >
        Wszystkie powiadomienia
      </DropdownMenuItem>
    </DropdownMenuContent>
  </DropdownMenu>
</template>
