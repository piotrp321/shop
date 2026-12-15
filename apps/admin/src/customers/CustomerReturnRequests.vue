<script setup lang="ts">
import { RouterLink } from "vue-router";
import FormSection from "@/components/FormSection.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Badge } from "@/components/ui/badge";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { formatDateTime } from "@/prices/format";
import { kindLabel, reasonLabel, requestStatusLabel } from "@/return-requests/format";
import { useCustomerReturnRequests } from "./useCustomerReturnRequests";

/**
 * The section „Zwroty i reklamacje” of the card of a customer: the newest requests with a link to the list of all of
 * them, where the staff member decides on them.
 */
const props = defineProps<{ customerId: string }>();

const { requests, loading, error, forbidden, retry } = useCustomerReturnRequests(() => props.customerId);
</script>

<template>
  <FormSection
    title="Zwroty i reklamacje"
    data-testid="customer-requests"
  >
    <Skeleton
      v-if="requests === null && loading"
      data-testid="customer-requests-loading"
      class="h-16 w-full"
    />
    <Alert
      v-else-if="error"
      data-testid="customer-requests-error"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ error }}</span>
        <Button
          v-if="!forbidden"
          type="button"
          variant="outline"
          size="sm"
          data-testid="customer-requests-retry"
          @click="retry()"
        >
          Spróbuj ponownie
        </Button>
      </AlertDescription>
    </Alert>
    <p
      v-else-if="requests !== null && requests.length === 0"
      data-testid="customer-requests-empty"
      class="text-sm text-muted-foreground"
    >
      Klient nie ma zgłoszeń zwrotów ani reklamacji.
    </p>
    <template v-else-if="requests !== null">
      <ul class="flex flex-col divide-y divide-separator">
        <li
          v-for="request in requests"
          :key="request.id"
          data-testid="customer-request"
          class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 py-3 text-sm first:pt-0 last:pb-0"
        >
          <span class="flex min-w-0 flex-col gap-1">
            <RouterLink
              data-testid="customer-request-link"
              class="rounded-sm font-semibold break-all text-interface underline underline-offset-4"
              :to="{ name: 'return-request', params: { requestId: request.id } }"
            >{{ request.number }}</RouterLink>
            <span class="text-xs text-muted-foreground">
              {{ kindLabel(request.kind) }}<template v-if="request.reason">, {{ reasonLabel(request.reason) }}</template> · {{ formatDateTime(request.submittedAt) }}
            </span>
          </span>
          <Badge
            data-testid="customer-request-status"
            :variant="requestStatusLabel(request.status).variant"
          >
            {{ requestStatusLabel(request.status).label }}
          </Badge>
        </li>
      </ul>
      <RouterLink
        data-testid="customer-requests-all"
        class="self-start rounded-sm text-sm text-interface underline underline-offset-4"
        :to="{ name: 'return-requests', query: { customerId, status: 'all' } }"
      >
        Wszystkie zgłoszenia klienta
      </RouterLink>
    </template>
  </FormSection>
</template>
