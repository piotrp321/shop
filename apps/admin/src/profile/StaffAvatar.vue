<script setup lang="ts">
import type { components } from "@/api/schema";

/**
 * The avatar of a staff member (docs/features/staff-profile/spec.md, „Awatar”): their own photo through imgproxy (1x
 * and 2x), or the default graphic avatar, a silhouette in a circle. Decorative: the name stands next to it.
 */
const { avatar = null, size = "size-8" } = defineProps<{ avatar?: components["schemas"]["AvatarResponse"] | null; size?: string }>();
</script>

<template>
  <img
    v-if="avatar"
    data-testid="avatar-photo"
    :src="avatar.url"
    :srcset="`${avatar.url} 1x, ${avatar.url2x} 2x`"
    alt=""
    :class="[size, 'shrink-0 rounded-full object-cover']"
  >
  <svg
    v-else
    data-testid="avatar-default"
    viewBox="0 0 40 40"
    aria-hidden="true"
    :class="[size, 'shrink-0 overflow-hidden rounded-full bg-interface-soft text-interface-hover']"
  >
    <circle
      cx="20"
      cy="15.5"
      r="7"
      fill="currentColor"
      opacity="0.85"
    />
    <path
      d="M5 40c0-8.8 6.7-14 15-14s15 5.2 15 14z"
      fill="currentColor"
      opacity="0.85"
    />
  </svg>
</template>
