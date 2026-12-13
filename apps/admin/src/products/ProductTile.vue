<script setup lang="ts">
import { Image as ImageIcon, Pencil } from "lucide-vue-next";
import { RouterLink } from "vue-router";
import RatingStars from "@/components/RatingStars.vue";
import { Badge } from "@/components/ui/badge";
import { buttonVariants } from "@/components/ui/button";
import { cn } from "@/lib/utils";
import { formatMoneyRange } from "@/prices/format";
import { thumbnailSources } from "./thumbnail";
import type { ProductListItem } from "./useProductList";

/**
 * A tile of the product grid (the card of Paces): the image (the `listing` size the API gives for the grid), the name,
 * the stars with the count of the ratings, the price and, in the place of the basket button of the pattern, „Edytuj”
 * (only for a role that can change products). The status of a draft is a badge; the price is what the API worked out.
 */
defineProps<{ product: ProductListItem; canEdit: boolean }>();
</script>

<template>
  <article
    data-testid="product-tile"
    class="relative flex h-full flex-col rounded-lg border bg-card"
  >
    <Badge
      v-if="product.status === 'draft'"
      variant="warning"
      data-testid="tile-status"
      class="absolute top-3 left-3 z-10"
    >
      Szkic
    </Badge>
    <div class="flex flex-1 flex-col px-5 pt-5">
      <RouterLink
        :to="{ name: 'product', params: { id: product.id } }"
        :aria-label="product.name"
        tabindex="-1"
        class="mb-3 block aspect-square overflow-hidden rounded-md"
      >
        <img
          v-if="product.image && thumbnailSources(product.image.variants)"
          data-testid="tile-image"
          class="size-full object-cover"
          :src="thumbnailSources(product.image.variants)!.src"
          :srcset="thumbnailSources(product.image.variants)!.srcset"
          sizes="(min-width: 1024px) 20vw, (min-width: 768px) 40vw, 90vw"
          :alt="product.image.alt"
        >
        <span
          v-else
          data-testid="tile-placeholder"
          class="flex size-full items-center justify-center bg-muted text-muted-foreground"
        >
          <ImageIcon
            class="size-8"
            aria-hidden="true"
          />
        </span>
      </RouterLink>
      <h3 class="mb-2.5 text-sm font-semibold break-words text-heading">
        <RouterLink
          data-testid="tile-name"
          :to="{ name: 'product', params: { id: product.id } }"
          class="rounded-sm transition-colors hover:text-interface"
        >
          {{ product.name }}
        </RouterLink>
      </h3>
      <p
        v-if="product.rating"
        data-testid="tile-rating"
        class="mb-2 flex items-center gap-1.5 text-sm"
      >
        <RatingStars :average="product.rating.average" />
        <span class="font-semibold text-muted-foreground">({{ product.rating.count }})</span>
      </p>
    </div>
    <div class="flex items-center justify-between gap-2 px-5 pt-2 pb-5">
      <span
        data-testid="tile-price"
        :class="cn('text-sm font-semibold tabular-nums', product.price ? 'text-heading' : 'text-muted-foreground')"
      >{{ product.price ? formatMoneyRange(product.price.from, product.price.to, "PLN") : "—" }}</span>
      <RouterLink
        v-if="canEdit"
        data-testid="tile-edit"
        :to="{ name: 'product-edit', params: { id: product.id } }"
        :aria-label="`Edytuj: ${product.name}`"
        :class="cn(buttonVariants({ size: 'icon' }), 'size-7.75')"
      >
        <Pencil aria-hidden="true" />
      </RouterLink>
    </div>
  </article>
</template>
