<script setup lang="ts">
import { CircleCheck, CircleX, Star } from "lucide-vue-next";
import { computed, nextTick, ref } from "vue";
import { RouterLink } from "vue-router";
import { toast } from "vue-sonner";
import CsvExportButton from "@/components/list/CsvExportButton.vue";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import ListPager from "@/components/list/ListPager.vue";
import ListSelect from "@/components/list/ListSelect.vue";
import ListToolbar from "@/components/list/ListToolbar.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Card } from "@/components/ui/card";
import { SelectItem } from "@/components/ui/select";
import { canExport } from "@/csv/csvExport";
import { focusAfterAction } from "@/lib/focus";
import { formatDateTime } from "@/prices/format";
import { ratingText, reviewStatusLabel, type ReviewStatusFilter, STATUS_OPTIONS } from "@/reviews/format";
import { type Decision, EMPTY_MESSAGE, EMPTY_PENDING_MESSAGE, type ReviewItem, useReviewList } from "@/reviews/useReviewList";
import { useAuthStore } from "@/stores/auth";

/**
 * The reviews of the products (docs/features/reviews/spec.md, „Panel”): moderation straight on the list, without a
 * screen of details. „Opublikuj” and „Odrzuć” act at once with the version of the row; the moderator never changes the
 * text or the rating of the customer.
 */
const auth = useAuthStore();
const list = useReviewList();
const { query, status, filtered, saving, items, loading, loaded, error, forbidden, hasPrevious, hasNext, pageNumber, range, total } = list;

const statusText = computed(() => STATUS_OPTIONS.find((option) => option.value === status.value)?.label ?? "");
const emptyText = computed(() => (status.value === "pending" ? EMPTY_PENDING_MESSAGE : EMPTY_MESSAGE));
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

const productOf = (review: ReviewItem) => review.productName ?? DELETED_PRODUCT;

const columns = computed<ListColumn<ReviewItem>[]>(() => [
  { key: "product", header: "Produkt", main: true },
  { key: "author", header: "Autor", hideBelow: "md", text: (review) => review.authorName },
  { key: "review", header: "Opinia" },
  { key: "submittedAt", header: "Data", hideBelow: "lg", text: (review) => formatDateTime(review.submittedAt) },
  { key: "status", header: "Status" },
  { key: "actions", header: "Akcje", align: "right" },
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
      const message = decision === "approval" ? "Opinia opublikowana." : "Opinia odrzucona.";
      announcement.value = message;
      toast.success(message);
      await nextTick();
      focusAfterAction(trigger, header.value?.heading ?? null);
      break;
    }
    case "conflict":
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
      <ListToolbar
        :filtered="filtered"
        :per-page="query.perPage"
        @update:per-page="list.setPerPage"
        @clear="clearFilters"
      >
        <template #filters>
          <ListSelect
            label="Status"
            :model-value="status"
            :value-text="statusText"
            testid="status-filter"
            class="md:w-52"
            @update:model-value="selectStatus"
          >
            <SelectItem
              v-for="option in STATUS_OPTIONS"
              :key="option.value"
              :value="option.value"
            >
              {{ option.label }}
            </SelectItem>
          </ListSelect>
        </template>
        <template #actions>
          <CsvExportButton
            v-if="canExport(auth.staff, 'reviews') && !forbidden"
            type="reviews"
            :filters="list.exportFilters"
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
        <template #cell-product="{ row }">
          <RouterLink
            v-if="row.productName !== null"
            data-testid="review-product"
            class="rounded-sm font-bold break-words text-heading hover:underline"
            :to="{ name: 'product', params: { id: row.productId } }"
          >
            {{ row.productName }}
          </RouterLink>
          <span
            v-else
            data-testid="review-product"
            class="text-muted-foreground italic"
          >{{ DELETED_PRODUCT }}</span>
        </template>
        <template #cell-author="{ row }">
          <span
            data-testid="review-author"
            class="whitespace-nowrap"
          >{{ row.authorName }}</span>
        </template>
        <template #cell-review="{ row }">
          <div class="flex max-w-xs min-w-48 flex-col gap-2">
            <span
              class="flex items-center gap-1 text-status-warning"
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
              class="text-sm break-words whitespace-pre-line text-muted-foreground italic"
            >
              „{{ row.body }}”
            </p>
          </div>
        </template>
        <template #cell-submittedAt="{ row }">
          <span
            data-testid="review-submitted-at"
            class="whitespace-nowrap"
          >{{ formatDateTime(row.submittedAt) }}</span>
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
        class="border-t border-separator px-4 py-3"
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
