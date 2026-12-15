<script setup lang="ts">
import { X } from "lucide-vue-next";
import { computed } from "vue";
import { RouterLink } from "vue-router";
import { canViewCustomers } from "@/auth/permissions";
import { Button } from "@/components/ui/button";
import { useAuthStore } from "@/stores/auth";

/**
 * Above a list filtered by one customer (from the customer card): what the list shows, the way back to the card (for the
 * roles that see customers) and the button that drops the filter (`clear`).
 */
defineProps<{ customerId: string; title: string; clearLabel: string }>();
defineEmits<{ clear: [] }>();

const auth = useAuthStore();
const mayViewCustomers = computed(() => canViewCustomers(auth.staff));
</script>

<template>
  <div
    data-testid="customer-marker"
    class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 rounded-lg bg-card px-5 py-3 text-sm"
  >
    <span class="flex flex-wrap items-center gap-x-3 gap-y-1">
      <span class="font-semibold text-heading">{{ title }}</span>
      <RouterLink
        v-if="mayViewCustomers"
        data-testid="customer-marker-link"
        class="rounded-sm text-interface underline underline-offset-4"
        :to="{ name: 'customer', params: { customerId } }"
      >
        Karta klienta
      </RouterLink>
    </span>
    <Button
      type="button"
      variant="outline"
      size="sm"
      data-testid="customer-marker-clear"
      @click="$emit('clear')"
    >
      <X aria-hidden="true" />
      {{ clearLabel }}
    </Button>
  </div>
</template>
