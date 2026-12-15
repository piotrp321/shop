<script setup lang="ts">
import { computed, useId } from "vue";
import { useRoute, useRouter } from "vue-router";
import { toast } from "vue-sonner";
import CategoryCombobox from "@/components/CategoryCombobox.vue";
import FormField from "@/components/FormField.vue";
import FormSection from "@/components/FormSection.vue";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { RadioGroup, RadioGroupItem } from "@/components/ui/radio-group";
import { Switch } from "@/components/ui/switch";
import { useCategoryTree } from "@/composables/useCategoryTree";
import ContentFormFrame from "@/content/ContentFormFrame.vue";
import { KIND_LABELS, type SectionKind, useSectionForm } from "@/content/useSectionForm";
import { utf16MaxLength } from "@/lib/textLimit";

const route = useRoute();
const router = useRouter();
const isExisting = computed(() => typeof route.params.id === "string");
const { nodes: categories, error: categoriesError } = useCategoryTree();

const {
  form: data,
  view,
  loadError,
  locked,
  busy,
  safety,
  dirty,
  canSave,
  loaded,
  message,
  error,
  errorsAt,
  save,
  discard,
} = useSectionForm({
  sectionId: () => (typeof route.params.id === "string" ? route.params.id : null),
  onSaved: () => {
    void router.push({ name: "content-sections" });
  },
  onLateSaved: (text) => {
    toast.success(text);
  },
});
const handle = { loaded, loadError, busy, locked, safety, dirty, canSave, message, error, save, discard };

const ids = { kindLabel: useId(), kind: useId(), title: useId(), category: useId(), position: useId(), active: useId() };
const kinds = Object.entries(KIND_LABELS) as [SectionKind, string][];

const title = computed(() => {
  if (loadError.value) {
    return "Nie udało się wczytać sekcji";
  }
  return view.value ? view.value.title : isExisting.value ? "Sekcja" : "Nowa sekcja";
});
const crumbs = computed(() => [{ label: "Treści" }, { label: "Sekcje strony głównej", to: { name: "content-sections" } }, { label: title.value }]);
</script>

<template>
  <ContentFormFrame
    :form="handle"
    :title="title"
    :crumbs="crumbs"
    :list-to="{ name: 'content-sections' }"
    list-label="Lista sekcji strony głównej"
    :existing="isExisting"
    new-label="Nowa sekcja"
  >
    <FormSection title="Sekcja">
      <div class="flex flex-col gap-1.5">
        <span
          :id="ids.kindLabel"
          class="text-sm leading-none font-medium"
        >Rodzaj sekcji</span>
        <RadioGroup
          :model-value="data.kind"
          data-testid="kind-input"
          class="flex flex-wrap gap-x-6 gap-y-2"
          orientation="horizontal"
          :aria-labelledby="ids.kindLabel"
          @update:model-value="
            (value) => {
              data.kind = value as SectionKind;
              if (data.kind !== 'category') data.categoryId = null;
            }
          "
        >
          <div
            v-for="[value, label] in kinds"
            :key="value"
            class="flex items-center gap-2"
          >
            <RadioGroupItem
              :id="`${ids.kind}-${value}`"
              :value="value"
              :data-testid="`kind-${value}`"
            />
            <Label :for="`${ids.kind}-${value}`">
              {{ label }}
            </Label>
          </div>
        </RadioGroup>
        <p
          v-for="text in errorsAt('kind')"
          :key="text"
          data-form-error
          class="text-sm text-status-danger"
        >
          {{ text }}
        </p>
        <p
          v-if="data.kind === 'promotions'"
          data-testid="promotions-kind-hint"
          class="text-sm text-muted-foreground"
        >
          Pokazuje do 8 produktów, których warianty objęła aktywna promocja katalogowa wybrana po wariantach. Promocje na całą kategorię i promocje koszykowe nie są tu uwzględniane.
        </p>
      </div>

      <FormField
        v-if="data.kind === 'category'"
        :control-id="ids.category"
        :errors="errorsAt('categoryId')"
        error-testid="category-error"
      >
        <template #default="{ describedBy, invalid }">
          <CategoryCombobox
            :id="ids.category"
            data-testid="category-input"
            label="Kategoria"
            placeholder="Wybierz kategorię"
            :nodes="categories"
            :model-value="data.categoryId"
            :disabled="locked"
            :invalid="invalid"
            :described-by="describedBy"
            @update:model-value="data.categoryId = ($event as string | null) ?? null"
          />
        </template>
        <template #hint>
          {{ categoriesError ?? "Sklep pokazuje produkty tej kategorii; sekcja bez produktów albo bez kategorii nie jest wyświetlana." }}
        </template>
      </FormField>

      <FormField
        :control-id="ids.title"
        label="Tytuł"
        :errors="errorsAt('title')"
        error-testid="title-error"
      >
        <template #default="{ describedBy, invalid }">
          <Input
            :id="ids.title"
            v-model="data.title"
            data-testid="title-input"
            autocomplete="off"
            :maxlength="utf16MaxLength(80)"
            :aria-invalid="invalid ? 'true' : undefined"
            :aria-describedby="describedBy"
          />
        </template>
        <template #hint>
          Nagłówek sekcji na stronie głównej, do 80 znaków.
        </template>
      </FormField>
    </FormSection>

    <FormSection title="Wyświetlanie">
      <div class="grid gap-4 md:grid-cols-2">
        <FormField
          :control-id="ids.active"
          :errors="errorsAt('active')"
          error-testid="active-error"
        >
          <template #default="{ describedBy, invalid }">
            <div class="flex items-center gap-3">
              <Switch
                :id="ids.active"
                v-model="data.active"
                data-testid="active"
                :aria-invalid="invalid ? 'true' : undefined"
                :aria-describedby="describedBy"
              />
              <Label :for="ids.active">
                Aktywna
              </Label>
            </div>
          </template>
          <template #hint>
            Sekcji się nie usuwa: nieaktywna nie jest pokazywana. Sekcji może być najwyżej 8.
          </template>
        </FormField>
        <FormField
          :control-id="ids.position"
          label="Kolejność"
          :errors="errorsAt('position')"
          error-testid="position-error"
        >
          <template #default="{ describedBy, invalid }">
            <Input
              :id="ids.position"
              v-model="data.position"
              data-testid="position-input"
              inputmode="numeric"
              autocomplete="off"
              :aria-invalid="invalid ? 'true' : undefined"
              :aria-describedby="describedBy"
            />
          </template>
          <template #hint>
            Liczba od 0 do 999: sekcje są pokazywane od najmniejszej.
          </template>
        </FormField>
      </div>
    </FormSection>
  </ContentFormFrame>
</template>
