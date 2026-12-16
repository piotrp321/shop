<script setup lang="ts">
import { CircleCheck, CircleX, ImageIcon, Star, X } from "lucide-vue-next";
import { computed, nextTick, onMounted, ref } from "vue";
import { RouterLink } from "vue-router";
import { toast } from "vue-sonner";
import CsvExportButton from "@/components/list/CsvExportButton.vue";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import ListMenuButton from "@/components/list/ListMenuButton.vue";
import ListPager from "@/components/list/ListPager.vue";
import ListToolbar from "@/components/list/ListToolbar.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { can } from "@/auth/permissions";
import { canExport } from "@/csv/csvExport";
import { focusAfterAction } from "@/lib/focus";
import { thumbnailSources } from "@/products/thumbnail";
import { dateAndTime, ratingText, reviewStatusLabel, type ReviewStatusFilter, signatureInitials, STATUS_OPTIONS } from "@/reviews/format";
import ReviewSummary from "@/reviews/ReviewSummary.vue";
import { type Decision, EMPTY_MESSAGE, EMPTY_PENDING_MESSAGE, type ReviewItem, useReviewList } from "@/reviews/useReviewList";
import { useReviewSummary } from "@/reviews/useReviewSummary";
import { useAuthStore } from "@/stores/auth";

/**
 * The reviews of the products (docs/features/reviews/spec.md, „Panel”), as the reviews screen of Paces: one card with
 * the summary of the ratings of the shop, the toolbar („Na stronie”, „Eksportuj ▾”, the status menu) and the table.
 * Moderation is straight on the list, without a screen of details. „Opublikuj” and „Odrzuć” act at once with the
 * version of the row; the moderator never changes the text or the rating of the customer.
 */
const auth = useAuthStore();
// The product is shown by its name; the link needs the permission of the product screens.
const seesProducts = computed(() => can(auth.staff, "catalog.products.view"));
const list = useReviewList();
const ratings = useReviewSummary();
onMounted(() => void ratings.refresh());
const { query, status, product, filtered, saving, items, loading, loaded, error, forbidden, hasPrevious, hasNext, pageNumber, range, total } = list;

const statusText = computed(() => STATUS_OPTIONS.find((option) => option.value === status.value)?.label ?? "");
const emptyText = computed(() => (status.value === "pending" ? EMPTY_PENDING_MESSAGE : EMPTY_MESSAGE));
// The name of the product of the address comes with the rows (the API sends it in every review); without rows the chip only says „Produkt”.
const productChip = computed(() => {
  const name = items.value.find((review) => review.productId === product.value)?.productName;
  return name ? `Produkt: ${name}` : "Produkt";
});
const STARS = [1, 2, 3, 4, 5];
const DELETED_PRODUCT = "Produkt usunięty";

function selectStatus(value: unknown): void {
  const option = STATUS_OPTIONS.find((candidate) => candidate.value === value);
  if (option !== undefined) {
    conflict.value = null;
    list.setStatus(option.value as ReviewStatusFilter);
  }
}

function clearFilters(): void {
  conflict.value = null;
  list.clearFilters();
}

const statusOptions = STATUS_OPTIONS.map((option) => ({ value: option.value, label: option.label, testid: `status-option-${option.value}` }));

const productOf = (review: ReviewItem) => review.productName ?? DELETED_PRODUCT;
const thumbnailOf = (review: ReviewItem) => (review.productImage ? thumbnailSources(review.productImage.variants) : null);

// All the columns at every width, as the pattern: a narrow screen scrolls the table in its region.
const columns = computed<ListColumn<ReviewItem>[]>(() => [
  { key: "product", header: "Produkt", main: true },
  { key: "author", header: "Autor" },
  { key: "review", header: "Opinia" },
  { key: "submittedAt", header: "Data" },
  { key: "status", header: "Status" },
  { key: "actions", header: "Akcje" },
]);

/** The decisions that change the review: a published one can only be rejected, a rejected one only published. */
function actionsOf(review: ReviewItem): RowAction[] {
  const actions: RowAction[] = [];
  if (review.status !== "approved") {
    actions.push({ key: "approval", label: "Opublikuj", icon: CircleCheck, testid: "approve-review" });
  }
  if (review.status !== "rejected") {
    actions.push({ key: "rejection", label: "Odrzuć", icon: CircleX, testid: "reject-review" });
  }
  return actions;
}

const header = ref<InstanceType<typeof PageHeader> | null>(null);
// After a conflict the list is loaded again and the page says what happened.
const conflict = ref<string | null>(null);
const conflictAlert = ref<InstanceType<typeof Alert> | null>(null);
// The outcome of the last decision for the screen readers; the toast says it to the eye.
const announcement = ref("");

async function decide(review: ReviewItem, key: string, trigger: HTMLElement): Promise<void> {
  if (saving.value) {
    return;
  }
  const decision: Decision = key === "approval" ? "approval" : "rejection";
  announcement.value = "";
  const result = await list.decide(review, decision);
  switch (result.status) {
    case "saved": {
      conflict.value = null;
      void ratings.refresh();
      const message = decision === "approval" ? "Opinia opublikowana." : "Opinia odrzucona.";
      announcement.value = message;
      toast.success(message);
      await nextTick();
      focusAfterAction(trigger, header.value?.heading ?? null);
      break;
    }
    case "conflict":
      // The list was loaded again; the ratings may have changed with the decision of someone else.
      void ratings.refresh();
      conflict.value = result.message;
      await nextTick();
      (conflictAlert.value?.$el as HTMLElement | undefined)?.focus();
      break;
    case "failed":
      announcement.value = result.message;
      toast.error(result.message);
      break;
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <PageHeader
      ref="header"
      title="Opinie"
      :crumbs="[{ label: 'Katalog' }, { label: 'Opinie' }]"
    />

    <p
      class="sr-only"
      aria-live="polite"
      data-testid="reviews-announcement"
    >
      {{ announcement }}
    </p>

    <Alert
      v-if="conflict"
      ref="conflictAlert"
      data-testid="reviews-conflict"
      tabindex="-1"
    >
      <AlertDescription>{{ conflict }}</AlertDescription>
    </Alert>

    <Card class="gap-0 py-0">
      <ReviewSummary
        v-if="!ratings.forbidden.value && !forbidden"
        :summary="ratings.summary.value"
        :loading="ratings.loading.value"
        :error="ratings.error.value"
        @retry="ratings.refresh"
      />

      <ListToolbar
        :filtered="filtered"
        :per-page="query.perPage"
        @update:per-page="list.setPerPage"
        @clear="clearFilters"
      >
        <template
          v-if="product !== null"
          #filters
        >
          <Button
            type="button"
            variant="outline"
            data-testid="product-chip"
            :aria-label="`Usuń filtr: ${productChip}`"
            @click="list.clearProduct"
          >
            {{ productChip }}
            <X aria-hidden="true" />
          </Button>
        </template>
        <template #actions>
          <!-- The export has no filter of a product: it would export all the reviews of the status. -->
          <CsvExportButton
            v-if="canExport(auth.staff, 'reviews') && !forbidden"
            type="reviews"
            menu
            :filters="list.exportFilters"
          />
          <ListMenuButton
            :text="statusText"
            :label="`Status: ${statusText}`"
            :options="statusOptions"
            align="end"
            testid="status-filter"
            @select="selectStatus"
          />
        </template>
      </ListToolbar>

      <DataTable
        label="Lista opinii"
        :columns="columns"
        :rows="items"
        :row-key="(review: ReviewItem) => review.id"
        row-testid="review-row"
        error-testid="reviews-error"
        :loading="loading"
        :loaded="loaded"
        :error="error"
        :forbidden="forbidden"
        :retry="list.retry"
      >
        <template #lead="{ row }">
          <img
            v-if="thumbnailOf(row)"
            data-testid="review-product-image"
            class="size-11 shrink-0 rounded-sm object-cover"
            :src="thumbnailOf(row)!.src"
            :srcset="thumbnailOf(row)!.srcset"
            sizes="44px"
            width="44"
            height="44"
            alt=""
          >
          <span
            v-else
            data-testid="review-product-placeholder"
            class="flex size-11 shrink-0 items-center justify-center rounded-sm bg-muted text-muted-foreground"
          >
            <ImageIcon
              class="size-5"
              aria-hidden="true"
            />
          </span>
        </template>
        <template #cell-product="{ row }">
          <RouterLink
            v-if="row.productName !== null && seesProducts"
            data-testid="review-product"
            class="block min-w-32 rounded-sm font-medium break-words text-foreground transition-colors hover:text-interface"
            :to="{ name: 'product', params: { id: row.productId } }"
          >
            {{ row.productName }}
          </RouterLink>
          <span
            v-else-if="row.productName !== null"
            data-testid="review-product"
            class="block min-w-32 font-medium break-words text-foreground"
          >{{ row.productName }}</span>
          <span
            v-else
            data-testid="review-product"
            class="block min-w-32 text-muted-foreground italic"
          >{{ DELETED_PRODUCT }}</span>
        </template>
        <template #cell-author="{ row }">
          <span class="flex items-center gap-2.5">
            <span
              class="flex size-8 shrink-0 items-center justify-center rounded-full bg-interface-soft text-xs font-bold text-interface-hover"
              aria-hidden="true"
            >{{ signatureInitials(row.authorName) }}</span>
            <span
              data-testid="review-author"
              class="text-sm leading-tight font-medium whitespace-nowrap"
            >{{ row.authorName }}</span>
          </span>
        </template>
        <template #cell-review="{ row }">
          <div class="flex w-64 flex-col 2xl:w-80">
            <span
              class="flex items-center gap-1 text-rating"
              data-testid="review-rating"
            >
              <Star
                v-for="star in STARS"
                :key="star"
                aria-hidden="true"
                class="size-4"
                :class="star <= row.rating ? 'fill-current' : ''"
              />
              <span class="sr-only">{{ ratingText(row.rating) }}</span>
            </span>
            <p
              v-if="row.body !== null"
              data-testid="review-body"
              class="mt-2.5 text-sm break-words whitespace-pre-line text-muted-foreground italic"
            >
              „{{ row.body }}”
            </p>
          </div>
        </template>
        <template #cell-submittedAt="{ row }">
          <span
            data-testid="review-submitted-at"
            class="flex items-center gap-1 whitespace-nowrap"
          >
            {{ dateAndTime(row.submittedAt).date }}
            <span class="block text-xs text-muted-foreground">{{ dateAndTime(row.submittedAt).time }}</span>
          </span>
        </template>
        <template #cell-status="{ row }">
          <Badge
            data-testid="review-status"
            :variant="reviewStatusLabel(row.status).variant"
          >
            {{ reviewStatusLabel(row.status).label }}
          </Badge>
        </template>
        <template #cell-actions="{ row }">
          <RowActions
            :name="`opinia o ${productOf(row)}, ${row.authorName}`"
            :actions="actionsOf(row)"
            @select="(key, trigger) => decide(row, key, trigger)"
          />
        </template>
        <template #empty>
          <ListEmpty
            :filtered="filtered"
            :later-page="hasPrevious"
            :empty-text="emptyText"
            @clear="clearFilters"
          />
        </template>
      </DataTable>

      <div
        v-if="loaded && (items.length > 0 || hasPrevious)"
        class="border-t border-separator px-5 py-3.75"
      >
        <ListPager
          :has-previous="hasPrevious"
          :has-next="hasNext"
          :page-number="pageNumber"
          :range="range"
          :total="total"
          @previous="list.goPrevious"
          @next="list.goNext"
        />
      </div>
    </Card>
  </div>
</template>
