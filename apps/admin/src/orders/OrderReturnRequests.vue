<script setup lang="ts">
import { computed } from "vue";
import { RouterLink } from "vue-router";
import type { components } from "@/api/schema";
import { can } from "@/auth/permissions";
import { Badge } from "@/components/ui/badge";
import { formatDateTime } from "@/prices/format";
import { kindLabel, reasonLabel, requestStatusLabel } from "@/return-requests/format";
import { useAuthStore } from "@/stores/auth";

type Request = components["schemas"]["BackofficeOrderReturnRequest"];

/**
 * The return and complaint requests of an order (docs/features/post-sale/spec.md, „Panel”), by their number, each with
 * a link to its card, where the staff member decides on it. The requests are part of the order; the link is there only
 * with returns.view, the permission of their screen.
 */
defineProps<{ requests: Request[] }>();

const auth = useAuthStore();
const seesRequests = computed(() => can(auth.staff, "returns.view"));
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
          v-if="seesRequests"
          data-testid="order-return-request-link"
          class="rounded-sm font-bold text-heading hover:underline"
          :to="{ name: 'return-request', params: { requestId: request.id } }"
        >
          {{ request.number }}
        </RouterLink>
        <span
          v-else
          data-testid="order-return-request-number"
          class="font-bold text-heading"
        >{{ request.number }}</span>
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
