<script setup lang="ts">
import { nameOrRemoved, valueOrDash } from "@/lib/personalData";
import { useMediaQuery } from "@vueuse/core";
import { Eye, Mail, Phone } from "lucide-vue-next";
import { computed, nextTick, ref, useId } from "vue";
import { RouterLink, useRoute } from "vue-router";
import { can } from "@/auth/permissions";
import CardHeader from "@/components/CardHeader.vue";
import FormSection from "@/components/FormSection.vue";
import DataTable, { type ListColumn } from "@/components/list/DataTable.vue";
import DateTimeCell from "@/components/list/DateTimeCell.vue";
import ListEmpty from "@/components/list/ListEmpty.vue";
import ListPager from "@/components/list/ListPager.vue";
import RowActions, { type RowAction } from "@/components/list/RowActions.vue";
import PageHeader from "@/components/PageHeader.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import CustomerAvatar from "@/customers/CustomerAvatar.vue";
import CustomerReturnRequests from "@/customers/CustomerReturnRequests.vue";
import { useCustomerBillingDetails } from "@/customers/useCustomerBillingDetails";
import CustomerInvoices from "@/invoices/CustomerInvoices.vue";
import { EMPTY_MESSAGE, type CustomerOrderItem, useCustomerOrders } from "@/customers/useCustomerOrders";
import { useCustomerDetail } from "@/customers/useCustomerDetail";
import { focusAfterAction } from "@/lib/focus";
import { paymentStateLabel, statusLabel } from "@/orders/format";
import PaymentStateLabel from "@/orders/PaymentState.vue";
import { formatDate, formatDateTime, formatMoney } from "@/prices/format";
import { useAuthStore } from "@/stores/auth";

const route = useRoute();
const customerId = () => String(route.params.customerId);
const { customer, loading, error, forbidden, notFound, notFoundMessage, retry } = useCustomerDetail(customerId);
const auth = useAuthStore();
// The card is the customers' (customers.view, with the remembered billing details); its orders, requests and documents
// are the modules' own lists, shown and asked for only with their permissions (docs/features/staff-rbac/spec.md, „Panel”).
const seesOrders = computed(() => can(auth.staff, "orders.view"));
const seesRequests = computed(() => can(auth.staff, "returns.view"));
const showInvoices = computed(() => can(auth.staff, "finance.invoices.view"));
const orders = useCustomerOrders(customerId, seesOrders);
const billing = useCustomerBillingDetails(customerId);

// One layout at a time: a table from 640 px, cards below it (the rows and their test ids are never in the DOM twice).
const tableLayout = useMediaQuery("(min-width: 640px)");

const header = ref<InstanceType<typeof PageHeader> | null>(null);
const retryButton = ref<InstanceType<typeof Button> | null>(null);
const ordersHeading = useId();

const title = computed(() => {
  if (customer.value) {
    return nameOrRemoved(customer.value.contact.fullName);
  }
  if (notFound.value) {
    return "Nie znaleziono klienta";
  }
  return error.value ? "Nie udało się wczytać klienta" : "Klient";
});
const crumbs = computed(() => [{ label: "Klienci", to: { name: "customers" } }, { label: customer.value ? nameOrRemoved(customer.value.contact.fullName) : "Klient" }]);
const showSkeleton = computed(() => customer.value === null && loading.value && error.value === null && !notFound.value);

function elementOf(target: { $el: unknown } | null): HTMLElement | undefined {
  return (target?.$el as HTMLElement | undefined) ?? undefined;
}

// After a retry the button is gone when it worked, so the focus goes to the H1; when it failed again the button stays.
async function retryLoad(): Promise<void> {
  const trigger = elementOf(retryButton.value) ?? null;
  await retry();
  await nextTick();
  focusAfterAction(trigger, header.value?.heading ?? null);
}

const dateOf = (order: CustomerOrderItem) => formatDateTime(order.placedAt);

const columns: ListColumn<CustomerOrderItem>[] = [
  { key: "number", header: "Numer", main: true },
  { key: "placedAt", header: "Data", hideBelow: "lg", text: dateOf },
  { key: "total", header: "Kwota", align: "right" },
  { key: "payment", header: "Płatność", hideBelow: "md", text: (order) => paymentStateLabel(order.paymentState).label },
  { key: "status", header: "Status" },
  { key: "actions", header: "Akcje", align: "right" },
];

const orderActionsOf = (order: CustomerOrderItem): RowAction[] => [{ key: "view", label: "Zobacz", icon: Eye, to: { name: "order-detail", params: { orderId: order.orderId } } }];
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
        <span>{{ notFoundMessage }}</span>
        <Button
          as-child
          variant="outline"
          size="sm"
        >
          <RouterLink
            data-testid="to-list"
            :to="{ name: 'customers' }"
          >
            Wróć do listy klientów
          </RouterLink>
        </Button>
      </AlertDescription>
    </Alert>

    <Alert
      v-if="error"
      data-testid="customer-error"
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
      data-testid="customer-loading"
      class="h-80 w-full"
    />

    <!-- From 1280 px two columns: the main one on the left, the side column of 320 px on the right. Below that one
         column with the side one above, which is the order of the source (and of Tab), as in the order details. -->
    <div
      v-if="customer"
      class="grid gap-3 xl:grid-cols-[minmax(0,1fr)_20rem] xl:items-start"
    >
      <div
        data-testid="customer-side"
        class="flex min-w-0 flex-col gap-3 xl:col-start-2 xl:row-start-1"
      >
        <!-- As „Customer Details” of Paces (ecommerce order details): the avatar, the name, since when, the contact with icons. -->
        <FormSection
          title="Klient"
          description="Kontakt z ostatniego zamówienia"
        >
          <div class="flex items-center gap-2.5">
            <CustomerAvatar
              :name="customer.contact.fullName"
              :customer-id="customer.customerId"
              size="size-11 text-base"
            />
            <div class="min-w-0">
              <p
                data-testid="profile-name"
                class="text-sm font-medium break-words text-heading"
              >
                {{ nameOrRemoved(customer.contact.fullName) }}
              </p>
              <p
                data-testid="profile-since"
                class="text-sm text-muted-foreground"
              >
                Pierwsze zamówienie {{ formatDate(customer.summary.firstOrderAt) }}
              </p>
            </div>
          </div>
          <ul
            data-testid="contact"
            class="flex flex-col gap-2.5 text-sm text-muted-foreground"
          >
            <li class="flex items-center gap-2.5">
              <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-background text-heading">
                <Mail
                  class="size-3.5"
                  aria-hidden="true"
                />
              </span>
              <span class="sr-only">E-mail:</span>
              <a
                v-if="customer.contact.email"
                data-testid="contact-email"
                :href="`mailto:${customer.contact.email}`"
                class="min-w-0 rounded-sm font-medium break-all hover:text-interface"
              >{{ customer.contact.email }}</a>
              <span v-else>{{ valueOrDash(customer.contact.email) }}</span>
            </li>
            <li class="flex items-center gap-2.5">
              <span class="flex size-6 shrink-0 items-center justify-center rounded-full bg-background text-heading">
                <Phone
                  class="size-3.5"
                  aria-hidden="true"
                />
              </span>
              <span class="sr-only">Telefon:</span>
              <a
                v-if="customer.contact.phone"
                data-testid="contact-phone"
                :href="`tel:${customer.contact.phone}`"
                class="rounded-sm font-medium hover:text-interface"
              >{{ customer.contact.phone }}</a>
              <span v-else>{{ valueOrDash(customer.contact.phone) }}</span>
            </li>
          </ul>
        </FormSection>

        <!-- The billing details the next order of the account would take (Invoicing), not the copies in its orders. -->
        <FormSection
          title="Dane do faktury"
          description="Zapamiętane na koncie"
        >
          <div data-testid="billing">
            <Skeleton
              v-if="!billing.loaded.value && billing.loading.value"
              class="h-16 w-full"
            />
            <Alert
              v-else-if="billing.error.value"
              data-testid="billing-error"
              variant="destructive"
            >
              <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
                <span>{{ billing.error.value }}</span>
                <Button
                  v-if="!billing.forbidden.value"
                  type="button"
                  variant="outline"
                  size="sm"
                  data-testid="billing-retry"
                  @click="billing.retry()"
                >
                  Spróbuj ponownie
                </Button>
              </AlertDescription>
            </Alert>
            <div
              v-else-if="billing.details.value"
              class="flex flex-col gap-1.5 text-sm"
            >
              <div class="flex flex-wrap items-center justify-between gap-2">
                <span
                  data-testid="billing-name"
                  class="font-medium break-words text-heading"
                >{{ billing.details.value.name }}</span>
                <Badge
                  data-testid="billing-type"
                  :variant="billing.details.value.type === 'company' ? 'info' : 'neutral'"
                >
                  {{ billing.details.value.type === "company" ? "Firma" : "Osoba prywatna" }}
                </Badge>
              </div>
              <span
                v-if="billing.details.value.nip"
                data-testid="billing-nip"
                class="text-muted-foreground tabular-nums"
              >NIP {{ billing.details.value.nip }}</span>
              <address class="min-w-0 text-muted-foreground not-italic wrap-anywhere">
                {{ billing.details.value.street }}<br>
                {{ billing.details.value.postalCode }} {{ billing.details.value.city }}<br>
                {{ billing.details.value.country }}
              </address>
            </div>
            <p
              v-else-if="billing.loaded.value"
              data-testid="no-billing"
              class="text-sm text-muted-foreground"
            >
              Brak zapamiętanych danych do faktury.
            </p>
          </div>
        </FormSection>

        <FormSection
          title="Zapisane adresy"
          description="Książka adresów konta"
        >
          <p
            v-if="customer.savedAddresses.length === 0"
            data-testid="no-addresses"
            class="text-sm text-muted-foreground"
          >
            Brak zapisanych adresów.
          </p>
          <ul
            v-else
            class="flex flex-col divide-y divide-separator"
          >
            <li
              v-for="(address, index) in customer.savedAddresses"
              :key="index"
              data-testid="address"
              class="flex flex-col gap-1 py-3 text-sm first:pt-0 last:pb-0"
            >
              <span class="flex flex-wrap items-center justify-between gap-2">
                <span class="font-medium break-words text-heading">{{ address.fullName }}</span>
                <Badge
                  v-if="address.isDefault"
                  data-testid="address-default"
                  variant="success"
                >
                  Domyślny
                </Badge>
              </span>
              <address class="min-w-0 text-muted-foreground not-italic wrap-anywhere">
                {{ address.street }}<br>
                {{ address.postalCode }} {{ address.city }}<br>
                {{ address.phone }}
              </address>
            </li>
          </ul>
        </FormSection>
      </div>

      <div
        data-testid="customer-main"
        class="flex min-w-0 flex-col gap-3 xl:col-start-1 xl:row-start-1"
      >
        <!-- A grid of label and value as the cards of the staff profile of Paces. „Wpłacono” is what the paid orders
             brought; „Zwrócono” the refunds of those orders that were transferred, cancellations and returns. -->
        <FormSection title="Podsumowanie">
          <dl
            data-testid="summary"
            class="grid grid-cols-1 gap-x-6 gap-y-5 text-sm sm:grid-cols-2 md:grid-cols-3"
          >
            <div>
              <dt class="mb-1.25 font-medium text-muted-foreground">
                Zamówienia
              </dt>
              <dd
                data-testid="summary-orders"
                class="tabular-nums"
              >
                {{ customer.summary.orderCount }}
              </dd>
            </div>
            <div>
              <dt class="mb-1.25 font-medium text-muted-foreground">
                Opłacone zamówienia
              </dt>
              <dd
                data-testid="summary-paid"
                class="tabular-nums"
              >
                {{ customer.summary.paidCount }}
              </dd>
            </div>
            <div>
              <dt class="mb-1.25 font-medium text-muted-foreground">
                Pierwsze zamówienie
              </dt>
              <dd data-testid="summary-first">
                {{ formatDateTime(customer.summary.firstOrderAt) }}
              </dd>
            </div>
            <div>
              <dt class="mb-1.25 font-medium text-muted-foreground">
                Wpłacono
              </dt>
              <dd
                data-testid="summary-value"
                class="tabular-nums"
              >
                {{ formatMoney(customer.summary.paidGross, customer.summary.currency) }}
              </dd>
            </div>
            <div>
              <dt class="mb-1.25 font-medium text-muted-foreground">
                Zwrócono
              </dt>
              <dd
                data-testid="summary-refunded"
                class="tabular-nums"
              >
                {{ formatMoney(customer.summary.refundedGross, customer.summary.currency) }}
              </dd>
            </div>
            <div>
              <dt class="mb-1.25 font-medium text-muted-foreground">
                Ostatnie zamówienie
              </dt>
              <dd data-testid="summary-last">
                {{ formatDateTime(customer.summary.lastOrderAt) }}
              </dd>
            </div>
          </dl>
          <p class="text-xs text-muted-foreground">
            „Wpłacono” to kwoty opłaconych zamówień, także anulowanych i zwróconych później. „Zwrócono” to przelane zwroty tych zamówień: po anulowaniu i ze zwrotów towaru.
          </p>
        </FormSection>

        <section
          v-if="seesOrders"
          data-testid="customer-orders"
          :aria-labelledby="ordersHeading"
          class="flex flex-col rounded-lg bg-card text-card-foreground"
        >
          <CardHeader
            :id="ordersHeading"
            title="Zamówienia"
          />

          <DataTable
            label="Zamówienia klienta"
            :cards="!tableLayout"
            :columns="columns"
            :rows="orders.items.value"
            :row-key="(order: CustomerOrderItem) => order.orderId"
            row-testid="order-row"
            error-testid="orders-error"
            :loading="orders.loading.value"
            :loaded="orders.loaded.value"
            :error="orders.error.value"
            :forbidden="orders.forbidden.value"
            :retry="orders.retry"
          >
            <template #cell-number="{ row }">
              <RouterLink
                data-testid="number"
                class="rounded-sm font-bold whitespace-nowrap text-heading hover:underline"
                :to="{ name: 'order-detail', params: { orderId: row.orderId } }"
              >
                {{ row.number }}
              </RouterLink>
            </template>
            <template #cell-placedAt="{ row }">
              <DateTimeCell
                testid="placed-at"
                :moment="row.placedAt"
              />
            </template>
            <template #cell-total="{ row }">
              <span
                data-testid="total"
                class="whitespace-nowrap tabular-nums"
              >{{ formatMoney(row.totalGross, row.currency) }}</span>
            </template>
            <template #cell-payment="{ row }">
              <span data-testid="payment">
                <PaymentStateLabel :state="row.paymentState" />
              </span>
            </template>
            <template #cell-status="{ row }">
              <Badge
                data-testid="status"
                :variant="statusLabel(row.status).variant"
              >
                {{ statusLabel(row.status).label }}
              </Badge>
            </template>
            <template #cell-actions="{ row }">
              <RowActions
                :name="row.number"
                :actions="orderActionsOf(row)"
              />
            </template>

            <template #card="{ row }">
              <div class="flex flex-col gap-2">
                <div class="flex items-start justify-between gap-3">
                  <RouterLink
                    data-testid="number"
                    class="rounded-sm font-bold whitespace-nowrap text-heading hover:underline"
                    :to="{ name: 'order-detail', params: { orderId: row.orderId } }"
                  >
                    {{ row.number }}
                  </RouterLink>
                  <Badge
                    data-testid="status"
                    :variant="statusLabel(row.status).variant"
                  >
                    {{ statusLabel(row.status).label }}
                  </Badge>
                </div>
                <div class="grid grid-cols-2 gap-x-3 gap-y-1 text-xs">
                  <span
                    data-testid="total"
                    class="text-sm font-bold whitespace-nowrap tabular-nums"
                  >{{ formatMoney(row.totalGross, row.currency) }}</span>
                  <span
                    data-testid="payment"
                    class="text-right"
                  >
                    <PaymentStateLabel :state="row.paymentState" />
                  </span>
                  <span
                    data-testid="placed-at"
                    class="col-span-2 text-muted-foreground"
                  >{{ dateOf(row) }}</span>
                </div>
              </div>
            </template>

            <template #empty>
              <ListEmpty
                :filtered="false"
                :later-page="orders.hasPrevious.value"
                :empty-text="EMPTY_MESSAGE"
              />
            </template>
          </DataTable>

          <div
            v-if="orders.loaded.value && (orders.items.value.length > 0 || orders.hasPrevious.value)"
            class="border-t border-separator px-4 py-3"
          >
            <ListPager
              :has-previous="orders.hasPrevious.value"
              :has-next="orders.hasNext.value"
              :page-number="orders.pageNumber.value"
              :range="orders.range.value"
              :total="orders.total.value"
              @previous="orders.goPrevious"
              @next="orders.goNext"
            />
          </div>
        </section>

        <CustomerReturnRequests
          v-if="seesRequests"
          :customer-id="customerId()"
        />

        <CustomerInvoices
          v-if="showInvoices"
          :customer-id="customerId()"
        />
      </div>
    </div>
  </div>
</template>
