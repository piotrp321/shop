<script setup lang="ts">
import { Eye, EyeOff, ExternalLink, Pencil } from "lucide-vue-next";
import { computed, nextTick, ref } from "vue";
import { RouterLink, useRoute } from "vue-router";
import { toast } from "vue-sonner";
import CardHeader from "@/components/CardHeader.vue";
import ConfirmDialog from "@/components/ConfirmDialog.vue";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import PageHeader from "@/components/PageHeader.vue";
import ProductGallery from "@/components/ProductGallery.vue";
import RatingStars from "@/components/RatingStars.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { can } from "@/auth/permissions";
import { offerChangeLabel } from "@/products/offerAccess";
import { type CategoryTreeNode, useCategoryTree } from "@/composables/useCategoryTree";
import { readUrl } from "@/config";
import { focusAfterAction } from "@/lib/focus";
import { formatDateTime, formatMoney, formatMoneyRange } from "@/prices/format";
import { productStoreUrl } from "@/products/storeUrl";
import { useProductDetail } from "@/products/useProductDetail";
import { useAuthStore } from "@/stores/auth";

/**
 * The preview of a product (`/products/:id`, the `product-details` screen of Paces): the gallery and the actions on the
 * left, the facts, the price, the descriptions, the parameters and the variants on the right. Read only; the form is
 * `/products/:id/edit`. „Wycofaj z publikacji” asks first (`ConfirmDialog`); the actions are for the staff who manage
 * products (the API checks it too).
 */
const route = useRoute();
const auth = useAuthStore();
const storeUrl = readUrl("VITE_STORE_URL");
const productId = () => String(route.params.id);
const { product, loading, error, notFound, busy, priceStock, load, publish, unpublish } = useProductDetail(productId);
const { nodes: categories } = useCategoryTree();

const canManage = computed(() => can(auth.staff, "catalog.products.manage"));
// Prices and stocks are changed on the card „Ceny i stany” of the form, which a staff member without
// catalog.products.manage sees read-only with that card working (docs/features/staff-rbac/spec.md, „Panel”).
const editLabel = computed(() => (canManage.value ? "Edytuj" : offerChangeLabel(auth.staff)));
// The reviews screen is for the staff who moderate; the others see the rating and the count without a link.
const canOpenReviews = computed(() => can(auth.staff, "catalog.reviews.moderate"));
const header = ref<InstanceType<typeof PageHeader> | null>(null);
const publishButton = ref<InstanceType<typeof Button> | null>(null);
const unpublishButton = ref<InstanceType<typeof Button> | null>(null);
const confirmOpen = ref(false);
const actionError = ref<string | null>(null);
const expanded = ref(false);

const title = computed(() => (product.value ? product.value.name : notFound.value ? "Nie znaleziono produktu" : error.value ? "Nie udało się wczytać produktu" : "Produkt"));
const crumbs = computed(() => [{ label: "Katalog" }, { label: "Produkty", to: { name: "products" } }, { label: product.value?.name ?? "Produkt" }]);

function categoryName(nodes: CategoryTreeNode[], id: string): string | null {
  for (const node of nodes) {
    if (node.key === id) {
      return node.label;
    }
    const inside = categoryName(node.children, id);
    if (inside !== null) {
      return inside;
    }
  }
  return null;
}
const category = computed(() => (product.value ? categoryName(categories.value, product.value.mainCategoryId) : null));

const images = computed(() => (product.value?.images ?? []).map((image) => ({ alt: image.alt, preview: image.preview, large: image.large })));
const published = computed(() => product.value?.status === "published");

/** The badge and the price are the API's, by the rule of the list: the preview says what the list says. */
const availability = computed(() =>
  product.value ? (product.value.purchasable ? { label: "Dostępny", variant: "success" as const } : { label: "Niedostępny", variant: "danger" as const }) : null,
);

const priceText = computed(() => (product.value?.price ? formatMoneyRange(product.value.price.from, product.value.price.to, "PLN") : null));

function opinions(count: number): string {
  const mod10 = count % 10;
  const mod100 = count % 100;
  const noun = count === 1 ? "opinia" : mod10 >= 2 && mod10 <= 4 && (mod100 < 12 || mod100 > 14) ? "opinie" : "opinii";
  return `${count} ${noun}`;
}

const paragraphs = computed(() => (product.value?.description ?? "").split(/\n{2,}/).filter((text) => text.trim() !== ""));
const collapsible = computed(() => paragraphs.value.length > 1 || (product.value?.description.length ?? 0) > 240);

// The date of the publication, and the time next to it smaller and greyed, like Paces; `formatDateTime` is Europe/Warsaw.
function publishedParts(moment: string): { date: string; time: string | null } {
  const [date = "", time] = formatDateTime(moment).split(", ");
  return { date, time: time ?? null };
}

interface Fact {
  key: string;
  label: string;
  value: string | { date: string; time: string | null };
  /** The code is one long word: it breaks anywhere and the full text is in `title`. */
  wrap?: string;
}

const facts = computed<Fact[]>(() => {
  const current = product.value;
  if (!current) {
    return [];
  }
  return [
    { key: "code", label: "Kod", value: current.code, wrap: "break-all" },
    { key: "category", label: "Kategoria", value: category.value ?? "—" },
    { key: "brand", label: "Marka", value: current.brand || "—" },
    { key: "published", label: "Opublikowano", value: current.firstPublishedAt ? publishedParts(current.firstPublishedAt) : "—" },
    { key: "variants", label: "Warianty", value: String(current.variants.length) },
  ];
});

interface VariantRow {
  id: string;
  options: string;
  sku: string;
  ean: string;
  price: string;
  available: string;
}

const variantRows = computed<VariantRow[]>(() =>
  (product.value?.variants ?? []).map((variant) => {
    const row = priceStock.rows.value.find((candidate) => candidate.variantId === variant.variantId);
    return {
      id: variant.variantId,
      options: variant.values.length > 0 ? variant.values.join(" / ") : "Domyślny",
      sku: variant.sku || "—",
      ean: variant.ean || "—",
      price: row?.price ? formatMoney(row.price.gross, row.price.currency) : "—",
      available: row?.stock ? String(row.stock.available) : "—",
    };
  }),
);
const ALL_COLUMNS: ListColumn<VariantRow>[] = [
  { key: "options", header: "Opcje", main: true },
  { key: "sku", header: "SKU", hideBelow: "md", text: (row) => row.sku },
  { key: "ean", header: "EAN", hideBelow: "lg", text: (row) => row.ean },
  { key: "price", header: "Cena", align: "right", hideBelow: "md", text: (row) => row.price },
  { key: "available", header: "Dostępne", align: "right", hideBelow: "md", text: (row) => row.available },
];
// A group the staff member may not see has no column, not a dash for every variant.
const columns = computed(() =>
  ALL_COLUMNS.filter((column) => (column.key !== "price" || priceStock.showsPrices.value) && (column.key !== "available" || priceStock.showsStock.value)),
);


function elementOf(target: { $el: unknown } | null): HTMLElement | null {
  return (target?.$el as HTMLElement | undefined) ?? null;
}

// The button of the action is replaced by the opposite one, so the focus goes to the H1 when the trigger is gone.
async function finish(result: Awaited<ReturnType<typeof publish>>, trigger: HTMLElement | null): Promise<boolean> {
  if (result.status === "done") {
    actionError.value = null;
    toast.success(result.message);
    await nextTick();
    focusAfterAction(trigger, header.value?.heading ?? null);
    return true;
  }
  actionError.value = result.message;
  return false;
}

function askToWithdraw(): void {
  actionError.value = null;
  confirmOpen.value = true;
}

async function onPublish(): Promise<void> {
  await finish(await publish(), elementOf(publishButton.value));
}

async function onUnpublish(): Promise<void> {
  const trigger = elementOf(unpublishButton.value);
  if (await finish(await unpublish(), trigger)) {
    confirmOpen.value = false;
  }
}
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      ref="header"
      :title="title"
      :crumbs="crumbs"
    />

    <Alert
      v-if="notFound"
      data-testid="not-found"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>Ten produkt nie istnieje.</span>
        <Button
          as-child
          variant="outline"
          size="sm"
        >
          <RouterLink
            data-testid="to-list"
            :to="{ name: 'products' }"
          >
            Wróć do listy produktów
          </RouterLink>
        </Button>
      </AlertDescription>
    </Alert>

    <Alert
      v-else-if="error"
      data-testid="load-error"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ error }}</span>
        <Button
          type="button"
          variant="outline"
          size="sm"
          data-testid="retry"
          @click="load"
        >
          Spróbuj ponownie
        </Button>
      </AlertDescription>
    </Alert>

    <Skeleton
      v-else-if="loading && !product"
      class="h-96 w-full"
    />

    <section
      v-else-if="product"
      aria-label="Podgląd produktu"
      class="rounded-lg bg-card p-5"
    >
      <div class="grid grid-cols-1 gap-5 lg:grid-cols-3">
        <div class="flex flex-col gap-5 lg:sticky lg:top-20 lg:self-start">
          <ProductGallery
            :images="images"
            :name="product.name"
          />
          <div class="flex flex-wrap justify-center gap-2">
            <Button
              v-if="editLabel !== null"
              as-child
              variant="secondary"
            >
              <RouterLink
                data-testid="edit"
                :to="{ name: 'product-edit', params: { id: product.id } }"
              >
                <Pencil aria-hidden="true" />
                {{ editLabel }}
              </RouterLink>
            </Button>
            <Button
              v-if="canManage && product.status === 'draft'"
              ref="publishButton"
              type="button"
              variant="success"
              data-testid="publish"
              :aria-disabled="busy ? 'true' : undefined"
              @click="!busy && onPublish()"
            >
              <Eye aria-hidden="true" />
              Opublikuj
            </Button>
            <Button
              v-if="canManage && product.status === 'published'"
              ref="unpublishButton"
              type="button"
              variant="destructive"
              data-testid="unpublish"
              @click="askToWithdraw"
            >
              <EyeOff aria-hidden="true" />
              Wycofaj z publikacji
            </Button>
            <Button
              v-if="published"
              as-child
              variant="outline"
            >
              <a
                data-testid="store-preview"
                :href="productStoreUrl(storeUrl, product)"
                target="_blank"
                rel="noopener"
                :aria-label="`Podgląd w sklepie: ${product.name} (otwiera się w nowej karcie)`"
              >
                <ExternalLink aria-hidden="true" />
                Podgląd w sklepie
              </a>
            </Button>
          </div>
          <Alert
            v-if="actionError && !confirmOpen"
            data-testid="action-error"
            variant="destructive"
            role="alert"
          >
            <AlertDescription>{{ actionError }}</AlertDescription>
          </Alert>
        </div>

        <div class="flex min-w-0 flex-col gap-5 lg:col-span-2 lg:p-7.5">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <Badge
              v-if="availability"
              data-testid="availability"
              :variant="availability.variant"
              class="px-3 py-1.5 text-sm"
            >
              {{ availability.label }}
            </Badge>
            <span v-else />
            <div
              class="flex items-center gap-1 text-base"
              data-testid="rating"
            >
              <template v-if="product.rating">
                <RatingStars :average="product.rating.average" />
                <RouterLink
                  v-if="canOpenReviews"
                  data-testid="reviews-link"
                  class="ms-1 font-medium hover:text-interface"
                  :to="{ name: 'reviews', query: { product: product.id, status: 'approved' } }"
                >
                  ({{ opinions(product.rating.count) }})
                </RouterLink>
                <span
                  v-else
                  data-testid="reviews-count"
                  class="ms-1 font-medium"
                >({{ opinions(product.rating.count) }})</span>
              </template>
              <span
                v-else
                class="text-sm text-muted-foreground"
              >Brak opinii</span>
            </div>
          </div>

          <h2
            data-testid="product-name"
            class="text-lg font-semibold break-words text-heading"
          >
            {{ product.name }}
          </h2>

          <dl class="grid grid-cols-2 gap-x-5 gap-y-4 md:grid-cols-4">
            <div
              v-for="fact in facts"
              :key="fact.key"
              :data-testid="`fact-${fact.key}`"
              class="min-w-0"
            >
              <dt class="mb-1 text-xs text-muted-foreground uppercase">
                {{ fact.label }}:
              </dt>
              <dd
                :class="['font-medium text-heading tabular-nums', fact.wrap ?? 'break-words']"
                :title="fact.wrap && typeof fact.value === 'string' ? fact.value : undefined"
              >
                <template v-if="typeof fact.value === 'string'">
                  {{ fact.value }}
                </template>
                <template v-else>
                  {{ fact.value.date }}
                  <template v-if="fact.value.time">
                    <span class="sr-only">,</span>
                    <span class="text-xs font-normal text-muted-foreground">{{ fact.value.time }}</span>
                  </template>
                </template>
              </dd>
            </div>
          </dl>

          <p
            v-if="priceText"
            data-testid="price"
            class="text-xl font-bold text-heading tabular-nums"
          >
            {{ priceText }}
          </p>
          <p
            v-else
            data-testid="price"
            class="text-sm text-muted-foreground"
          >
            Bez ceny
          </p>

          <div class="flex flex-col gap-3">
            <h3 class="text-xs text-muted-foreground uppercase">
              Opis produktu:
            </h3>
            <p
              v-if="product.shortDescription"
              data-testid="short-description"
              class="break-words whitespace-pre-line"
            >
              {{ product.shortDescription }}
            </p>
            <div
              v-if="paragraphs.length > 0"
              data-testid="description"
              class="space-y-3 break-words"
              :class="collapsible && !expanded ? 'line-clamp-4' : ''"
            >
              <p
                v-for="(text, index) in paragraphs"
                :key="index"
                class="whitespace-pre-line"
              >
                {{ text }}
              </p>
            </div>
            <p
              v-if="!product.shortDescription && paragraphs.length === 0"
              class="text-sm text-muted-foreground"
            >
              Produkt nie ma opisu.
            </p>
            <Button
              v-if="collapsible"
              type="button"
              variant="link"
              data-testid="toggle-description"
              class="h-auto self-start p-0"
              :aria-expanded="expanded"
              @click="expanded = !expanded"
            >
              {{ expanded ? "Pokaż mniej" : "Pokaż więcej" }}
            </Button>
          </div>

          <div
            v-if="product.parameters.length > 0"
            data-testid="parameters"
          >
            <h3 class="mb-2 font-medium text-heading">
              Szczegóły:
            </h3>
            <ul class="flex list-inside list-disc flex-col gap-1.25 ps-4">
              <li
                v-for="(parameter, index) in product.parameters"
                :key="index"
              >
                {{ parameter.name }}: {{ parameter.value }}
              </li>
            </ul>
          </div>

          <section
            aria-labelledby="variants-heading"
            class="overflow-hidden rounded-lg border border-dashed border-separator"
          >
            <CardHeader
              id="variants-heading"
              title="Warianty"
              as="h3"
            />
            <DataTable
              label="Warianty produktu"
              container-width
              :columns="columns"
              :rows="variantRows"
              :row-key="(row: VariantRow) => row.id"
              row-testid="variant-row"
              :loading="priceStock.loading.value"
              :loaded="priceStock.loaded.value"
              :error="priceStock.error.value"
              :forbidden="priceStock.forbidden.value"
              :retry="priceStock.load"
            >
              <template #cell-options="{ row }">
                <span class="font-medium break-words text-heading">{{ row.options }}</span>
              </template>
              <template #cell-sku="{ row }">
                {{ row.sku }}
              </template>
              <template #cell-ean="{ row }">
                {{ row.ean }}
              </template>
              <template #cell-price="{ row }">
                <span class="tabular-nums">{{ row.price }}</span>
              </template>
              <template #cell-available="{ row }">
                <span class="tabular-nums">{{ row.available }}</span>
              </template>
            </DataTable>
          </section>
        </div>
      </div>
    </section>

    <ConfirmDialog
      v-if="product"
      v-model:open="confirmOpen"
      :title="`Wycofać z publikacji „${product.name}”?`"
      description="Sklep przestanie pokazywać produkt i wróci on do szkiców. Możesz go opublikować ponownie."
      confirm-label="Wycofaj z publikacji"
      destructive
      :close-on-confirm="false"
      :busy="busy"
      :error="actionError"
      :fallback-focus="header?.heading ?? null"
      @confirm="onUnpublish"
    />
  </div>
</template>
