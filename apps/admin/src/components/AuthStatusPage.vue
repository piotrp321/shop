<script setup lang="ts">
import BrandMark from "@/components/BrandMark.vue";
import { Card } from "@/components/ui/card";

/**
 * A full-screen page outside the layout (a sign-in problem, the sign-in callback): the error page of Paces Minimal
 * (`error-408.html`), a card centered on the page background with the mark, a title, a description and the actions,
 * and the decorations in two corners. `public/auth-bg.svg` is a copy of the decoration of the Keycloak theme
 * (`infra/keycloak/themes/worf-panel/login/resources/img/auth-bg.svg`), so both sign-in screens look the same.
 */
defineProps<{ title?: string }>();
</script>

<template>
  <main class="fixed inset-0 z-50 flex overflow-y-auto bg-background text-foreground">
    <img
      src="/auth-bg.svg"
      alt=""
      class="pointer-events-none absolute top-0 right-0 w-150 max-w-full"
    >
    <img
      src="/auth-bg.svg"
      alt=""
      class="pointer-events-none absolute bottom-0 left-0 w-150 max-w-full rotate-180"
    >
    <div class="relative m-auto flex w-full justify-center p-12.5 lg:p-0">
      <Card class="w-full gap-0 rounded-2xl py-0 sm:w-2/3 md:w-1/2 2xl:w-2/5">
        <div class="p-7.5">
          <div class="mb-5 flex justify-center">
            <BrandMark />
          </div>
          <div class="p-9 text-center max-sm:px-0">
            <h1
              v-if="title"
              class="mb-2 text-xl font-bold text-heading uppercase"
            >
              {{ title }}
            </h1>
            <slot />
            <div
              v-if="$slots.actions"
              class="mt-8 flex items-center justify-center gap-1.5"
            >
              <slot name="actions" />
            </div>
          </div>
        </div>
      </Card>
    </div>
  </main>
</template>
