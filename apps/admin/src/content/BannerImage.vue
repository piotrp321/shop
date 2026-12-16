<script setup lang="ts">
import { ImageIcon, RefreshCw, Upload, X } from "lucide-vue-next";
import { nextTick, ref } from "vue";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { focusAfterAction } from "@/lib/focus";
import { thumbnailSources } from "@/products/thumbnail";
import type { ImageVariants, UploadEntry, UploadStatus } from "@/products/useImageUpload";

/**
 * The photo of a banner: the preview (the signed variants the API gave, kadr 4:5), the button that chooses a file and the
 * result of the upload (the same mechanism as the photos of a product, `useImageUpload`; one file at a time). The result is
 * in a `role="status"` region that is always on the page.
 */
const props = defineProps<{
  variants: ImageVariants | null;
  alt: string;
  entries: UploadEntry[];
  /** The fields are off (a request runs). */
  disabled: boolean;
  /** The photo has an error from the API (422 at `imageKey`). */
  invalid: boolean;
  controlId: string;
  describedBy?: string;
}>();

const emit = defineEmits<{ add: [file: File]; retry: [id: number]; dismiss: [id: number] }>();

const input = ref<HTMLInputElement | null>(null);
const choose = ref<InstanceType<typeof Button> | null>(null);

const statusLabels: Record<UploadStatus, string> = { pending: "Oczekuje", uploading: "Wysyłanie", done: "Gotowe", failed: "Błąd" };
const statusVariants = { pending: "neutral", uploading: "info", done: "success", failed: "danger" } as const;

function chosen(event: Event): void {
  const target = event.target as HTMLInputElement;
  const file = target.files?.[0];
  // The same file can be chosen again after a failure.
  target.value = "";
  if (file !== undefined) {
    emit("add", file);
  }
}

// The button of a hidden result goes away with it: the focus goes to the button that chooses the photo.
async function dismiss(id: number): Promise<void> {
  emit("dismiss", id);
  await nextTick();
  focusAfterAction((choose.value?.$el as HTMLElement | undefined) ?? null, null);
}

const sources = () => (props.variants === null ? null : thumbnailSources(props.variants));
</script>

<template>
  <div class="flex flex-wrap items-start gap-4">
    <img
      v-if="sources()"
      data-testid="banner-preview"
      class="h-40 w-32 shrink-0 rounded-md object-cover"
      :src="sources()!.src"
      :srcset="sources()!.srcset"
      sizes="128px"
      width="128"
      height="160"
      :alt="alt"
    >
    <span
      v-else
      data-testid="banner-no-image"
      class="flex h-40 w-32 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground"
    >
      <ImageIcon
        class="size-6"
        aria-hidden="true"
      />
      <span class="sr-only">Brak zdjęcia</span>
    </span>
    <div class="flex min-w-48 flex-1 flex-col gap-2">
      <input
        ref="input"
        data-testid="banner-image-input"
        class="hidden"
        type="file"
        accept="image/jpeg,image/png,image/webp,image/avif,image/heic"
        tabindex="-1"
        aria-hidden="true"
        @change="chosen"
      >
      <div>
        <Button
          :id="controlId"
          ref="choose"
          type="button"
          variant="outline"
          data-testid="banner-choose-image"
          :disabled="disabled"
          :aria-describedby="describedBy"
          :aria-invalid="invalid ? 'true' : undefined"
          @click="input?.click()"
        >
          <Upload aria-hidden="true" />
          {{ variants === null ? "Wybierz zdjęcie" : "Zmień zdjęcie" }}
        </Button>
      </div>
      <div
        role="status"
        data-testid="banner-uploads"
      >
        <ul
          v-if="entries.length > 0"
          class="flex flex-col gap-2"
        >
          <li
            v-for="entry in entries"
            :key="entry.id"
            data-testid="upload-entry"
            class="flex flex-wrap items-center gap-x-3 gap-y-1"
          >
            <span class="font-semibold break-all">{{ entry.fileName }}</span>
            <Badge :variant="statusVariants[entry.status]">
              {{ statusLabels[entry.status] }}
            </Badge>
            <span
              v-if="entry.message"
              class="text-sm"
              :class="entry.status === 'failed' ? 'text-status-danger' : 'text-muted-foreground'"
            >{{ entry.message }}</span>
            <Button
              v-if="entry.status === 'failed' && entry.retryable"
              type="button"
              variant="outline"
              size="sm"
              data-testid="upload-retry"
              @click="emit('retry', entry.id)"
            >
              <RefreshCw aria-hidden="true" />
              Ponów
            </Button>
            <Button
              v-if="entry.status === 'done' || entry.status === 'failed'"
              type="button"
              variant="ghost"
              size="icon-sm"
              class="border-0 bg-transparent"
              data-testid="upload-dismiss"
              :aria-label="`Ukryj: ${entry.fileName}`"
              @click="dismiss(entry.id)"
            >
              <X aria-hidden="true" />
            </Button>
          </li>
        </ul>
      </div>
    </div>
  </div>
</template>
