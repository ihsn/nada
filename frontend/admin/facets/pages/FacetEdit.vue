<template>
  <div>
    <v-breadcrumbs :items="breadcrumbItems" class="facets-breadcrumbs px-0 pt-0">
      <template #divider>
        <v-icon icon="mdi-chevron-right" size="16" />
      </template>
    </v-breadcrumbs>

    <div class="d-flex align-center mb-4">
      <v-btn icon="mdi-arrow-left" variant="text" size="small" @click="router.push('/')" />
      <h1 class="text-h5 font-weight-medium ml-2">{{ isSystem ? t('facets_edit_system', 'Edit System Facet') : t('facets_edit', 'Edit Facet') }}</h1>
      <v-spacer />
      <v-btn variant="text" color="primary" prepend-icon="mdi-view-column-outline" @click="router.push('/reorder')">{{ t('facets_choose_where', 'Choose where it appears') }}</v-btn>
    </div>

    <v-alert v-if="error" type="error" class="mb-4" density="compact" closable @click:close="error = null">
      {{ error }}
    </v-alert>

    <v-card v-if="loadingFacet" elevation="1">
      <v-card-text class="text-center py-12">
        <v-progress-circular indeterminate color="primary" size="64" class="mb-4" />
        <p class="text-medium-emphasis">{{ t('facets_loading_facet', 'Loading facet…') }}</p>
      </v-card-text>
    </v-card>

    <template v-else>
      <FacetForm :form="form" :name-disabled="true" :system="isSystem" />

      <div class="d-flex justify-end ga-2" style="margin-top: 32px">
        <v-btn variant="text" @click="router.push('/')">{{ t('facets_cancel', 'Cancel') }}</v-btn>
        <v-btn color="primary" variant="flat" prepend-icon="mdi-content-save" :loading="saving" @click="submit">
          {{ t('facets_save', 'Save') }}
        </v-btn>
      </div>
    </template>
  </div>
</template>

<script setup>
import { ref, reactive, computed, inject, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { useAppConfig } from '@/shared/composables/useAppConfig';
import { APP_CONFIG_KEY } from '@/shared/composables/useAppConfig';
import { useI18n } from '@/shared/composables/useI18n';
import { useFacetsApi } from '../composables/useFacetsApi';
import FacetForm from '../components/FacetForm.vue';

const props = defineProps({ name: { type: String, required: true } });

const router = useRouter();
const { t } = useI18n();
const { siteUrl } = useAppConfig();
const { getFacet, saveFacet } = useFacetsApi();

const config    = inject(APP_CONFIG_KEY, window.APP_CONFIG || {});
const dataTypes = config.dataTypes || [];

const siteBaseUrl = computed(() => String(siteUrl.value || '').replace(/\/$/, ''));
const breadcrumbItems = computed(() => [
  { title: t('facets_admin', 'Admin'),  href: `${siteBaseUrl.value}/admin` },
  { title: t('facets_title', 'Facets'), href: `${siteBaseUrl.value}/admin/facets` },
  { title: t('facets_crumb_edit', 'Edit'), disabled: true },
]);

function buildOptions(mappings) {
  const opts = {};
  for (const dtype of dataTypes) {
    opts[dtype] = mappings?.[dtype] || { field: '', subfield: '', filter: '', filter_value: '' };
  }
  return opts;
}

const loadingFacet = ref(true);
const saving       = ref(false);
const error        = ref(null);
const form         = reactive({ name: '', title: '', enabled: '1', options: {} });
const isSystem     = ref(false);

onMounted(async () => {
  try {
    const facet  = await getFacet(props.name);
    isSystem.value = facet.facet_type === 'core';
    form.name    = facet.name    || '';
    form.title   = facet.title   || '';
    form.enabled = String(facet.enabled ?? '1');
    form.options = buildOptions(facet.mappings);
  } catch (e) {
    error.value = e?.response?.data?.message || e.message || t('facets_load_failed', 'Failed to load facet.');
  } finally {
    loadingFacet.value = false;
  }
});

async function submit() {
  saving.value = true;
  error.value  = null;
  try {
    // A system facet: only the title is saved.
    const payload = isSystem.value
      ? { name: form.name, title: form.title }
      : {
          name:       form.name,
          title:      form.title,
          facet_type: 'user',
          enabled:    form.enabled,
          mappings:   form.options,
        };
    const result = await saveFacet(payload);
    const query  = { saved: form.name };
    if (!isSystem.value) query.custom = '1';
    if (result?.values_cleared) query.cleared = '1';
    router.push({ path: '/', query });
  } catch (e) {
    error.value = e?.response?.data?.message || e.message || t('facets_save_failed', 'Save failed.');
  } finally {
    saving.value = false;
  }
}
</script>

<style scoped>
.facets-breadcrumbs {
  font-size: 0.8125rem;
  margin-bottom: 0.5rem;
}
.facets-breadcrumbs :deep(.v-breadcrumbs-item),
.facets-breadcrumbs :deep(.v-breadcrumbs-divider) {
  font-size: 0.8125rem;
}
</style>
