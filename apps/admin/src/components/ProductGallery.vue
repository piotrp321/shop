<script setup lang="ts">
import { ChevronLeft, ChevronRight, ImageIcon } from "lucide-vue-next";
import { computed, ref, useId, watch } from "vue";
import type { components } from "@/api/schema";
import { Button } from "@/components/ui/button";
import { thumbnailSources } from "@/products/thumbnail";

type ImageView = components["schemas"]["ImageViewResponse"];

export interface GalleryImage {
  alt: string;
  /** The small size of the strip. */
  preview: ImageView;
  /** The size of the main picture. */
  large: ImageView;
}

/**
 * The gallery of the product preview (the slider of the `product-details` screen of Paces): the main picture in the
 * `large` size, the strip of `preview` thumbnails under it (the shown one at full opacity, the others dimmed) and the
 * arrows on the picture. The keyboard: ArrowLeft and ArrowRight (also Home and End) change the picture when the focus is
 * anywhere in the gallery; the thumbnails are buttons. A change of the pictures (another product, a read after an action)
 * starts again at the first one. Without pictures the gallery shows a placeholder.
 */
const props = defineProps<{ images: GalleryImage[]; name: string }>();

const current = ref(0);
watch(
  () => props.images,
  () => {
    current.value = 0;
  },
);

const statusId = useId();
const count = computed(() => props.images.length);
const shown = computed(() => props.images[current.value] ?? null);
const main = computed(() => (shown.value ? thumbnailSources(shown.value.large.variants) : null));

function go(index: number): void {
  if (count.value > 0) {
    current.value = (index + count.value) % count.value;
  }
}

function onKeydown(event: KeyboardEvent): void {
  if (event.altKey || event.ctrlKey || event.metaKey || count.value < 2) {
    return;
  }
  switch (event.key) {
    case "ArrowLeft":
      go(current.value - 1);
      break;
    case "ArrowRight":
      go(current.value + 1);
      break;
    case "Home":
      go(0);
      break;
    case "End":
      go(count.value - 1);
      break;
    default:
      return;
  }
  event.preventDefault();
}
</script>

<template>
  <div
    role="group"
    aria-roledescription="galeria"
    :aria-label="`Zdjęcia: ${name}`"
    data-testid="gallery"
    class="flex flex-col gap-4"
    @keydown="onKeydown"
  >
    <div class="relative aspect-square w-full overflow-hidden rounded-lg bg-background">
      <img
        v-if="main"
        :key="current"
        data-testid="gallery-main"
        class="size-full object-contain"
        :src="main.src"
        :srcset="main.srcset"
        sizes="(min-width: 1024px) 33vw, 100vw"
        :alt="shown?.alt || name"
      >
      <span
        v-else
        data-testid="gallery-placeholder"
        class="flex size-full items-center justify-center text-muted-foreground"
      >
        <ImageIcon
          class="size-12"
          aria-hidden="true"
        />
        <span class="sr-only">Produkt nie ma zdjęć.</span>
      </span>
      <template v-if="count > 1">
        <Button
          type="button"
          variant="outline"
          size="icon"
          data-testid="gallery-previous"
          class="absolute top-1/2 left-2 -translate-y-1/2 rounded-full"
          aria-label="Poprzednie zdjęcie"
          @click="go(current - 1)"
        >
          <ChevronLeft aria-hidden="true" />
        </Button>
        <Button
          type="button"
          variant="outline"
          size="icon"
          data-testid="gallery-next"
          class="absolute top-1/2 right-2 -translate-y-1/2 rounded-full"
          aria-label="Następne zdjęcie"
          @click="go(current + 1)"
        >
          <ChevronRight aria-hidden="true" />
        </Button>
      </template>
    </div>
    <p
      :id="statusId"
      class="sr-only"
      role="status"
      data-testid="gallery-status"
    >
      {{ count > 0 ? `Zdjęcie ${current + 1} z ${count}` : "" }}
    </p>
    <ul
      v-if="count > 1"
      class="flex flex-wrap items-center justify-center gap-3"
    >
      <li
        v-for="(image, index) in images"
        :key="index"
      >
        <button
          type="button"
          data-testid="gallery-thumb"
          class="block cursor-pointer overflow-hidden rounded-sm border border-separator transition-opacity"
          :class="index === current ? 'border-interface opacity-100' : 'opacity-50 hover:opacity-100'"
          :aria-label="`Zdjęcie ${index + 1} z ${count}`"
          :aria-current="index === current ? 'true' : undefined"
          @click="go(index)"
        >
          <img
            class="size-12 object-cover"
            :src="thumbnailSources(image.preview.variants)?.src"
            alt=""
            width="48"
            height="48"
          >
        </button>
      </li>
    </ul>
  </div>
</template>
