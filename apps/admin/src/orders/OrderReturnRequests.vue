<script setup lang="ts">
import { RouterLink } from "vue-router";
import type { components } from "@/api/schema";
import { Badge } from "@/components/ui/badge";
import { formatDateTime } from "@/prices/format";
import { kindLabel, reasonLabel, requestStatusLabel } from "@/return-requests/format";

type Request = components["schemas"]["BackofficeOrderReturnRequest"];

/**
 * The return and complaint requests of an order (docs/features/post-sale/spec.md, „Panel”), by their number, each with
 * a link to its card, where the staff member decides on it.
 */
defineProps<{ requests: Request[] }>();
</script>

<template>
  <ul class="flex flex-col divide-y divide-separator">
    <li
      v-for="request in requests"
      :key="request.id"
      data-testid="order-return-request"
      class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 py-2 text-sm first:pt-0 last:pb-0"
    >
      <div class="flex min-w-0 flex-col">
        <RouterLink
          data-testid="order-return-request-link"
          class="rounded-sm font-bold text-heading hover:underline"
          :to="{ name: 'return-request', params: { requestId: request.id } }"
        >
          {{ request.number }}
        </RouterLink>
        <span class="text-muted-foreground">
          {{ kindLabel(request.kind) }}<template v-if="request.reason">, {{ reasonLabel(request.reason) }}</template> · {{ formatDateTime(request.submittedAt) }}
        </span>
      </div>
      <Badge
        data-testid="order-return-request-status"
        :variant="requestStatusLabel(request.status).variant"
      >
        {{ requestStatusLabel(request.status).label }}
      </Badge>
    </li>
  </ul>
</template>
