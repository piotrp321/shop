<script setup lang="ts">
import type { CheckboxRootEmits, CheckboxRootProps } from "reka-ui";
import type { HTMLAttributes } from "vue";
import { reactiveOmit } from "@vueuse/core";
import { Check, Minus } from "lucide-vue-next";
import { CheckboxIndicator, CheckboxRoot, useForwardPropsEmits } from "reka-ui";
import { cn } from "@/lib/utils";

/** The checkbox of Paces (16 px, the input border, the interface colour when checked); `indeterminate` shows a dash. */
const props = defineProps<CheckboxRootProps & { class?: HTMLAttributes["class"] }>();
const emits = defineEmits<CheckboxRootEmits>();

const delegatedProps = reactiveOmit(props, "class");

const forwarded = useForwardPropsEmits(delegatedProps, emits);
</script>

<template>
  <CheckboxRoot
    v-slot="slotProps"
    data-slot="checkbox"
    v-bind="forwarded"
    :class="
      cn(
        'peer size-4 shrink-0 rounded-[4px] border border-input-border bg-card transition-colors hover:border-input-border-hover disabled:cursor-not-allowed disabled:opacity-50 data-[state=checked]:border-interface data-[state=checked]:bg-interface data-[state=checked]:text-interface-foreground data-[state=indeterminate]:border-interface data-[state=indeterminate]:bg-interface data-[state=indeterminate]:text-interface-foreground',
        props.class,
      )
    "
  >
    <CheckboxIndicator
      data-slot="checkbox-indicator"
      class="grid place-content-center text-current"
    >
      <slot v-bind="slotProps">
        <Minus
          v-if="slotProps.state === 'indeterminate'"
          class="size-3"
          aria-hidden="true"
        />
        <Check
          v-else
          class="size-3"
          aria-hidden="true"
        />
      </slot>
    </CheckboxIndicator>
  </CheckboxRoot>
</template>
