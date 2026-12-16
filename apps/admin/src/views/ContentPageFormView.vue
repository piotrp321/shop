<script setup lang="ts">
import { ArrowDown, ArrowUp, ExternalLink, Plus, Trash2 } from "lucide-vue-next";
import { computed, nextTick, ref, useId } from "vue";
import { useRoute, useRouter } from "vue-router";
import { toast } from "vue-sonner";
import FormField from "@/components/FormField.vue";
import FormSection from "@/components/FormSection.vue";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import { Textarea } from "@/components/ui/textarea";
import ContentFormFrame from "@/content/ContentFormFrame.vue";
import { newSection, PAGE_SECTION_LIMIT, usePageForm } from "@/content/usePageForm";
import { readUrl } from "@/config";
import { focusAfterAction } from "@/lib/focus";
import { utf16MaxLength } from "@/lib/textLimit";

const route = useRoute();
const router = useRouter();
const storeUrl = readUrl("VITE_STORE_URL");
const slug = computed(() => (typeof route.params.slug === "string" ? route.params.slug : null));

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
} = usePageForm({
  slug: () => slug.value,
  onSaved: () => {
    void router.push({ name: "content-pages" });
  },
  onLateSaved: (text) => {
    toast.success(text);
  },
});
const handle = { loaded, loadError, busy, locked, safety, dirty, canSave, message, error, save, discard };

const ids = { title: useId(), lead: useId() };
const rowIds = (uid: number) => ({ heading: `page-section-${uid}-heading`, body: `page-section-${uid}-body` });

const list = ref<HTMLElement | null>(null);
const addButton = ref<InstanceType<typeof Button> | null>(null);
const sectionsCard = ref<InstanceType<typeof FormSection> | null>(null);

const buttons = (testid: string) => [...(list.value?.querySelectorAll<HTMLElement>(`[data-testid=${testid}]`) ?? [])];
const addEl = () => (addButton.value?.$el as HTMLElement | undefined) ?? null;

async function add(): Promise<void> {
  if (data.value.sections.length >= PAGE_SECTION_LIMIT) {
    return;
  }
  const section = newSection();
  data.value.sections = [...data.value.sections, section];
  await nextTick();
  document.getElementById(rowIds(section.uid).heading)?.focus();
}

// The button of a removed section goes away with it: the focus goes to the same button of the section that took its place,
// else to „Dodaj sekcję”, never to the body.
async function remove(index: number): Promise<void> {
  data.value.sections = data.value.sections.filter((_, position) => position !== index);
  await nextTick();
  focusAfterAction(buttons("section-remove")[index] ?? addEl(), sectionsCard.value?.heading ?? null);
}

// The moved section keeps the focus on the button that moved it (the other one when it reached the end of the list).
async function move(index: number, direction: -1 | 1): Promise<void> {
  const target = index + direction;
  const sections = [...data.value.sections];
  [sections[index], sections[target]] = [sections[target]!, sections[index]!];
  data.value.sections = sections;
  await nextTick();
  const same = buttons(direction === -1 ? "section-up" : "section-down")[target];
  const other = buttons(direction === -1 ? "section-down" : "section-up")[target];
  focusAfterAction(same && same.getAttribute("aria-disabled") !== "true" ? same : (other ?? null), sectionsCard.value?.heading ?? null);
}

const title = computed(() => {
  if (loadError.value) {
    return "Nie udało się wczytać strony";
  }
  return view.value ? view.value.title : "Strona informacyjna";
});
const crumbs = computed(() => [{ label: "Treści" }, { label: "Strony informacyjne", to: { name: "content-pages" } }, { label: title.value }]);
</script>

<template>
  <ContentFormFrame
    :form="handle"
    :title="title"
    :crumbs="crumbs"
    :list-to="{ name: 'content-pages' }"
    list-label="Lista stron informacyjnych"
    :existing="true"
    new-label="Strona informacyjna"
  >
    <FormSection title="Strona">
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
            :maxlength="utf16MaxLength(120)"
            :aria-invalid="invalid ? 'true' : undefined"
            :aria-describedby="describedBy"
          />
        </template>
        <template #hint>
          Do 120 znaków. Adres strony jest stały.
          <a
            v-if="slug"
            data-testid="store-link"
            class="inline-flex items-center gap-1 rounded-sm font-medium text-primary hover:underline"
            :href="`${storeUrl}/${encodeURIComponent(slug)}`"
            target="_blank"
            rel="noopener"
            :aria-label="`Zobacz w sklepie: ${data.title || slug} (otwiera się w nowej karcie)`"
          >
            <ExternalLink
              class="size-3.5"
              aria-hidden="true"
            />
            Zobacz w sklepie
          </a>
        </template>
      </FormField>
      <FormField
        :control-id="ids.lead"
        label="Wstęp (opcjonalnie)"
        :errors="errorsAt('lead')"
        error-testid="lead-error"
      >
        <template #default="{ describedBy, invalid }">
          <Textarea
            :id="ids.lead"
            v-model="data.lead"
            data-testid="lead-input"
            rows="3"
            :maxlength="utf16MaxLength(400)"
            :aria-invalid="invalid ? 'true' : undefined"
            :aria-describedby="describedBy"
          />
        </template>
        <template #hint>
          Do 400 znaków, czysty tekst.
        </template>
      </FormField>
    </FormSection>

    <FormSection
      ref="sectionsCard"
      title="Sekcje"
    >
      <p
        id="page-format-hint"
        class="text-sm text-muted-foreground"
      >
        Treść to czysty tekst bez znaczników. Pusta linia oddziela akapity, a adresy http:// i https:// oraz e-maile są
        zamieniane w linki. Najwyżej {{ PAGE_SECTION_LIMIT }} sekcji.
      </p>
      <p
        v-for="text in errorsAt('sections')"
        :key="text"
        data-testid="sections-error"
        data-form-error
        class="text-sm text-status-danger"
      >
        {{ text }}
      </p>

      <p
        v-if="data.sections.length === 0"
        data-testid="sections-empty"
        class="text-sm text-muted-foreground"
      >
        Strona nie ma sekcji.
      </p>
      <ol
        ref="list"
        class="flex flex-col gap-4"
      >
        <li
          v-for="(section, index) in data.sections"
          :key="section.uid"
          data-testid="section-row"
          class="flex flex-col gap-3 rounded-md border border-separator p-4"
        >
          <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="text-sm font-semibold text-heading">Sekcja {{ index + 1 }}</span>
            <div class="flex items-center gap-1">
              <Button
                type="button"
                variant="outline"
                size="icon-sm"
                data-testid="section-up"
                :aria-label="`Przesuń w górę: sekcja ${index + 1}`"
                :aria-disabled="index === 0 ? 'true' : undefined"
                @click="index > 0 && move(index, -1)"
              >
                <ArrowUp aria-hidden="true" />
              </Button>
              <Button
                type="button"
                variant="outline"
                size="icon-sm"
                data-testid="section-down"
                :aria-label="`Przesuń w dół: sekcja ${index + 1}`"
                :aria-disabled="index === data.sections.length - 1 ? 'true' : undefined"
                @click="index < data.sections.length - 1 && move(index, 1)"
              >
                <ArrowDown aria-hidden="true" />
              </Button>
              <Button
                type="button"
                variant="outline"
                size="icon-sm"
                data-testid="section-remove"
                :aria-label="`Usuń: sekcja ${index + 1}`"
                @click="remove(index)"
              >
                <Trash2 aria-hidden="true" />
              </Button>
            </div>
          </div>
          <FormField
            :control-id="rowIds(section.uid).heading"
            label="Nagłówek"
            :errors="errorsAt(`sections[${index}].heading`)"
            error-testid="section-heading-error"
          >
            <template #default="{ describedBy, invalid }">
              <Input
                :id="rowIds(section.uid).heading"
                v-model="section.heading"
                data-testid="section-heading"
                autocomplete="off"
                :maxlength="utf16MaxLength(120)"
                :aria-invalid="invalid ? 'true' : undefined"
                :aria-describedby="describedBy"
              />
            </template>
          </FormField>
          <FormField
            :control-id="rowIds(section.uid).body"
            label="Treść"
            :errors="errorsAt(`sections[${index}].body`)"
            error-testid="section-body-error"
          >
            <template #default="{ describedBy, invalid }">
              <Textarea
                :id="rowIds(section.uid).body"
                v-model="section.body"
                data-testid="section-body"
                rows="6"
                :maxlength="utf16MaxLength(4000)"
                :aria-invalid="invalid ? 'true' : undefined"
                :aria-describedby="[describedBy, 'page-format-hint'].filter(Boolean).join(' ')"
              />
            </template>
          </FormField>
        </li>
      </ol>

      <div>
        <Button
          ref="addButton"
          type="button"
          variant="outline"
          data-testid="add-section"
          :disabled="data.sections.length >= PAGE_SECTION_LIMIT"
          @click="add"
        >
          <Plus aria-hidden="true" />
          Dodaj sekcję
        </Button>
      </div>
    </FormSection>
  </ContentFormFrame>
</template>
