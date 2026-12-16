<script setup lang="ts">
import PageHeader from "@/components/PageHeader.vue";
import { Skeleton } from "@/components/ui/skeleton";
import FreshnessBar from "@/dashboard/FreshnessBar.vue";
import SystemStatus from "@/dashboard/SystemStatus.vue";
import { useSystemStatus } from "@/dashboard/useSystemStatus";

const { data, error, loading, updatedAt, refresh } = useSystemStatus();
</script>

<template>
  <div class="flex flex-col gap-3">
    <PageHeader
      title="Stan systemu"
      :crumbs="[{ label: 'Stan systemu' }]"
    />
    <FreshnessBar
      :updated-at="updatedAt"
      :loading="loading"
      :error="error"
      @refresh="refresh()"
    />

    <SystemStatus
      v-if="data"
      :system="data"
    />
    <div
      v-else-if="loading"
      data-testid="system-loading"
      class="flex flex-col gap-4"
    >
      <Skeleton class="h-32" />
      <Skeleton class="h-48" />
    </div>
  </div>
</template>
