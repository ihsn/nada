<template>
  <div>
    <v-breadcrumbs :items="breadcrumbItems" class="facets-breadcrumbs px-0 pt-0">
      <template #divider>
        <v-icon icon="mdi-chevron-right" size="16" />
      </template>
    </v-breadcrumbs>

    <v-row align="center" class="mb-4">
      <v-col cols="12" md="8">
        <h1 class="text-h5 font-weight-semibold text-high-emphasis mb-0">{{ t('facets_by_data_type', 'Facets by data type') }}</h1>
      </v-col>
      <v-col cols="12" md="4" class="d-flex justify-end ga-2">
        <v-btn variant="text" @click="router.push('/')">{{ t('facets_cancel', 'Cancel') }}</v-btn>
        <v-btn color="primary" variant="flat" prepend-icon="mdi-content-save" :loading="saving" :disabled="loading" @click="save">
          {{ t('facets_save', 'Save') }}
        </v-btn>
      </v-col>
    </v-row>

    <v-snackbar v-model="toast.open" :color="toast.color" location="bottom right" :timeout="4000">
      {{ toast.message }}
      <template #actions>
        <v-btn variant="text" size="small" @click="toast.open = false">{{ t('facets_dismiss', 'Dismiss') }}</v-btn>
      </template>
    </v-snackbar>

    <v-alert v-if="error" type="error" class="mb-4" density="compact" closable @click:close="error = null">
      {{ error }}
    </v-alert>

    <v-card v-if="loading" elevation="1">
      <v-card-text class="text-center py-12">
        <v-progress-circular indeterminate color="primary" size="64" class="mb-4" />
        <p class="text-medium-emphasis">{{ t('facets_loading', 'Loading…') }}</p>
      </v-card-text>
    </v-card>

    <v-card v-else elevation="1">
      <v-tabs v-model="activeTab" color="primary" class="border-b" show-arrows>
        <v-tab v-for="dtype in dataTypes" :key="dtype" :value="dtype" class="text-none">
          {{ typeLabels[dtype] || dtype }}
          <v-icon v-if="tabs[dtype]?.inherit" size="14" class="ml-1 text-medium-emphasis" :title="t('facets_uses_all_list', 'Uses the %s tab\'s list', allLabel)">mdi-link-variant</v-icon>
        </v-tab>
      </v-tabs>

      <v-window v-model="activeTab">
        <v-window-item v-for="dtype in dataTypes" :key="dtype" :value="dtype">
          <div v-if="tabs[dtype]" class="pa-4" style="max-width: 640px">
            <!-- Inherited tab: read-only view of the All list -->
            <template v-if="tabs[dtype].inherit">
              <v-alert type="info" variant="tonal" density="compact" class="mb-3">
                {{ t('facets_inherit_notice', 'This tab uses the %s tab\'s list, and follows any change made to it.', allLabel) }}
                <template #append>
                  <v-btn size="small" variant="flat" color="primary" @click="customize(dtype)">{{ t('facets_customize', 'Customize') }}</v-btn>
                </template>
              </v-alert>
              <div class="facet-list facet-list--readonly">
                <div v-for="item in shownItems(tabs.all.items)" :key="item.name" class="facet-row d-flex align-center px-3 py-2">
                  <span class="facet-title flex-grow-1">{{ item.title }}
                    <span class="text-caption text-medium-emphasis ml-1">[{{ item.name }}]</span>
                  </span>
                  <span class="facet-type d-inline-flex align-center ga-1 text-body-2 text-high-emphasis">
                    <v-icon size="18" :color="item.facet_type === 'core' ? 'blue-grey-darken-2' : 'primary'" :icon="item.facet_type === 'core' ? 'mdi-lock-outline' : 'mdi-tune-variant'" />
                    {{ item.facet_type === 'core' ? t('facets_type_system', 'System') : t('facets_type_custom', 'Custom') }}
                  </span>
                </div>
                <p v-if="!shownItems(tabs.all.items).length" class="text-body-2 text-medium-emphasis px-3 py-2 mb-0">
                  {{ t('facets_none_shown', 'No facets are shown.') }}
                </p>
              </div>
            </template>

            <!-- Own list -->
            <template v-else>
              <div v-if="dtype !== 'all'" class="d-flex justify-end mb-2">
                <v-btn size="small" variant="text" prepend-icon="mdi-link-variant" @click="useAllList(dtype)">
                  {{ t('facets_use_all_list', 'Use %s tab\'s list', allLabel) }}
                </v-btn>
              </div>
              <v-alert v-else-if="!allWasSaved" type="info" variant="tonal" density="compact" class="mb-3">
                {{ t('facets_all_not_saved', 'No list has been saved for this tab yet, so every enabled facet is shown. Save to keep this list.') }}
              </v-alert>

              <div class="d-flex align-center px-3 pb-1 text-caption text-medium-emphasis">
                <span class="flex-grow-1 ml-7">{{ t('facets_col_facet', 'Facet') }}</span>
                <span style="width: 64px" class="text-center">{{ t('facets_col_show', 'Show') }}</span>
              </div>
              <div :ref="el => registerList(el, dtype)" class="facet-list">
                <div
                  v-for="item in tabs[dtype].items"
                  :key="item.name"
                  :data-name="item.name"
                  class="facet-row d-flex align-center px-3 py-1"
                  :class="{ 'facet-row--disabled': !item.enabled }"
                >
                  <v-icon class="drag-handle mr-2 text-medium-emphasis flex-shrink-0" size="20">mdi-drag-vertical</v-icon>
                  <span class="facet-title flex-grow-1">{{ item.title }}
                    <span class="text-caption text-medium-emphasis ml-1">[{{ item.name }}]</span>
                  </span>
                  <span class="facet-status d-inline-flex justify-center flex-shrink-0 mx-3">
                    <v-tooltip v-if="!item.enabled" location="top" :text="t('facets_disabled', 'Disabled')">
                      <template #activator="{ props: tipProps }">
                        <v-icon v-bind="tipProps" size="20" color="grey" icon="mdi-minus-circle-outline" role="img" :aria-label="t('facets_disabled', 'Disabled')" />
                      </template>
                    </v-tooltip>
                  </span>
                  <span class="facet-type d-inline-flex align-center ga-1 text-body-2 text-high-emphasis flex-shrink-0">
                    <v-icon size="18" :color="item.facet_type === 'core' ? 'blue-grey-darken-2' : 'primary'" :icon="item.facet_type === 'core' ? 'mdi-lock-outline' : 'mdi-tune-variant'" />
                    {{ item.facet_type === 'core' ? t('facets_type_system', 'System') : t('facets_type_custom', 'Custom') }}
                  </span>
                  <div style="width: 64px" class="d-flex justify-center flex-shrink-0">
                    <v-tooltip v-if="!item.enabled" location="top" :text="t('facets_disabled_tooltip', 'This facet is disabled. Enable it on the Facets page to show it.')">
                      <template #activator="{ props: tipProps }">
                        <span v-bind="tipProps">
                          <v-switch :model-value="false" disabled color="primary" density="compact" hide-details />
                        </span>
                      </template>
                    </v-tooltip>
                    <v-switch v-else v-model="item.show" color="primary" density="compact" hide-details :aria-label="t('facets_show_aria', 'Show %s', item.title)" />
                  </div>
                </div>
              </div>
              <p v-if="!shownItems(tabs[dtype].items).length" class="text-body-2 text-warning px-3 pt-2 mb-0">
                {{ t('facets_empty_tab_warning', 'No facets are switched on: this tab\'s sidebar shows no facets.') }}
              </p>
            </template>
          </div>
        </v-window-item>
      </v-window>
    </v-card>
  </div>
</template>

<script setup>
import { ref, reactive, computed, inject, onMounted, onBeforeUnmount } from 'vue';
import { useRouter } from 'vue-router';
import Sortable from 'sortablejs';
import { useAppConfig, APP_CONFIG_KEY } from '@/shared/composables/useAppConfig';
import { useI18n } from '@/shared/composables/useI18n';
import { useFacetsApi } from '../composables/useFacetsApi';

const router = useRouter();
const { t } = useI18n();
const { siteUrl } = useAppConfig();
const { getOrdering, saveOrdering } = useFacetsApi();

const config     = inject(APP_CONFIG_KEY, window.APP_CONFIG || {});
const dataTypes  = config.reorderDataTypes || ['all'];
const typeLabels = config.dataTypeLabels || {};
const allLabel   = typeLabels.all || t('facets_all_tab', 'All');

const siteBaseUrl = computed(() => String(siteUrl.value || '').replace(/\/$/, ''));
const breadcrumbItems = computed(() => [
  { title: t('facets_admin', 'Admin'),  href: `${siteBaseUrl.value}/admin` },
  { title: t('facets_title', 'Facets'), href: `${siteBaseUrl.value}/admin/facets` },
  { title: t('facets_by_data_type', 'Facets by data type'), disabled: true },
]);

const activeTab   = ref(dataTypes[0]);
/** dtype => { inherit: bool, items: [{ name, title, facet_type, enabled, show }] } */
const tabs        = reactive({});
const facetsMap   = ref({});
const allWasSaved = ref(true);
const loading     = ref(true);
const saving      = ref(false);
const error       = ref(null);
const toast       = reactive({ open: false, message: '', color: 'success' });

const sortableInstances = {};

function registerList(el, dtype) {
  if (!el) return;
  if (sortableInstances[dtype]?.el === el) return;
  if (sortableInstances[dtype]) {
    sortableInstances[dtype].destroy();
  }
  sortableInstances[dtype] = Sortable.create(el, {
    handle: '.drag-handle',
    animation: 150,
    ghostClass: 'sortable-ghost',
    chosenClass: 'sortable-chosen',
    onEnd(evt) {
      const arr  = tabs[dtype].items;
      const item = arr.splice(evt.oldIndex, 1)[0];
      arr.splice(evt.newIndex, 0, item);
    },
  });
}

onBeforeUnmount(() => {
  for (const inst of Object.values(sortableInstances)) {
    inst.destroy();
  }
});

function shownItems(items) {
  return items.filter(i => i.show && i.enabled);
}

/** Every facet, the ones in $list first (in its order, switched on), then the rest (system first). */
function buildItems(list) {
  const facets = facetsMap.value;
  const make = (name, show) => ({
    name,
    title:      facets[name].title || name,
    facet_type: facets[name].facet_type,
    enabled:    Number(facets[name].enabled) === 1,
    show,
  });
  const ordered = list.filter(name => facets[name]).map(name => make(name, true));
  const rest = Object.keys(facets)
    .filter(name => !list.includes(name))
    .sort((a, b) => {
      const ta = facets[a].facet_type === 'core' ? 0 : 1;
      const tb = facets[b].facet_type === 'core' ? 0 : 1;
      return ta - tb || String(facets[a].title).localeCompare(String(facets[b].title));
    })
    .map(name => make(name, false));
  return [...ordered, ...rest];
}

function cloneItems(items) {
  return items.map(i => ({ ...i }));
}

function customize(dtype) {
  tabs[dtype].items   = cloneItems(tabs.all.items);
  tabs[dtype].inherit = false;
}

function useAllList(dtype) {
  if (sortableInstances[dtype]) {
    sortableInstances[dtype].destroy();
    delete sortableInstances[dtype];
  }
  tabs[dtype].inherit = true;
}

onMounted(async () => {
  try {
    const { ordering, facets } = await getOrdering();
    facetsMap.value = facets || {};

    // All: with no saved list the catalog shows every enabled facet.
    const allList = Array.isArray(ordering.all)
      ? ordering.all
      : Object.keys(facetsMap.value).filter(n => Number(facetsMap.value[n].enabled) === 1);
    allWasSaved.value = Array.isArray(ordering.all);

    for (const dtype of dataTypes) {
      if (dtype === 'all') {
        tabs[dtype] = { inherit: false, items: buildItems(allList) };
      } else if (Array.isArray(ordering[dtype])) {
        tabs[dtype] = { inherit: false, items: buildItems(ordering[dtype]) };
      } else {
        tabs[dtype] = { inherit: true, items: [] };
      }
    }
  } catch (e) {
    error.value = e?.response?.data?.message || e.message;
  } finally {
    loading.value = false;
  }
});

async function save() {
  saving.value = true;
  error.value  = null;
  try {
    // A disabled facet keeps its place: it shows again where it was once enabled.
    const payload = {};
    for (const dtype of dataTypes) {
      const tab = tabs[dtype];
      if (!tab) continue;
      payload[dtype] = tab.inherit ? null : tab.items.filter(i => i.show).map(i => i.name);
    }
    await saveOrdering({ tabs: payload });
    allWasSaved.value = true;
    toast.message = t('facets_saved', 'Saved.');
    toast.color   = 'success';
    toast.open    = true;
  } catch (e) {
    error.value = e?.response?.data?.message || e.message;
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

.border-b {
  border-bottom: 1px solid rgba(0, 0, 0, 0.12);
}

.facet-list {
  border: 1px solid rgba(0, 0, 0, 0.08);
  border-radius: 4px;
}
.facet-list--readonly {
  background-color: rgba(0, 0, 0, 0.02);
}

.facet-row {
  border-bottom: 1px solid rgba(0, 0, 0, 0.06);
  transition: background-color 0.15s;
  min-height: 44px;
}
.facet-row:last-child {
  border-bottom: none;
}
.facet-row--disabled .facet-title {
  opacity: 0.55;
}

.drag-handle {
  cursor: grab;
  flex-shrink: 0;
}
.drag-handle:active {
  cursor: grabbing;
}

.sortable-ghost {
  opacity: 0.4;
  background-color: rgb(var(--v-theme-primary), 0.08);
}
.sortable-chosen {
  background-color: rgba(0, 0, 0, 0.03);
}

.facet-type {
  width: 96px;
}
.facet-status {
  width: 24px;
}

.facet-title {
  font-size: 0.9rem;
}
</style>
