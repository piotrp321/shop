<script setup lang="ts">
import { computed, ref, useId, watch } from "vue";
import { useRoute, useRouter } from "vue-router";
import { toast } from "vue-sonner";
import FormField from "@/components/FormField.vue";
import FormSection from "@/components/FormSection.vue";
import { Input } from "@/components/ui/input";
import { Label } from "@/components/ui/label";
import { Switch } from "@/components/ui/switch";
import { Textarea } from "@/components/ui/textarea";
import BannerImage from "@/content/BannerImage.vue";
import ContentFormFrame from "@/content/ContentFormFrame.vue";
import { useBannerForm } from "@/content/useBannerForm";
import { utf16MaxLength } from "@/lib/textLimit";
import { type FormImage, useImageUpload } from "@/products/useImageUpload";

const route = useRoute();
const router = useRouter();
const isExisting = computed(() => typeof route.params.id === "string");

// The upload of a photo lands in this list and is moved to the draft at once: a banner has one photo.
const landing = ref<FormImage[]>([]);
const upload = useImageUpload(landing, () => "");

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
} = useBannerForm({
  bannerId: () => (typeof route.params.id === "string" ? route.params.id : null),
  onSaved: () => {
    void router.push({ name: "content-banners" });
  },
  onLateSaved: (text) => {
    toast.success(text);
  },
  uploading: () => upload.uploading.value,
});
const handle = { loaded, loadError, busy, locked, safety, dirty, canSave, message, error, save, discard };

watch(landing, (images) => {
  const image = images.at(-1);
  if (image !== undefined) {
    data.value.imageKey = image.key;
    data.value.variants = image.variants;
    landing.value = [];
  }
});
// Another banner (or a new one) is another form: the upload of the previous one must not reach it.
watch(
  () => route.params.id,
  () => upload.abandon(),
);

const ids = {
  image: useId(),
  alt: useId(),
  eyebrow: useId(),
  title: useId(),
  text: useId(),
  linkPath: useId(),
  linkLabel: useId(),
  position: useId(),
  active: useId(),
  from: useId(),
  until: useId(),
};

const title = computed(() => {
  if (loadError.value) {
    return "Nie udało się wczytać baneru";
  }
  return view.value ? view.value.title : isExisting.value ? "Baner" : "Nowy baner";
});
const crumbs = computed(() => [{ label: "Treści" }, { label: "Banery", to: { name: "content-banners" } }, { label: title.value }]);
</script>

<template>
  <ContentFormFrame
    :form="handle"
    :title="title"
    :crumbs="crumbs"
    :list-to="{ name: 'content-banners' }"
    list-label="Lista banerów"
    :existing="isExisting"
    new-label="Nowy baner"
  >
    <FormSection title="Zdjęcie">
      <FormField
        :control-id="ids.image"
        label="Zdjęcie"
        :errors="errorsAt('imageKey')"
        error-testid="image-error"
      >
        <template #default="{ describedBy, invalid }">
          <BannerImage
            :control-id="ids.image"
            :variants="data.variants"
            :alt="data.imageAlt"
            :entries="upload.entries.value"
            :disabled="locked"
            :invalid="invalid"
            :described-by="describedBy"
            @add="(file) => upload.addFiles([file])"
            @retry="upload.retry"
            @dismiss="upload.dismiss"
          />
        </template>
        <template #hint>
          Kadr 4:5 (JPEG, PNG, WebP, AVIF albo HEIC). Zdjęcie jest wysyłane od razu, baner zapisuje się przyciskiem „Zapisz”.
        </template>
      </FormField>
      <FormField
        :control-id="ids.alt"
        label="Opis zdjęcia (alt)"
        :errors="errorsAt('imageAlt')"
        error-testid="alt-error"
      >
        <template #default="{ describedBy, invalid }">
          <Input
            :id="ids.alt"
            v-model="data.imageAlt"
            data-testid="alt-input"
            autocomplete="off"
            :maxlength="utf16MaxLength(200)"
            :aria-invalid="invalid ? 'true' : undefined"
            :aria-describedby="describedBy"
          />
        </template>
      </FormField>
    </FormSection>

    <FormSection title="Treść">
      <FormField
        :control-id="ids.eyebrow"
        label="Etykieta (opcjonalnie)"
        :errors="errorsAt('eyebrow')"
        error-testid="eyebrow-error"
      >
        <template #default="{ describedBy, invalid }">
          <Input
            :id="ids.eyebrow"
            v-model="data.eyebrow"
            data-testid="eyebrow-input"
            autocomplete="off"
            :maxlength="utf16MaxLength(60)"
            :aria-invalid="invalid ? 'true' : undefined"
            :aria-describedby="describedBy"
          />
        </template>
        <template #hint>
          Mały napis nad tytułem, do 60 znaków.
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
          Do 80 znaków.
        </template>
      </FormField>
      <FormField
        :control-id="ids.text"
        label="Tekst (opcjonalnie)"
        :errors="errorsAt('text')"
        error-testid="text-error"
      >
        <template #default="{ describedBy, invalid }">
          <Textarea
            :id="ids.text"
            v-model="data.text"
            data-testid="text-input"
            rows="3"
            :maxlength="utf16MaxLength(200)"
            :aria-invalid="invalid ? 'true' : undefined"
            :aria-describedby="describedBy"
          />
        </template>
        <template #hint>
          Do 200 znaków.
        </template>
      </FormField>
    </FormSection>

    <FormSection title="Link">
      <div class="grid gap-4 md:grid-cols-2">
        <FormField
          :control-id="ids.linkPath"
          label="Adres w sklepie (opcjonalnie)"
          :errors="errorsAt('linkPath')"
          error-testid="link-path-error"
        >
          <template #default="{ describedBy, invalid }">
            <Input
              :id="ids.linkPath"
              v-model="data.linkPath"
              data-testid="link-path-input"
              autocomplete="off"
              inputmode="url"
              :maxlength="utf16MaxLength(200)"
              :aria-invalid="invalid ? 'true' : undefined"
              :aria-describedby="describedBy"
            />
          </template>
          <template #hint>
            Ścieżka sklepu zaczynająca się od „/”, np. /turystyka. Bez adresu baner nie ma przycisku.
          </template>
        </FormField>
        <FormField
          :control-id="ids.linkLabel"
          label="Etykieta przycisku"
          :errors="errorsAt('linkLabel')"
          error-testid="link-label-error"
        >
          <template #default="{ describedBy, invalid }">
            <Input
              :id="ids.linkLabel"
              v-model="data.linkLabel"
              data-testid="link-label-input"
              autocomplete="off"
              :maxlength="utf16MaxLength(40)"
              :aria-invalid="invalid ? 'true' : undefined"
              :aria-describedby="describedBy"
            />
          </template>
          <template #hint>
            Wymagana, gdy jest adres. Do 40 znaków.
          </template>
        </FormField>
      </div>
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
                Aktywny
              </Label>
            </div>
          </template>
          <template #hint>
            Baneru się nie usuwa: nieaktywny nie jest pokazywany. Banerów może być najwyżej 10.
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
            Liczba od 0 do 999: banery są pokazywane od najmniejszej.
          </template>
        </FormField>
        <FormField
          :control-id="ids.from"
          label="Widoczny od (opcjonalnie)"
          :errors="errorsAt('visibleFrom')"
          error-testid="visible-from-error"
        >
          <template #default="{ describedBy, invalid }">
            <Input
              :id="ids.from"
              v-model="data.visibleFrom"
              data-testid="visible-from-input"
              type="datetime-local"
              :aria-invalid="invalid ? 'true' : undefined"
              :aria-describedby="describedBy"
            />
          </template>
          <template #hint>
            Czas polski. Puste: od razu. Zmiana wchodzi na stronę najpóźniej po 30 sekundach.
          </template>
        </FormField>
        <FormField
          :control-id="ids.until"
          label="Widoczny do (opcjonalnie)"
          :errors="errorsAt('visibleUntil')"
          error-testid="visible-until-error"
        >
          <template #default="{ describedBy, invalid }">
            <Input
              :id="ids.until"
              v-model="data.visibleUntil"
              data-testid="visible-until-input"
              type="datetime-local"
              :aria-invalid="invalid ? 'true' : undefined"
              :aria-describedby="describedBy"
            />
          </template>
          <template #hint>
            Czas polski, po „Widoczny od”. Puste: bez końca.
          </template>
        </FormField>
      </div>
    </FormSection>
  </ContentFormFrame>
</template>
