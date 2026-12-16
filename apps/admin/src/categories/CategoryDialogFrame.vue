<script setup lang="ts">
import { X } from "lucide-vue-next";
import { DialogClose } from "reka-ui";
import { DialogContent, DialogTitle } from "@/components/ui/dialog";

/**
 * The frame of the category windows, after the template's „Add New Category”: 48 rem wide, the title (14 px, 500) with the
 * close button in a header over a dashed line, the fields in the body and the buttons in a footer over a line. The form
 * of the window wraps the body and the footer (slot `default`); `DialogContent` events go through.
 */
defineProps<{ title: string; testid: string }>();
</script>

<template>
  <DialogContent
    :data-testid="testid"
    :show-close-button="false"
    class="max-h-[calc(100dvh-2rem)] w-[min(48rem,calc(100vw-2rem))] max-w-none gap-0 overflow-y-auto p-0 sm:max-w-none"
  >
    <div class="flex items-center justify-between gap-3 border-b border-dashed border-separator px-5 py-4.5">
      <DialogTitle class="text-sm font-medium">
        {{ title }}
      </DialogTitle>
      <DialogClose
        class="flex size-6 shrink-0 items-center justify-center rounded-sm text-muted-foreground transition-colors hover:text-heading"
        data-testid="close-dialog"
      >
        <X
          class="size-5"
          aria-hidden="true"
        />
        <span class="sr-only">Zamknij</span>
      </DialogClose>
    </div>
    <slot />
  </DialogContent>
</template>
