<template>
  <div>
    <v-breadcrumbs :items="breadcrumbItems" class="facets-breadcrumbs px-0 pt-0">
      <template #divider>
        <v-icon icon="mdi-chevron-right" size="16" />
      </template>
    </v-breadcrumbs>

    <v-row align="center" class="mb-4">
      <v-col cols="12" md="6">
        <h1 class="text-h5 font-weight-semibold text-high-emphasis mb-0">{{ t('facets_title', 'Facets') }}</h1>
      </v-col>
      <v-col cols="12" md="6" class="d-flex justify-end ga-2">
        <v-btn variant="text" color="primary" prepend-icon="mdi-view-column-outline" @click="router.push('/reorder')">{{ t('facets_by_data_type', 'Facets by data type') }}</v-btn>
        <v-btn variant="text" color="primary" prepend-icon="mdi-database-refresh" @click="router.push('/indexer')">{{ t('facets_indexer', 'Indexer') }}</v-btn>
        <v-btn color="primary" prepend-icon="mdi-plus" @click="router.push('/new')">{{ t('facets_create', 'Create Facet') }}</v-btn>
      </v-col>
    </v-row>

    <v-alert
      v-if="savedNotice"
      type="success"
      variant="tonal"
      density="compact"
      class="mb-4"
      closable
      @click:close="dismissSavedNotice"
    >
      <div>
        {{ t('facets_saved_notice', 'Facet "%s" saved.', savedNotice.name) }}
        <template v-if="savedNotice.cleared">{{ t('facets_saved_cleared', 'It is disabled, so its indexed values were removed.') }}</template>
        <template v-else-if="savedNotice.custom">{{ t('facets_saved_reindex', 'Re-index if you changed its mappings or enabled it.') }}</template>
      </div>
      <div class="d-flex ga-2 mt-2">
        <v-btn size="small" variant="outlined" color="success" @click="router.push('/reorder')">{{ t('facets_choose_where', 'Choose where it appears') }}</v-btn>
        <v-btn v-if="savedNotice.custom && !savedNotice.cleared" size="small" variant="outlined" color="success" @click="router.push('/indexer')">{{ t('facets_open_indexer', 'Open indexer') }}</v-btn>
      </div>
    </v-alert>

    <v-snackbar v-model="toast.open" :color="toast.color" location="bottom right" :timeout="4000">
      {{ toast.message }}
      <template #actions>
        <v-btn variant="text" size="small" @click="toast.open = false">{{ t('facets_dismiss', 'Dismiss') }}</v-btn>
      </template>
    </v-snackbar>

    <v-card v-if="loading && !facets.length" elevation="1">
      <v-card-text class="text-center py-12">
        <v-progress-circular indeterminate color="primary" size="64" class="mb-4" />
        <p class="text-medium-emphasis">{{ t('facets_loading_facets', 'Loading facets…') }}</p>
      </v-card-text>
    </v-card>

    <v-card v-else elevation="1">
      <v-card-text class="pa-4 pb-2 d-flex align-center flex-wrap ga-3">
        <v-btn-toggle v-model="typeFilter" mandatory density="compact" variant="outlined" color="primary" divided>
          <v-btn value="all" class="text-none">{{ t('facets_filter_all', 'All (%d)', facets.length) }}</v-btn>
          <v-btn value="core" class="text-none">{{ t('facets_filter_system', 'System (%d)', countByType.core) }}</v-btn>
          <v-btn value="user" class="text-none">{{ t('facets_filter_custom', 'Custom (%d)', countByType.user) }}</v-btn>
        </v-btn-toggle>
      </v-card-text>

      <v-card-text v-if="typeFilter === 'user' && !countByType.user" class="text-center py-12">
        <v-icon size="64" color="grey" class="mb-4">mdi-filter-variant-remove</v-icon>
        <h2 class="text-h6 mb-2">{{ t('facets_no_custom', 'No custom facets') }}</h2>
        <p class="text-medium-emphasis mb-4">{{ t('facets_no_custom_help', 'Create a facet to filter the catalog by a metadata field.') }}</p>
        <v-btn color="primary" prepend-icon="mdi-plus" @click="router.push('/new')">{{ t('facets_create', 'Create Facet') }}</v-btn>
      </v-card-text>

      <v-data-table
        v-else
        :headers="headers"
        :items="visibleFacets"
        :loading="loading"
        item-value="id"
        class="elevation-0"
        hide-default-footer
        :items-per-page="-1"
      >
        <template #item.title="{ item }">
          <div class="py-2">
            <a
              class="text-primary text-decoration-none cursor-pointer font-weight-medium"
              @click="router.push(`/edit/${item.name}`)"
            >{{ item.title }}</a>
            <div class="facet-name text-medium-emphasis">{{ item.name }}</div>
          </div>
        </template>
        <template #item.facet_type="{ item }">
          <span class="d-inline-flex align-center ga-1 text-body-2 text-high-emphasis">
            <v-icon
              size="18"
              :color="item.facet_type === 'core' ? 'blue-grey-darken-2' : 'primary'"
              :icon="item.facet_type === 'core' ? 'mdi-lock-outline' : 'mdi-tune-variant'"
            />
            {{ item.facet_type === 'core' ? t('facets_type_system', 'System') : t('facets_type_custom', 'Custom') }}
          </span>
        </template>
        <template #item.enabled="{ item }">
          <v-tooltip location="top" :text="item.enabled == 1 ? t('facets_enabled', 'Enabled') : t('facets_disabled', 'Disabled')">
            <template #activator="{ props: tipProps }">
              <v-icon
                v-bind="tipProps"
                size="22"
                :color="item.enabled == 1 ? 'green-darken-1' : 'grey'"
                :icon="item.enabled == 1 ? 'mdi-check-circle' : 'mdi-minus-circle-outline'"
                :aria-label="item.enabled == 1 ? t('facets_enabled', 'Enabled') : t('facets_disabled', 'Disabled')"
                role="img"
              />
            </template>
          </v-tooltip>
        </template>
        <template #item.tabs="{ item }">
          <span v-if="item.enabled != 1" class="text-body-2 text-medium-emphasis">{{ t('facets_not_shown_disabled', 'Not shown (disabled)') }}</span>
          <span v-else-if="!item.tabs.length" class="text-body-2 text-medium-emphasis">{{ t('facets_not_shown_any', 'Not shown on any tab') }}</span>
          <div v-else class="d-flex flex-wrap ga-1 py-1">
            <v-chip
              v-for="tab in item.tabs"
              :key="tab"
              size="small"
              variant="flat"
              color="grey-lighten-2"
              class="tab-chip"
            >{{ typeLabels[tab] || tab }}</v-chip>
          </div>
        </template>
        <template #item.total="{ item }">
          <span v-if="item.facet_type === 'core'" class="text-medium-emphasis">—</span>
          <a
            v-else
            class="text-primary text-decoration-none cursor-pointer"
            :title="t('facets_terms', 'Terms')"
            @click="router.push(`/terms/${item.id}`)"
          >{{ item.total }}</a>
        </template>
        <template #item.actions="{ item }">
          <v-menu location="bottom end">
            <template #activator="{ props: menuProps }">
              <v-btn icon variant="text" v-bind="menuProps">
                <v-icon>mdi-dots-vertical</v-icon>
              </v-btn>
            </template>
            <v-list density="compact" min-width="170">
              <template v-if="item.facet_type === 'core'">
                <v-list-item prepend-icon="mdi-pencil" :title="t('facets_edit_title', 'Edit title')" @click="router.push(`/edit/${item.name}`)" />
              </template>
              <template v-else>
                <v-list-item prepend-icon="mdi-format-list-bulleted" :title="t('facets_terms', 'Terms')" @click="router.push(`/terms/${item.id}`)" />
                <v-list-item prepend-icon="mdi-pencil" :title="t('facets_action_edit', 'Edit')" @click="router.push(`/edit/${item.name}`)" />
                <v-divider />
                <v-list-item prepend-icon="mdi-delete" :title="t('facets_delete', 'Delete')" base-color="error" @click="openDeleteDialog(item)" />
              </template>
            </v-list>
          </v-menu>
        </template>
      </v-data-table>
    </v-card>

    <!-- Delete dialog -->
    <v-dialog v-model="deleteDialog.open" max-width="420">
      <v-card>
        <v-card-title class="text-h6 pa-4">{{ t('facets_delete_title', 'Delete Facet') }}</v-card-title>
        <v-divider />
        <v-card-text class="pa-4">
          <v-alert v-if="deleteDialog.error" type="error" class="mb-4" density="compact" closable @click:close="deleteDialog.error = null">
            {{ deleteDialog.error }}
          </v-alert>
          <p>{{ t('facets_delete_confirm', 'Delete "%s"?', deleteDialog.facet?.title) }}</p>
          <p class="text-medium-emphasis text-body-2 mt-2">
            {{ t('facets_delete_help', 'Its indexed values are removed and it is taken off every catalog tab. This action cannot be undone.') }}
          </p>
        </v-card-text>
        <v-divider />
        <v-card-actions class="pa-3">
          <v-spacer />
          <v-btn variant="text" @click="deleteDialog.open = false">{{ t('facets_cancel', 'Cancel') }}</v-btn>
          <v-btn color="error" variant="flat" :loading="deleteDialog.loading" @click="doDelete">{{ t('facets_delete', 'Delete') }}</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </div>
</template>

<script setup>
import { ref, reactive, computed, inject, onMounted, onBeforeUnmount } from 'vue';
import { useRouter, useRoute } from 'vue-router';
import { useAppConfig, APP_CONFIG_KEY } from '@/shared/composables/useAppConfig';
import { useI18n } from '@/shared/composables/useI18n';
import { useFacetsApi } from '../composables/useFacetsApi';

const router = useRouter();
const route  = useRoute();
const { t } = useI18n();
const { siteUrl } = useAppConfig();
const { loading, listFacets, deleteFacet } = useFacetsApi();

const config     = inject(APP_CONFIG_KEY, window.APP_CONFIG || {});
const typeLabels = config.dataTypeLabels || {};

const siteBaseUrl = computed(() => String(siteUrl.value || '').replace(/\/$/, ''));
const breadcrumbItems = computed(() => [
  { title: t('facets_admin', 'Admin'), href: `${siteBaseUrl.value}/admin` },
  { title: t('facets_title', 'Facets'), disabled: true },
]);

const headers = [
  { title: t('facets_col_title', 'Title'),       key: 'title',      sortable: false },
  { title: t('facets_col_type', 'Type'),         key: 'facet_type', sortable: false, width: 120 },
  { title: t('facets_col_status', 'Status'),     key: 'enabled',    sortable: false, width: 80, align: 'center' },
  { title: t('facets_col_shown_on', 'Shown on'), key: 'tabs',       sortable: false },
  { title: t('facets_col_terms', 'Terms'),       key: 'total',      sortable: false, width: 80 },
  { title: '',         key: 'actions',    sortable: false, align: 'end', width: 60 },
];

const facets     = ref([]);
const typeFilter = ref('all');
const toast      = reactive({ open: false, message: '', color: 'success' });
const deleteDialog = reactive({ open: false, facet: null, error: null, loading: false });

const countByType = computed(() => ({
  core: facets.value.filter(f => f.facet_type === 'core').length,
  user: facets.value.filter(f => f.facet_type !== 'core').length,
}));

const visibleFacets = computed(() => {
  if (typeFilter.value === 'all') return facets.value;
  if (typeFilter.value === 'core') return facets.value.filter(f => f.facet_type === 'core');
  return facets.value.filter(f => f.facet_type !== 'core');
});

/**
 * Set by the create/edit pages after a save (?saved=<name>&custom=1&cleared=1). Read once, then
 * taken off the URL, so a reload or a later visit to the list does not show it again.
 */
const savedNotice = ref(null);
if (route.query.saved) {
  savedNotice.value = {
    name:    String(route.query.saved),
    custom:  route.query.custom === '1',
    cleared: route.query.cleared === '1',
  };
  router.replace({ path: '/', query: {} });
}

let savedNoticeTimer = setTimeout(dismissSavedNotice, 15000);

function dismissSavedNotice() {
  savedNotice.value = null;
  clearTimeout(savedNoticeTimer);
}

onBeforeUnmount(() => clearTimeout(savedNoticeTimer));

function showToast(message, color = 'success') {
  toast.message = message;
  toast.color   = color;
  toast.open    = true;
}

onMounted(async () => {
  try {
    facets.value = await listFacets();
  } catch (e) {
    showToast(e?.response?.data?.message || e.message, 'error');
  }
});

function openDeleteDialog(facet) {
  deleteDialog.facet  = facet;
  deleteDialog.error  = null;
  deleteDialog.open   = true;
}

async function doDelete() {
  deleteDialog.loading = true;
  deleteDialog.error   = null;
  try {
    await deleteFacet(deleteDialog.facet.id);
    facets.value        = facets.value.filter(f => f.id !== deleteDialog.facet.id);
    deleteDialog.open   = false;
    showToast(t('facets_deleted', 'Facet deleted.'));
  } catch (e) {
    deleteDialog.error = e?.response?.data?.message || e.message;
  } finally {
    deleteDialog.loading = false;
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
.facet-name {
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 0.75rem;
  line-height: 1.3;
  user-select: all;
}
.tab-chip {
  color: rgba(0, 0, 0, 0.87) !important;
  font-weight: 500;
}
</style>
