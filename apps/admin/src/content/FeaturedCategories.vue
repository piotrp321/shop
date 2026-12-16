<script setup lang="ts">
import { ArrowDown, ArrowUp, X } from "lucide-vue-next";
import { computed, nextTick, ref, useId } from "vue";
import { toast } from "vue-sonner";
import CategoryCombobox from "@/components/CategoryCombobox.vue";
import FormField from "@/components/FormField.vue";
import FormSafetyNotices from "@/components/FormSafetyNotices.vue";
import FormSection from "@/components/FormSection.vue";
import UnsavedChangesDialog from "@/components/UnsavedChangesDialog.vue";
import { Alert, AlertDescription } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import { Skeleton } from "@/components/ui/skeleton";
import type { CategoryTreeNode } from "@/composables/useCategoryTree";
import { useUnsavedChangesGuard } from "@/composables/useUnsavedChangesGuard";
import { focusAfterAction } from "@/lib/focus";
import { categoryNames } from "./categoryNames";
import { FEATURED_LIMIT, useFeaturedCategories } from "./useFeaturedCategories";

/**
 * The featured categories of the home page (docs/features/content/spec.md, „Model”): the ordered list is chosen with the
 * category picker and ordered with the buttons; „Zapisz” sends the whole list with the version seen (0 before the first save).
 */
const props = defineProps<{ nodes: CategoryTreeNode[] }>();

const { form: data, loaded, loadError, busy, locked, safety, dirty, canSave, error, errorsAt, save, discard, view } = useFeaturedCategories({
  onSaved: () => undefined,
  onLateSaved: (text) => {
    toast.success(text);
  },
});

const FIRST_ERROR = '[data-form-error], [aria-invalid="true"]:not(:disabled)';
const root = ref<HTMLElement | null>(null);
const section = ref<InstanceType<typeof FormSection> | null>(null);
const list = ref<HTMLElement | null>(null);
const id = useId();

const names = computed(() => categoryNames(props.nodes));
const nameOf = (categoryId: string) => names.value.get(categoryId) ?? "Nieznana kategoria";

// The picker gives a set; the order of the list stays as it was, new categories join at the end.
function choose(selected: string[] | null): void {
  const chosen = selected ?? [];
  const kept = data.value.categoryIds.filter((categoryId) => chosen.includes(categoryId));
  data.value.categoryIds = [...kept, ...chosen.filter((categoryId) => !kept.includes(categoryId))];
}

const buttons = (testid: string) => [...(list.value?.querySelectorAll<HTMLElement>(`[data-testid=${testid}]`) ?? [])];

async function move(index: number, direction: -1 | 1): Promise<void> {
  const ids = [...data.value.categoryIds];
  [ids[index], ids[index + direction]] = [ids[index + direction]!, ids[index]!];
  data.value.categoryIds = ids;
  await nextTick();
  const same = buttons(direction === -1 ? "featured-up" : "featured-down")[index + direction];
  const other = buttons(direction === -1 ? "featured-down" : "featured-up")[index + direction];
  focusAfterAction(same && same.getAttribute("aria-disabled") !== "true" ? same : (other ?? null), section.value?.heading ?? null);
}

async function remove(index: number): Promise<void> {
  data.value.categoryIds = data.value.categoryIds.filter((_, position) => position !== index);
  await nextTick();
  focusAfterAction(buttons("featured-remove")[index] ?? null, section.value?.heading ?? null);
}

async function submit(): Promise<void> {
  const result = await save();
  if (result === null) {
    return;
  }
  await nextTick();
  if (result === "success") {
    toast.success("Wyróżnione kategorie zapisane.");
    return;
  }
  const target = root.value?.querySelector<HTMLElement>(FIRST_ERROR);
  if (target) {
    if (!target.matches("input, textarea, select, button, a[href], [tabindex]")) {
      target.tabIndex = -1;
    }
    target.focus({ preventScroll: true });
    target.scrollIntoView({ block: "center" });
  }
}

async function discardChanges(): Promise<void> {
  const messageHasFocus = discard();
  await nextTick();
  if (!messageHasFocus) {
    section.value?.focusHeading();
  }
}

const { open: leaveOpen, leave } = useUnsavedChangesGuard(() => dirty.value);
const errors = computed(() => Object.keys(data.value.categoryIds).flatMap((index) => errorsAt(`categoryIds[${index}]`)));
</script>

<template>
  <div
    ref="root"
    data-testid="featured"
  >
    <FormSection
      ref="section"
      title="Wyróżnione kategorie"
      description="Karty działów na stronie głównej sklepu, w tej kolejności. Bez wpisów sklep nie pokazuje sekcji kart działów."
    >
      <Alert
        v-if="loadError"
        data-testid="featured-load-error"
        variant="destructive"
      >
        <AlertDescription>{{ loadError }}</AlertDescription>
      </Alert>
      <Skeleton
        v-else-if="!loaded"
        class="h-24 w-full"
      />
      <template v-else>
        <Alert
          v-if="error"
          data-testid="featured-error"
          data-form-error
          variant="destructive"
        >
          <AlertDescription>{{ error }}</AlertDescription>
        </Alert>
        <FormSafetyNotices
          :safety="safety"
          :list-to="{ name: 'content-sections' }"
          list-label="Sekcje strony głównej"
          @restored="section?.focusHeading()"
        />
        <fieldset
          :disabled="locked"
          class="flex min-w-0 flex-col gap-3"
        >
          <FormField
            :control-id="`${id}-picker`"
            :errors="[...errorsAt('categoryIds'), ...errors]"
            error-testid="featured-field-error"
          >
            <template #default="{ describedBy, invalid }">
              <CategoryCombobox
                :id="`${id}-picker`"
                data-testid="featured-picker"
                label="Kategorie"
                placeholder="Dodaj kategorię"
                multiple
                :nodes="nodes"
                :model-value="data.categoryIds"
                :invalid="invalid"
                :described-by="describedBy"
                @update:model-value="choose($event as string[] | null)"
              />
            </template>
            <template #hint>
              Najwyżej {{ FEATURED_LIMIT }} kategorii. Kolejność ustawiasz strzałkami.
            </template>
          </FormField>

          <p
            v-if="data.categoryIds.length === 0"
            data-testid="featured-empty"
            class="text-sm text-muted-foreground"
          >
            Brak wyróżnionych kategorii.
          </p>
          <ol
            ref="list"
            class="flex flex-col gap-2"
          >
            <li
              v-for="(categoryId, index) in data.categoryIds"
              :key="categoryId"
              data-testid="featured-row"
              class="flex flex-wrap items-center justify-between gap-2 rounded-md border border-separator px-3 py-2"
            >
              <span class="font-semibold text-heading">{{ index + 1 }}. {{ nameOf(categoryId) }}</span>
              <div class="flex items-center gap-1">
                <Button
                  type="button"
                  variant="outline"
                  size="icon-sm"
                  data-testid="featured-up"
                  :aria-label="`Przesuń w górę: ${nameOf(categoryId)}`"
                  :aria-disabled="index === 0 ? 'true' : undefined"
                  @click="index > 0 && move(index, -1)"
                >
                  <ArrowUp aria-hidden="true" />
                </Button>
                <Button
                  type="button"
                  variant="outline"
                  size="icon-sm"
                  data-testid="featured-down"
                  :aria-label="`Przesuń w dół: ${nameOf(categoryId)}`"
                  :aria-disabled="index === data.categoryIds.length - 1 ? 'true' : undefined"
                  @click="index < data.categoryIds.length - 1 && move(index, 1)"
                >
                  <ArrowDown aria-hidden="true" />
                </Button>
                <Button
                  type="button"
                  variant="outline"
                  size="icon-sm"
                  data-testid="featured-remove"
                  :aria-label="`Usuń z wyróżnionych: ${nameOf(categoryId)}`"
                  @click="remove(index)"
                >
                  <X aria-hidden="true" />
                </Button>
              </div>
            </li>
          </ol>
        </fieldset>
        <div class="flex flex-wrap items-center gap-2">
          <Button
            type="button"
            data-testid="featured-save"
            :aria-disabled="!canSave || busy ? 'true' : undefined"
            @click="canSave && !busy && submit()"
          >
            Zapisz wyróżnione kategorie
          </Button>
          <Button
            v-if="dirty && view !== null"
            type="button"
            variant="outline"
            data-testid="featured-discard"
            :aria-disabled="busy || locked ? 'true' : undefined"
            @click="discardChanges"
          >
            Odrzuć zmiany
          </Button>
        </div>
      </template>
    </FormSection>

    <UnsavedChangesDialog
      v-model:open="leaveOpen"
      :fallback-focus="section?.heading ?? null"
      @leave="leave"
    />
  </div>
</template>
