<script setup lang="ts">
import { computed, nextTick, ref } from "vue";
import { RouterLink, useRoute } from "vue-router";
import { toast } from "vue-sonner";
import { can } from "@/auth/permissions";
import ConfirmDialog from "@/components/ConfirmDialog.vue";
import FormSection from "@/components/FormSection.vue";
import { Card } from "@/components/ui/card";
import { CalendarDays, PackageCheck, Truck, X } from "lucide-vue-next";
import PageHeader from "@/components/PageHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { focusAfterAction } from "@/lib/focus";
import { formatDateTime } from "@/prices/format";
import { actorLabel, statusLabel, warehouseRefLabel } from "@/stock-transfers/format";
import { NOT_FOUND_MESSAGE, type Shortage, type Transition, useStockTransferDetail } from "@/stock-transfers/useStockTransferDetail";
import { useAuthStore } from "@/stores/auth";

/**
 * A stock transfer (docs/features/stock-transfers/spec.md, „Panel”): its data, its lines, the steps it went through (who
 * and when) and the transitions its status allows, each confirmed in a dialog that says a refusal of the API itself (the
 * shortages of a dispatch as a list). The panel computes nothing; the transitions are offered only to admin and warehouse.
 */
const route = useRoute();
const transferId = () => String(route.params.id);
const detail = useStockTransferDetail(transferId);
const { transfer, loading, error, forbidden, notFound, busy } = detail;

const auth = useAuthStore();
const canChange = computed(() => can(auth.staff, "inventory.stock.change"));

const HEAD = "px-2.5 text-2xs font-bold tracking-wide whitespace-normal text-heading uppercase";

const header = ref<InstanceType<typeof PageHeader> | null>(null);
const summaryHeading = ref<HTMLElement | null>(null);
const retryButton = ref<InstanceType<typeof Button> | null>(null);

const title = computed(() => {
  if (transfer.value) {
    return `Przesunięcie ${transfer.value.number}`;
  }
  if (notFound.value) {
    return "Nie znaleziono przesunięcia";
  }
  return error.value ? "Nie udało się wczytać przesunięcia" : "Przesunięcie";
});
const crumbs = computed(() => [{ label: "Magazyn" }, { label: "Przesunięcia", to: { name: "stock-transfers" } }, { label: transfer.value?.number ?? "Przesunięcie" }]);
const showSkeleton = computed(() => transfer.value === null && loading.value && error.value === null && !notFound.value);
const status = computed(() => (transfer.value ? statusLabel(transfer.value.status) : null));

interface ActionText {
  button: string;
  title: (number: string) => string;
  description: string;
  confirm: string;
  done: (number: string) => string;
  destructive: boolean;
}

const ACTIONS: Record<Transition, ActionText> = {
  dispatch: {
    button: "Wydaj",
    title: (number) => `Wydać przesunięcie ${number}?`,
    description: "Sztuki wszystkich pozycji zejdą ze stanu magazynu źródłowego i będą w drodze, niedostępne do sprzedaży.",
    confirm: "Wydaj",
    done: (number) => `Wydano przesunięcie ${number}.`,
    destructive: false,
  },
  receive: {
    button: "Przyjmij",
    title: (number) => `Przyjąć przesunięcie ${number}?`,
    description: "Sztuki wszystkich pozycji trafią na stan magazynu docelowego.",
    confirm: "Przyjmij",
    done: (number) => `Przyjęto przesunięcie ${number}.`,
    destructive: false,
  },
  cancel: {
    button: "Anuluj",
    title: (number) => `Anulować przesunięcie ${number}?`,
    description: "Przesunięcia nie da się przywrócić. Sztuki w drodze wrócą na stan magazynu źródłowego.",
    confirm: "Anuluj przesunięcie",
    done: (number) => `Anulowano przesunięcie ${number}.`,
    destructive: true,
  },
};

// The transitions of the status, in the order of the buttons; the API decides whether one is still allowed.
const available = computed<Transition[]>(() => {
  switch (transfer.value?.status) {
    case "created":
      return ["dispatch", "cancel"];
    case "in_transit":
      return ["receive", "cancel"];
    default:
      return [];
  }
});
const showActions = computed(() => canChange.value && available.value.length > 0);

const steps = computed(() => {
  const current = transfer.value;
  if (current === null) {
    return [];
  }
  return [
    { key: "created", label: "Utworzone", step: current.created },
    { key: "dispatched", label: "Wydane", step: current.dispatched },
    { key: "received", label: "Przyjęte", step: current.received },
    { key: "cancelled", label: "Anulowane", step: current.cancelled },
  ].flatMap((entry) => (entry.step ? [{ key: entry.key, label: entry.label, at: entry.step.at, actor: actorLabel(entry.step.actorName) }] : []));
});

const actionsHeading = () => summaryHeading.value ?? header.value?.heading ?? null;

const ACTION_ICONS = { dispatch: Truck, receive: PackageCheck, cancel: X } as const;

async function retryLoad(): Promise<void> {
  const trigger = (retryButton.value?.$el as HTMLElement | undefined) ?? null;
  await detail.retry();
  await nextTick();
  focusAfterAction(trigger, header.value?.heading ?? null);
}

const confirming = ref<Transition | null>(null);
// What the dialog is about stays while it fades out, so its texts do not change.
const shown = ref<Transition>("dispatch");
const confirmError = ref<string | null>(null);
const shortages = ref<Shortage[]>([]);
const confirmOpen = computed({
  get: () => confirming.value !== null,
  set: (open: boolean) => {
    if (!open && !busy.value) {
      confirming.value = null;
    }
  },
});
const texts = computed(() => ACTIONS[shown.value]);
const number = computed(() => transfer.value?.number ?? "");

function ask(transition: Transition): void {
  confirmError.value = null;
  shortages.value = [];
  shown.value = transition;
  confirming.value = transition;
}

async function confirmTransition(): Promise<void> {
  const transition = confirming.value;
  if (transition === null || busy.value) {
    return;
  }
  confirmError.value = null;
  shortages.value = [];
  const result = await detail.change(transition);
  switch (result.status) {
    case "done":
      confirming.value = null;
      toast.success(ACTIONS[transition].done(result.transfer.number));
      break;
    case "failed":
      shortages.value = result.shortages;
      confirmError.value = result.message;
      break;
    case "unknown":
      confirmError.value = result.message;
      break;
    case "ignored":
      confirming.value = null;
      break;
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
        <span>{{ NOT_FOUND_MESSAGE }}</span>
        <Button
          as-child
          variant="outline"
          size="sm"
        >
          <RouterLink
            data-testid="to-list"
            :to="{ name: 'stock-transfers' }"
          >
            Wróć do listy przesunięć
          </RouterLink>
        </Button>
      </AlertDescription>
    </Alert>

    <Alert
      v-if="error"
      data-testid="transfer-error"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ error }}</span>
        <Button
          v-if="!forbidden"
          ref="retryButton"
          type="button"
          variant="outline"
          size="sm"
          data-testid="retry"
          @click="retryLoad"
        >
          Spróbuj ponownie
        </Button>
      </AlertDescription>
    </Alert>

    <Skeleton
      v-if="showSkeleton"
      data-testid="transfer-loading"
      class="h-80 w-full"
    />

    <!-- As the order details of the template: from 1280 px the transfer on the left, the side column of 320 px with the
         warehouses and the note on the right; below that one column. -->
    <div
      v-if="transfer"
      class="grid gap-3 xl:grid-cols-[minmax(0,1fr)_20rem] xl:items-start"
    >
      <div class="flex min-w-0 flex-col gap-3">
        <Card class="gap-0 py-0">
          <div class="flex flex-wrap items-start justify-between gap-4 border-b border-separator p-6">
            <div class="flex flex-col gap-1.5">
              <h2
                ref="summaryHeading"
                tabindex="-1"
                class="text-lg font-medium text-heading outline-none"
              >
                Przesunięcie {{ transfer.number }}
              </h2>
              <p class="flex items-center gap-1.5 text-xs text-muted-foreground">
                <CalendarDays
                  aria-hidden="true"
                  class="size-3.5"
                />
                <time :datetime="transfer.created.at">{{ formatDateTime(transfer.created.at) }}</time>
              </p>
              <Badge
                v-if="status"
                data-testid="transfer-status"
                class="self-start"
                :variant="status.variant"
              >
                {{ status.label }}
              </Badge>
            </div>
            <div
              v-if="showActions"
              data-testid="transfer-actions"
              class="flex flex-wrap gap-2"
            >
              <Button
                v-for="transition in available"
                :key="transition"
                type="button"
                :variant="transition === 'cancel' ? 'destructive' : 'interface'"
                :data-testid="`transition-${transition}`"
                :aria-disabled="busy ? 'true' : undefined"
                @click="ask(transition)"
              >
                <component
                  :is="ACTION_ICONS[transition]"
                  aria-hidden="true"
                />
                {{ ACTIONS[transition].button }}
              </Button>
            </div>
          </div>

          <div class="flex flex-col gap-4 p-6">
            <h3 class="text-base font-medium text-heading">
              Pozycje
            </h3>
            <div
              role="region"
              aria-label="Pozycje przesunięcia"
              tabindex="0"
              class="overflow-x-auto rounded-sm border border-separator"
            >
              <table
                data-testid="lines"
                class="w-full caption-bottom text-sm"
              >
                <TableHeader>
                  <TableRow class="bg-muted hover:bg-muted">
                    <TableHead
                      scope="col"
                      :class="HEAD"
                    >
                      Produkt
                    </TableHead>
                    <TableHead
                      scope="col"
                      :class="[HEAD, 'hidden sm:table-cell']"
                    >
                      SKU
                    </TableHead>
                    <TableHead
                      scope="col"
                      :class="[HEAD, 'text-right']"
                    >
                      Ilość
                    </TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  <TableRow
                    v-for="line in transfer.lines"
                    :key="line.variantId"
                    data-testid="line-row"
                  >
                    <TableCell class="px-2.5 py-3 whitespace-normal">
                      <span
                        data-testid="line-product"
                        class="block font-medium break-words text-heading"
                      >{{ line.productName }}</span>
                      <span
                        data-testid="line-variant"
                        class="block text-xs text-muted-foreground"
                      >{{ line.variantLabel === "" ? "Wariant domyślny" : line.variantLabel }}</span>
                      <span class="block text-xs break-all text-muted-foreground sm:hidden">SKU: {{ line.sku === "" ? "—" : line.sku }}</span>
                    </TableCell>
                    <TableCell class="hidden px-2.5 py-3 break-all whitespace-normal sm:table-cell">
                      <span data-testid="line-sku">{{ line.sku === "" ? "—" : line.sku }}</span>
                    </TableCell>
                    <TableCell class="px-2.5 py-3 text-right tabular-nums">
                      <span data-testid="line-quantity">{{ line.quantity }}</span>
                    </TableCell>
                  </TableRow>
                  <TableRow class="hover:bg-transparent">
                    <TableCell
                      class="px-2.5 py-3 text-right font-bold text-heading uppercase sm:hidden"
                    >
                      Razem ({{ transfer.lineCount }} poz.)
                    </TableCell>
                    <TableCell
                      colspan="2"
                      class="hidden px-2.5 py-3 text-right font-bold text-heading uppercase sm:table-cell"
                    >
                      Razem ({{ transfer.lineCount }} poz.)
                    </TableCell>
                    <TableCell class="bg-muted px-2.5 py-3 text-right font-bold tabular-nums text-heading">
                      <span data-testid="transfer-total">{{ transfer.totalQuantity }}</span>
                    </TableCell>
                  </TableRow>
                </TableBody>
              </table>
            </div>
          </div>
        </Card>

        <FormSection title="Przebieg">
          <ol
            data-testid="steps"
            class="flex flex-col gap-6"
          >
            <li
              v-for="entry in steps"
              :key="entry.key"
              data-testid="step"
              class="grid grid-cols-[6.5rem_minmax(0,1fr)] gap-x-4 sm:grid-cols-[8rem_minmax(0,1fr)]"
            >
              <time
                data-testid="step-at"
                :datetime="entry.at"
                class="pt-0.5 text-right text-xs text-muted-foreground"
              >{{ formatDateTime(entry.at) }}</time>
              <div class="relative flex flex-col gap-1 border-l border-separator pb-1 pl-5">
                <span
                  aria-hidden="true"
                  class="absolute top-1 -left-[0.3125rem] size-2.5 rounded-full bg-status-success"
                />
                <span
                  data-testid="step-label"
                  class="text-sm font-medium text-heading"
                >{{ entry.label }}</span>
                <p class="text-xs">
                  <span class="text-muted-foreground">Kto: </span><span
                    data-testid="step-actor"
                    class="break-words"
                  >{{ entry.actor }}</span>
                </p>
              </div>
            </li>
          </ol>
        </FormSection>
      </div>

      <div class="flex min-w-0 flex-col gap-3">
        <FormSection title="Magazyn źródłowy">
          <p
            data-testid="transfer-source"
            class="text-sm font-medium break-words text-heading"
          >
            {{ warehouseRefLabel(transfer.source) }}
          </p>
        </FormSection>
        <FormSection title="Magazyn docelowy">
          <p
            data-testid="transfer-destination"
            class="text-sm font-medium break-words text-heading"
          >
            {{ warehouseRefLabel(transfer.destination) }}
          </p>
        </FormSection>
        <FormSection title="Notatka">
          <p
            data-testid="transfer-note"
            :class="transfer.note === null ? 'text-sm text-muted-foreground' : 'rounded-md bg-status-warning-soft p-3 text-sm break-words whitespace-pre-line text-status-warning'"
          >
            {{ transfer.note ?? "Brak notatki." }}
          </p>
        </FormSection>
      </div>
    </div>

    <ConfirmDialog
      v-model:open="confirmOpen"
      :title="texts.title(number)"
      :description="texts.description"
      :confirm-label="texts.confirm"
      :destructive="texts.destructive"
      :close-on-confirm="false"
      :busy="busy"
      :error="confirmError"
      :fallback-focus="actionsHeading()"
      @confirm="confirmTransition"
    >
      <!-- The lines the source cannot give, under the refusal of the dispatch. -->
      <ul
        v-if="shortages.length > 0"
        data-testid="shortages"
        class="flex flex-col gap-1 text-sm"
      >
        <li
          v-for="shortage in shortages"
          :key="shortage.variantId"
          data-testid="shortage"
          class="break-words"
        >
          <span class="font-semibold">{{ shortage.sku === "" ? "Wariant bez SKU" : shortage.sku }}</span>: potrzeba {{ shortage.requested }} szt., dostępne {{ shortage.available }} szt.
        </li>
      </ul>
    </ConfirmDialog>
  </div>
</template>
