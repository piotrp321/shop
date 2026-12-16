<script setup lang="ts">
import type { DropdownMenuRadioItemEmits, DropdownMenuRadioItemProps } from "reka-ui"
import type { HTMLAttributes } from "vue"
import { reactiveOmit } from "@vueuse/core"
import { DropdownMenuRadioItem, useForwardPropsEmits } from "reka-ui"
import { cn } from "@/lib/utils"

/** A choice of one of several values: the chosen one has the background of a hovered item, without a mark (Paces). */
const props = defineProps<DropdownMenuRadioItemProps & { class?: HTMLAttributes["class"] }>()
const emits = defineEmits<DropdownMenuRadioItemEmits>()

const delegatedProps = reactiveOmit(props, "class")
const forwarded = useForwardPropsEmits(delegatedProps, emits)
</script>

<template>
  <DropdownMenuRadioItem
    data-slot="dropdown-menu-radio-item"
    v-bind="forwarded"
    :class="cn(`relative flex cursor-pointer items-center gap-1 rounded-[5px] px-3.75 py-1.5 text-sm select-none focus-visible:-outline-offset-2 focus:bg-accent data-[state=checked]:bg-accent [&_svg]:pointer-events-none [&_svg]:shrink-0 [&_svg:not([class*='size-'])]:size-4`, props.class)"
  >
    <slot />
  </DropdownMenuRadioItem>
</template>
