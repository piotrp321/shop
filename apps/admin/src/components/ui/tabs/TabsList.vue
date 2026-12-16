<script setup lang="ts">
import type { TabsListProps } from "reka-ui";
import type { HTMLAttributes } from "vue";
import { reactiveOmit } from "@vueuse/core";
import { TabsList } from "reka-ui";
import { cn } from "@/lib/utils";

/** The tabs of Paces (`nav-tabs` of apps-users-profile): a row of underlined buttons on the line of the card. */
const props = defineProps<TabsListProps & { class?: HTMLAttributes["class"] }>();

const delegatedProps = reactiveOmit(props, "class");
</script>

<template>
  <TabsList
    data-slot="tabs-list"
    v-bind="delegatedProps"
    :class="cn('flex max-w-full items-stretch overflow-x-auto border-b border-separator', props.class)"
  >
    <slot />
  </TabsList>
</template>
