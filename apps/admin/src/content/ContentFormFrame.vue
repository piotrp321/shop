<script setup lang="ts">
import { nextTick, ref } from "vue";
import type { RouteLocationRaw } from "vue-router";
import { RouterLink, useRouter } from "vue-router";
import { toast } from "vue-sonner";
import FormSafetyNotices from "@/components/FormSafetyNotices.vue";
import PageHeader from "@/components/PageHeader.vue";
import SaveBar from "@/components/SaveBar.vue";
import UnsavedChangesDialog from "@/components/UnsavedChangesDialog.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import { useUnsavedChangesGuard } from "@/composables/useUnsavedChangesGuard";
import type { ContentFormHandle } from "./useContentForm";

/**
 * The frame of a form of a content object (the standard of the forms of the panel, docs/features/admin-design/spec.md):
 * `PageHeader`, the load error and the skeleton, the error of a save, `FormSafetyNotices`, the fields (the default slot,
 * in a `fieldset` that is off while a request runs), `SaveBar` and the question about unsaved changes. A save that
 * succeeds says so in a toast; one that fails moves the focus to the first error.
 */
const props = defineProps<{
  form: ContentFormHandle;
  title: string;
  crumbs: { label: string; to?: RouteLocationRaw }[];
  listTo: RouteLocationRaw;
  listLabel: string;
  /** Whether the object exists already (a new one shows the bar from the start). */
  existing: boolean;
  newLabel: string;
}>();

const FIRST_ERROR = '[data-form-error], [aria-invalid="true"]:not(:disabled)';
const FOCUSABLE = "input, textarea, select, button, a[href], [tabindex]";

const router = useRouter();
const root = ref<HTMLElement | null>(null);
const header = ref<InstanceType<typeof PageHeader> | null>(null);

async function submit(): Promise<void> {
  const result = await props.form.save();
  if (result === null) {
    return;
  }
  await nextTick();
  if (result === "success") {
    if (props.form.message.value) {
      toast.success(props.form.message.value);
    }
    return;
  }
  const target = root.value?.querySelector<HTMLElement>(FIRST_ERROR);
  if (!target) {
    return;
  }
  if (!target.matches(FOCUSABLE)) {
    target.tabIndex = -1;
  }
  target.focus({ preventScroll: true });
  target.scrollIntoView({ block: "center" });
}

// The bar goes away with „Odrzuć”, so the focus goes to the H1 unless a message about the server took it.
async function discardChanges(): Promise<void> {
  const messageHasFocus = props.form.discard();
  await nextTick();
  if (!messageHasFocus) {
    header.value?.focus();
  }
}

function focusHeader(): void {
  header.value?.focus();
}

const { open: leaveOpen, leave } = useUnsavedChangesGuard(() => props.form.dirty.value);
defineExpose({ focusHeader });
</script>

<template>
  <div
    ref="root"
    class="flex flex-col gap-3"
  >
    <PageHeader
      ref="header"
      :title="title"
      :crumbs="crumbs"
    />

    <Alert
      v-if="form.loadError.value"
      data-testid="load-error"
      variant="destructive"
    >
      <AlertDescription class="flex flex-wrap items-center gap-x-4 gap-y-2">
        <span>{{ form.loadError.value }}</span>
        <Button
          as-child
          variant="outline"
          size="sm"
        >
          <RouterLink
            data-testid="back-to-list"
            :to="listTo"
          >
            {{ listLabel }}
          </RouterLink>
        </Button>
      </AlertDescription>
    </Alert>
    <Skeleton
      v-else-if="!form.loaded.value"
      class="h-80 w-full"
    />

    <template v-else>
      <Alert
        v-if="form.error.value"
        data-testid="form-error"
        data-form-error
        variant="destructive"
      >
        <AlertDescription>{{ form.error.value }}</AlertDescription>
      </Alert>
      <FormSafetyNotices
        :safety="form.safety"
        :list-to="listTo"
        :list-label="listLabel"
        @restored="focusHeader"
      />

      <!-- While a save runs and while a read replaces the form nothing can be typed: the answer rebuilds the form from the API. -->
      <fieldset
        :disabled="form.locked.value"
        class="flex max-w-3xl min-w-0 flex-col gap-3"
      >
        <slot />
      </fieldset>

      <SaveBar
        v-if="form.dirty.value || !existing"
        :creating="!existing"
        :new-label="newLabel"
        :busy="form.busy.value"
        :save-disabled="!form.canSave.value"
        @save="submit"
        @discard="discardChanges"
        @cancel="router.push(listTo)"
      />
    </template>

    <UnsavedChangesDialog
      v-model:open="leaveOpen"
      :fallback-focus="header?.heading ?? null"
      @leave="leave"
    />
  </div>
</template>
