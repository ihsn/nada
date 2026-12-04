<script setup>
import { ref, reactive, computed, watch, nextTick, onMounted, onBeforeUnmount } from 'vue';
import { useRoute } from 'vue-router';
import Sortable from 'sortablejs';
import { useAppConfig } from '@/shared/composables/useAppConfig';
import { useSiteConfigurationsApi } from '../composables/useSiteConfigurationsApi';
import { SECTION_DEFS } from '../sections';
import '../site-config-layout.css';

defineOptions({ name: 'SiteConfigurationsPage' });

const route = useRoute();
const { config, siteUrl } = useAppConfig();
const {
  fetchSettings,
  fetchMeta,
  saveSettings,
  removeSetting,
  fetchTestEmailForm,
  sendTestEmail,
  saveDatasetTypesOrder,
} = useSiteConfigurationsApi();

/** Matches legacy dropdown in application/views/site_configurations/test_email.php */
const testEmailUseragents = [
  { value: 'CodeIgniter', title: 'Default' },
  { value: 'PHPMailer', title: 'PHPMailer' },
];

const testEmailForm = reactive({
  smtp_host: '',
  smtp_port: '',
  smtp_auth: false,
  smtp_crypto: '',
  useragent: 'CodeIgniter',
  mail_from: '',
  smtp_user: '',
  smtp_pass: '',
  mail_to: '',
});
const testEmailLoading = ref(false);
const testEmailSending = ref(false);
const testEmailFullResponse = ref('');
const adminHeaderColorDialog = ref(false);
const adminHeaderDraftColor = ref('#212121');
const adminHeaderSwatches = [
  ['#212121', '#263238', '#1b1f3b', '#004d40', '#3e2723', '#4a148c', '#0d47a1', '#111827'],
];

function tr(key) {
  const v = config.value?.translations?.[key];
  return v !== undefined && v !== '' ? v : key;
}

const activeSection = computed(() =>
  typeof route.params.section === 'string' ? route.params.section : 'general',
);
const displayManagerUrl = computed(() => {
  const base = String(siteUrl.value || '').replace(/\/$/, '');
  return `${base}/admin/display_templates`;
});
const settings = ref({});
/** Live field value: lets a URL be entered and nada-ai selected in one save. */
const nadaAiUrlEntered = computed(() => String(settings.value.nada_ai_url || '').trim() !== '');
const meta = ref({});
/** Secret settings are never returned by the API; meta says which ones hold a value. */
const secretsSet = computed(() => meta.value?.secrets_set || {});
const clearSecretDialog = ref(false);
const clearSecretKey = ref('');
const clearingSecret = ref(false);
const langRows = ref([]);
const useDisplayByType = ref({});

/** Catalog search type tabs — ordered by survey_types.weight (first = leftmost). */
const datasetTypes = ref([]);
const datasetTypesBaseline = ref('[]');
let datasetTypesListEl = null;
let datasetTypesSortable = null;

const datasetTypesDirty = computed(
  () => JSON.stringify(datasetTypes.value.map((row) => row.code)) !== datasetTypesBaseline.value,
);

function hydrateDatasetTypes(list) {
  const rows = Array.isArray(list) ? list.map((row) => ({ ...row })) : [];
  datasetTypes.value = rows;
  datasetTypesBaseline.value = JSON.stringify(rows.map((row) => row.code));
}

function destroyDatasetTypesSortable() {
  if (datasetTypesSortable) {
    datasetTypesSortable.destroy();
    datasetTypesSortable = null;
  }
}

function initDatasetTypesSortable(el = datasetTypesListEl) {
  if (!el || activeSection.value !== 'catalog') {
    destroyDatasetTypesSortable();
    return;
  }
  // Already bound to this element (avoid tearing down mid-drag on re-renders).
  if (datasetTypesSortable && datasetTypesSortable.el === el) {
    return;
  }
  destroyDatasetTypesSortable();
  datasetTypesSortable = Sortable.create(el, {
    handle: '.drag-handle',
    draggable: '.site-config-dataset-types-item',
    animation: 150,
    ghostClass: 'sortable-ghost',
    chosenClass: 'sortable-chosen',
    onEnd(evt) {
      const { oldIndex, newIndex } = evt;
      if (oldIndex == null || newIndex == null || oldIndex === newIndex) return;
      // Replace the array so Vue and Sortable stay in sync (in-place splice snaps back).
      const next = datasetTypes.value.slice();
      const [moved] = next.splice(oldIndex, 1);
      next.splice(newIndex, 0, moved);
      datasetTypes.value = next;
    },
  });
}

/** Keep the list element; Sortable is (re)bound when Catalog is active. */
function registerDatasetTypesList(el) {
  datasetTypesListEl = el || null;
  if (!el) {
    destroyDatasetTypesSortable();
    return;
  }
  if (activeSection.value === 'catalog') {
    nextTick(() => initDatasetTypesSortable(el));
  }
}

const DEFAULT_STUDY_TYPES = [
  { value: 'survey', titleKey: 'legacy_study_type_survey' },
  { value: 'script', titleKey: 'legacy_study_type_script' },
  { value: 'timeseries', titleKey: 'legacy_study_type_timeseries' },
  { value: 'timeseries-db', titleKey: 'legacy_study_type_timeseries_db' },
  { value: 'geospatial', titleKey: 'legacy_study_type_geospatial' },
  { value: 'document', titleKey: 'legacy_study_type_document' },
  { value: 'table', titleKey: 'legacy_study_type_table' },
  { value: 'image', titleKey: 'legacy_study_type_image' },
  { value: 'video', titleKey: 'legacy_study_type_video' },
];

const catalogStudyTypes = computed(() => {
  const fromMeta = meta.value?.catalog_study_types;
  if (Array.isArray(fromMeta) && fromMeta.length) {
    return fromMeta;
  }
  return DEFAULT_STUDY_TYPES.map((row) => ({
    value: row.value,
    title: tr(row.titleKey),
  }));
});

function hydrateDisplaySwitches(listed) {
  const raw = Array.isArray(listed) ? listed : [];
  const map = {};
  for (const row of catalogStudyTypes.value) {
    const value = row.value;
    map[value] = !raw.includes(value) && !(value === 'timeseries-db' && raw.includes('timeseriesdb'));
  }
  useDisplayByType.value = map;
}

function legacyPayloadFromSwitches() {
  return catalogStudyTypes.value
    .map((row) => row.value)
    .filter((value) => useDisplayByType.value[value] === false);
}
const loading = ref(true);
const saving = ref(false);
const snackbar = ref(false);
const snackbarText = ref('');
const snackbarIsError = ref(false);

const ui = computed(() => config.value?.ui || {});
const emailConfigFileExists = computed(() => !!meta.value?.email_config_file_exists);
const adminHeaderPreviewColor = computed(() => {
  const value = String(settings.value?.admin_header_background || '').trim();
  return /^#[0-9a-fA-F]{6}$/.test(value) ? value : '#212121';
});

function openAdminHeaderColorDialog() {
  adminHeaderDraftColor.value = adminHeaderPreviewColor.value;
  adminHeaderColorDialog.value = true;
}

function cancelAdminHeaderColorDialog() {
  adminHeaderColorDialog.value = false;
}

function applyAdminHeaderColorDialog() {
  settings.value.admin_header_background = adminHeaderDraftColor.value;
  adminHeaderColorDialog.value = false;
}

const editEmailHtml = computed(
  () =>
    config.value?.translations?.edit_email_settings ||
    'Email is configured in <code>application/config/email.php</code>.'
);

const isoSelectItems = computed(() => {
  const iso = meta.value?.iso_languages || {};
  return Object.keys(iso).map((code) => {
    const row = iso[code];
    const name = row?.name ?? code;
    const display = row?.display ?? '';
    return {
      value: code,
      title: `${name} — ${display} (${code})`,
    };
  });
});

const defaultLanguageItems = computed(() => {
  const folders = meta.value?.available_folders || [];
  const codes = meta.value?.language_codes || {};
  return folders.map((folder) => ({
    value: folder,
    title: codes[folder]?.display ? String(codes[folder].display) : folder.charAt(0).toUpperCase() + folder.slice(1),
  }));
});

function buildLangRows(folders, supported) {
  const sup = Array.isArray(supported) ? supported : [];
  return (folders || []).map((folder) => {
    const ex = sup.find((s) => s.folder === folder);
    return {
      folder,
      enabled: !!ex,
      code: ex?.code ?? '',
      display: ex?.display ?? '',
      direction: ex?.direction ?? '',
    };
  });
}

function onIsoChange(row) {
  const iso = meta.value?.iso_languages || {};
  const code = row.code;
  if (!code || !iso[code]) {
    row.display = '';
    row.direction = '';
    return;
  }
  row.display = iso[code].display ?? '';
  row.direction = iso[code].direction ?? 'ltr';
}

function supportedPayloadFromRows() {
  return langRows.value
    .filter((r) => r.enabled)
    .map((r) => ({
      folder: r.folder,
      display: r.display || (r.folder.charAt(0).toUpperCase() + r.folder.slice(1)),
      code: (r.code || '').trim(),
      direction: r.direction || 'ltr',
    }));
}

function pickSectionPayload(sectionId) {
  const def = SECTION_DEFS.find((s) => s.id === sectionId);
  if (!def) return {};
  const out = {};
  for (const k of def.keys) {
    if (k === 'supported_languages') {
      out[k] = supportedPayloadFromRows();
    } else if (k === 'legacy_study_templates') {
      out[k] = legacyPayloadFromSwitches();
    } else if (settings.value[k] !== undefined) {
      out[k] = settings.value[k];
    }
  }
  return out;
}

/** Each section's payload as loaded, to tell whether the Save button has anything to save. */
const baselinePayloads = ref({});
const sectionDirty = computed(() => {
  const baseline = baselinePayloads.value[activeSection.value];
  return baseline !== undefined && JSON.stringify(pickSectionPayload(activeSection.value)) !== baseline;
});
const datasetTypesSaving = ref(false);

async function reloadAll() {
  const [s, m] = await Promise.all([fetchSettings(), fetchMeta()]);
  if (s.data_classifications_enabled === undefined || s.data_classifications_enabled === '') {
    s.data_classifications_enabled = 'yes';
  }
  if (s.search_engine === undefined || s.search_engine === '') {
    s.search_engine = 'database';
  }
  if (s.search_index_engine === undefined || s.search_index_engine === '') {
    s.search_index_engine = 'none';
  }
  if (s.nada_ai_debug === undefined || s.nada_ai_debug === '') {
    s.nada_ai_debug = 'false';
  }
  if (s.nada_ai_on_outage === undefined || s.nada_ai_on_outage === '') {
    s.nada_ai_on_outage = 'database';
  }
  if (s.nada_ai_multilingual === undefined || s.nada_ai_multilingual === '') {
    s.nada_ai_multilingual = 'no';
  }
  if (s.tables_api_cache_enabled === undefined || s.tables_api_cache_enabled === '') {
    s.tables_api_cache_enabled = 'yes';
  }
  if (s.tables_api_cache_min_limit === undefined || s.tables_api_cache_min_limit === '') {
    s.tables_api_cache_min_limit = '1000';
  }
  if (s.tables_api_cache_max_entries === undefined || s.tables_api_cache_max_entries === '') {
    s.tables_api_cache_max_entries = '2000';
  }
  if (s.deposit_max_upload_size === undefined || s.deposit_max_upload_size === '') {
    s.deposit_max_upload_size = '2048';
  }
  if (s.site_user_register === undefined || s.site_user_register === '') {
    s.site_user_register = 'yes';
  }
  if (s.site_notice_enabled === undefined || s.site_notice_enabled === '') {
    s.site_notice_enabled = 'no';
  }
  if (s.site_notice_remember_minutes === undefined || s.site_notice_remember_minutes === '') {
    s.site_notice_remember_minutes = '10';
  }
  if (s.site_notice_bar_enabled === undefined || s.site_notice_bar_enabled === '') {
    s.site_notice_bar_enabled = 'no';
  }
  settings.value = { ...s };
  meta.value = { ...m };
  savedEngine.value = s.search_engine;
  savedIndexEngine.value = s.search_index_engine;
  initEngineSections();
  langRows.value = buildLangRows(m.available_folders, settings.value.supported_languages);
  hydrateDisplaySwitches(settings.value.legacy_study_templates);
  hydrateDatasetTypes(m.dataset_types);
  baselinePayloads.value = Object.fromEntries(
    SECTION_DEFS.map((def) => [def.id, JSON.stringify(pickSectionPayload(def.id))]),
  );
}

async function loadTestEmailSection() {
  testEmailLoading.value = true;
  try {
    const f = await fetchTestEmailForm();
    Object.assign(testEmailForm, {
      smtp_host: String(f.smtp_host ?? ''),
      smtp_port: String(f.smtp_port ?? ''),
      smtp_auth: !!f.smtp_auth,
      smtp_crypto: String(f.smtp_crypto ?? ''),
      useragent: String(f.useragent ?? 'CodeIgniter'),
      mail_from: String(f.mail_from ?? ''),
      smtp_user: String(f.smtp_user ?? ''),
      smtp_pass: String(f.smtp_pass ?? ''),
      mail_to: '',
    });
    testEmailFullResponse.value = '';
  } catch (e) {
    snackbarIsError.value = true;
    snackbarText.value = e?.message || String(e);
    snackbar.value = true;
  } finally {
    testEmailLoading.value = false;
  }
}

async function submitTestEmail() {
  testEmailSending.value = true;
  try {
    const res = await sendTestEmail({
      smtp_host: testEmailForm.smtp_host,
      smtp_port: String(testEmailForm.smtp_port ?? ''),
      smtp_auth: testEmailForm.smtp_auth,
      smtp_crypto: testEmailForm.smtp_crypto,
      useragent: testEmailForm.useragent,
      mail_from: testEmailForm.mail_from,
      smtp_user: testEmailForm.smtp_user,
      smtp_pass: testEmailForm.smtp_pass,
      mail_to: testEmailForm.mail_to,
    });
    testEmailFullResponse.value = JSON.stringify(res, null, 2);
    snackbarIsError.value = !res.sent;
    snackbarText.value = res.sent ? tr('test_email_send_ok') : tr('test_email_send_failed');
    snackbar.value = true;
  } catch (e) {
    snackbarIsError.value = true;
    snackbarText.value = e?.message || String(e);
    snackbar.value = true;
    testEmailFullResponse.value = JSON.stringify(
      {
        status: 'error',
        message: e?.response?.data?.message || e?.message || String(e),
        response: e?.response?.data || null,
      },
      null,
      2,
    );
  } finally {
    testEmailSending.value = false;
  }
}

const SAVE_ERROR_KEYS = {
  NADA_AI_URL_REQUIRED: 'error_nada_ai_url_required',
  SEARCH_ENGINE_NOT_INDEXED: 'error_search_engine_not_indexed',
  'INVALID_VALUE:search_engine': 'error_invalid_search_engine',
  'INVALID_VALUE:search_index_engine': 'error_invalid_search_index_engine',
  'INVALID_VALUE:nada_ai_on_outage': 'error_invalid_nada_ai_on_outage',
  'INVALID_VALUE:nada_ai_multilingual': 'error_invalid_nada_ai_multilingual',
  'INVALID_URL:nada_ai_url': 'error_invalid_nada_ai_url',
  'INVALID_VALUE:tables_api_cache_min_limit': 'error_invalid_tables_api_cache_min_limit',
  'INVALID_VALUE:tables_api_cache_max_entries': 'error_invalid_tables_api_cache_max_entries',
  ORDER_REQUIRED: 'error_dataset_types_order_required',
  ORDER_INCOMPLETE: 'error_dataset_types_order_incomplete',
};

function errorText(e) {
  const raw = e?.response?.data?.message || e?.message || String(e);
  const key = SAVE_ERROR_KEYS[raw];
  return key ? tr(key) : raw;
}

function askClearSecret(key) {
  clearSecretKey.value = key;
  clearSecretDialog.value = true;
}

async function confirmClearSecret() {
  const key = clearSecretKey.value;
  clearingSecret.value = true;
  try {
    await removeSetting(key);
    // Refresh only meta so unsaved edits elsewhere on the page are kept.
    meta.value = { ...(await fetchMeta()) };
    settings.value = { ...settings.value, [key]: '' };
    snackbarIsError.value = false;
    snackbarText.value = tr('secret_cleared');
  } catch (e) {
    snackbarIsError.value = true;
    snackbarText.value = errorText(e);
  } finally {
    snackbar.value = true;
    clearingSecret.value = false;
    clearSecretDialog.value = false;
  }
}

async function saveCurrentSection() {
  if (activeSection.value === 'mail' && emailConfigFileExists.value) {
    return;
  }
  saving.value = true;
  try {
    const payload = pickSectionPayload(activeSection.value);
    await saveSettings(payload);
    snackbarIsError.value = false;
    snackbarText.value = tr('form_update_success');
    snackbar.value = true;
    await reloadAll();
  } catch (e) {
    snackbarIsError.value = true;
    snackbarText.value = errorText(e);
    snackbar.value = true;
  } finally {
    saving.value = false;
  }
}

async function saveDatasetTypesSection() {
  datasetTypesSaving.value = true;
  try {
    const types = await saveDatasetTypesOrder(datasetTypes.value.map((row) => row.code));
    hydrateDatasetTypes(types);
    snackbarIsError.value = false;
    snackbarText.value = tr('form_update_success');
    snackbar.value = true;
  } catch (e) {
    snackbarIsError.value = true;
    snackbarText.value = errorText(e);
    snackbar.value = true;
  } finally {
    datasetTypesSaving.value = false;
  }
}

const currentTitle = computed(() => {
  const def = SECTION_DEFS.find((s) => s.id === activeSection.value);
  return def ? tr(def.titleKey) : '';
});

/** Hide Save for tooling-only sections and when mail uses config/email.php only */
const saveVisible = computed(() => {
  if (activeSection.value === 'mail') return false;
  return true;
});

const pathsOk = computed(() => meta.value?.paths_ok || {});

/** The engine sections of the page, one per search_engine value. */
const ENGINE_GROUPS = ['database', 'solr', 'nada_ai'];
/** The engine as saved (loaded with the settings), for the line at the top of the section. */
const savedEngine = ref('database');
const draftEngine = computed(() => settings.value.search_engine || 'database');

/**
 * The engine whose index NADA keeps in sync (search_index_engine). The search engine is the database or this one:
 * picking another search engine makes it the index engine too, and changing the index engine away from the search
 * engine puts the search back on the database.
 */
const INDEX_ENGINES = ['none', 'solr', 'nada_ai'];
const savedIndexEngine = ref('none');
const indexEngineLabel = (engine) => (engine === 'none' ? tr('search_index_engine_none') : tr(`search_engine_${engine}`));
const indexEngineItems = computed(() => INDEX_ENGINES.map((value) => ({ value, title: indexEngineLabel(value) })));
const indexEngineChoice = computed({
  get: () => settings.value.search_index_engine || 'none',
  set: (engine) => {
    settings.value.search_index_engine = engine;
    if (draftEngine.value !== 'database' && draftEngine.value !== engine) {
      settings.value.search_engine = 'database';
    }
  },
});
const nadaAiInUse = computed(() => isSelected('nada_ai') || indexEngineChoice.value === 'nada_ai');
/** The section open in the accordion; opening one does not change the setting. */
const openEnginePanel = ref(null);

const isSelected = (group) => draftEngine.value === group;
/** The radio of the section headers: the selected engine section (picking one also opens it). */
const engineChoice = computed({
  get: () => draftEngine.value,
  set: (group) => selectEngineGroup(group),
});
const groupTitle = (group) => tr(`search_engine_${group}`);
const groupNote = (group) => tr(`search_engine_${group}_note`);

function selectEngineGroup(group) {
  settings.value.search_engine = group;
  if (group !== 'database') settings.value.search_index_engine = group;
  openEnginePanel.value = group;
}
function initEngineSections() {
  if (openEnginePanel.value === null) openEnginePanel.value = draftEngine.value;
}

const depositMeta = computed(() => meta.value?.datadeposit || {});
const depositEnabled = computed(() => depositMeta.value?.enabled === true);
const depositAllowedTypes = computed(() => {
  const list = depositMeta.value?.allowed_resource_types;
  return Array.isArray(list) ? list : [];
});
const depositAllowedTypesLabel = computed(() =>
  depositAllowedTypes.value.length ? depositAllowedTypes.value.join(', ') : '—',
);

const PAGE_ALERT_MS = 4000;
let pageAlertTimer;
watch([snackbar, snackbarText], () => {
  clearTimeout(pageAlertTimer);
  if (!snackbar.value) return;
  pageAlertTimer = window.setTimeout(() => {
    snackbar.value = false;
  }, PAGE_ALERT_MS);
});

onBeforeUnmount(() => {
  clearTimeout(pageAlertTimer);
  destroyDatasetTypesSortable();
});

watch(
  () => activeSection.value,
  async (id) => {
    if (id === 'mail') {
      loadTestEmailSection();
    }
    if (id === 'catalog') {
      await nextTick();
      initDatasetTypesSortable();
    } else {
      destroyDatasetTypesSortable();
    }
  },
  { immediate: true },
);

onMounted(async () => {
  loading.value = true;
  try {
    await reloadAll();
  } catch (e) {
    snackbarIsError.value = true;
    snackbarText.value = e?.message || String(e);
    snackbar.value = true;
  } finally {
    loading.value = false;
  }
});

</script>

<template>
  <v-app class="site-config-app">
    <v-main class="site-config-page-bg">
      <v-container fluid class="site-config-main py-6">
        <header class="site-config-page-header">
          <h1 class="site-config-page-title text-h5 font-weight-medium">
            {{ tr('site_configurations') }}
          </h1>
          <v-alert
            v-if="snackbar"
            class="site-config-page-alert"
            :class="snackbarIsError ? 'site-config-page-alert--error' : 'site-config-page-alert--success'"
            variant="flat"
            density="comfortable"
            closable
            @click:close="snackbar = false"
          >
            {{ snackbarText }}
          </v-alert>
        </header>

        <div v-if="loading" class="d-flex justify-center py-12">
          <v-progress-circular indeterminate color="primary" />
        </div>

        <div v-else class="site-config-layout">
          <aside class="site-config-nav bg-surface">
            <v-list nav density="compact" class="pa-2">
              <v-list-item
                v-for="s in SECTION_DEFS"
                :key="s.id"
                :to="{ name: 'site-config-section', params: { section: s.id } }"
                :active="route.params.section === s.id"
                color="primary"
                rounded="lg"
              >
                <v-list-item-title class="text-body-2">
                  {{ tr(s.titleKey) }}
                </v-list-item-title>
              </v-list-item>
            </v-list>
          </aside>

          <div class="site-config-panels">
          <!-- General -->
          <v-card v-show="activeSection === 'general'" elevation="1" rounded="lg" class="bg-surface">
            <div class="pa-4 site-config-card-inner">
              <div class="site-config-card__header d-flex align-center justify-space-between flex-wrap gap-3">
                <h2 class="site-config-card__title">
                  {{ currentTitle }}
                </h2>
                <v-btn
                  v-if="saveVisible"
                  color="primary"
                  :loading="saving"
                  prepend-icon="mdi-content-save"
                  @click="saveCurrentSection"
                >
                  {{ tr('update') }}<span v-if="sectionDirty" class="ml-1" :title="tr('unsaved_changes')">*</span>
                </v-btn>
              </div>
              <v-row dense>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('website_title') }}</label>
                <v-text-field v-model="settings.website_title" variant="outlined" density="comfortable" hide-details="auto" />
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('default_home_page') }}</label>
                <div class="site-config-field--fixed-width">
                  <v-text-field
                    v-model="settings.default_home_page"
                    variant="outlined"
                    density="comfortable"
                    hide-details="auto"
                  />
                </div>
                <div class="site-config-field__hint">{{ tr('instruction_default_home_page') }}</div>
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('webmaster_name') }}</label>
                <div class="site-config-field--fixed-width">
                  <v-text-field
                    v-model="settings.website_webmaster_name"
                    variant="outlined"
                    density="comfortable"
                    hide-details="auto"
                  />
                </div>
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('webmaster_email') }}</label>
                <div class="site-config-field--fixed-width">
                  <v-text-field
                    v-model="settings.website_webmaster_email"
                    variant="outlined"
                    density="comfortable"
                    hide-details="auto"
                  />
                </div>
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('max_resource_upload_size') }}</label>
                <div class="site-config-field--fixed-width">
                  <v-text-field
                    v-model="settings.max_resource_upload_size"
                    variant="outlined"
                    density="comfortable"
                    hide-details="auto"
                  />
                </div>
                <div class="site-config-field__hint">{{ tr('max_resource_upload_size_note') }}</div>
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">Admin header background</label>
                <div class="d-flex align-center ga-2 flex-wrap">
                  <div class="site-config-field--fixed-width">
                    <v-text-field
                      v-model="settings.admin_header_background"
                      variant="outlined"
                      density="comfortable"
                      hide-details="auto"
                      placeholder="#212121"
                    />
                  </div>
                  <div
                    class="rounded border"
                    role="button"
                    tabindex="0"
                    style="width: 46px; height: 46px;"
                    :style="{ backgroundColor: adminHeaderPreviewColor }"
                    aria-label="Admin header background preview"
                    title="Pick background color"
                    @click="openAdminHeaderColorDialog"
                    @keydown.enter.prevent="openAdminHeaderColorDialog"
                    @keydown.space.prevent="openAdminHeaderColorDialog"
                  />
                </div>
                <v-dialog v-model="adminHeaderColorDialog" max-width="460">
                  <v-card>
                    <v-card-title class="text-h6">Pick background color</v-card-title>
                    <v-card-text class="pa-0">
                      <div class="px-4 pt-2">
                        <v-color-picker
                          v-model="adminHeaderDraftColor"
                          width="100%"
                          class="w-100"
                          mode="hexa"
                          :modes="['hexa']"                        
                          hide-inputs
                        />
                      </div>
                    </v-card-text>
                    <v-card-actions class="justify-end px-6 pb-4 pt-5">
                      <v-btn variant="text" @click="cancelAdminHeaderColorDialog">Cancel</v-btn>
                      <v-btn color="primary" variant="flat" @click="applyAdminHeaderColorDialog">Apply</v-btn>
                    </v-card-actions>
                  </v-card>
                </v-dialog>
              </v-col>
            </v-row>
            </div>
          </v-card>

          <!-- Languages -->
          <v-card v-show="activeSection === 'languages'" elevation="1" rounded="lg" class="bg-surface">
            <div class="pa-4 site-config-card-inner">
              <div class="site-config-card__header d-flex align-center justify-space-between flex-wrap gap-3">
                <h2 class="site-config-card__title">
                  {{ currentTitle }}
                </h2>
                <v-btn
                  v-if="saveVisible"
                  color="primary"
                  :loading="saving"
                  prepend-icon="mdi-content-save"
                  @click="saveCurrentSection"
                >
                  {{ tr('update') }}<span v-if="sectionDirty" class="ml-1" :title="tr('unsaved_changes')">*</span>
                </v-btn>
              </div>
              <div class="site-config-languages-fields">
              <v-row>
              <v-col cols="12" md="8">
                <label class="site-config-field__label">{{ tr('default_language') }}</label>
                <v-select
                  v-model="settings.language"
                  class="site-config-default-lang-select"
                  :items="defaultLanguageItems"
                  item-title="title"
                  item-value="value"
                  variant="outlined"
                  density="comfortable"
                  hide-details
                />
                <div class="site-config-field__hint">{{ tr('default_language_note') }}</div>
              </v-col>
            </v-row>
            <p class="text-body-2 text-medium-emphasis mb-0">
              {{ tr('enabled_languages') }}
            </p>
            <p class="text-caption text-medium-emphasis mb-0">
              {{ tr('enabled_languages_note') }}
            </p>
            <v-table class="border rounded site-config-enabled-lang-table">
              <thead>
                <tr>
                  <th class="text-center" style="width:56px">{{ tr('enabled') }}</th>
                  <th>{{ tr('folder') }}</th>
                  <th class="site-config-iso-col">{{ tr('iso_language') }}</th>
                  <th>{{ tr('display_name') }}</th>
                  <th>{{ tr('direction') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="row in langRows" :key="row.folder">
                  <td class="text-center">
                    <v-checkbox v-model="row.enabled" density="compact" hide-details />
                  </td>
                  <td><code>{{ row.folder }}</code></td>
                  <td class="site-config-iso-col">
                    <v-select
                      v-model="row.code"
                      class="site-config-iso-lang-select"
                      :items="isoSelectItems"
                      item-title="title"
                      item-value="value"
                      clearable
                      density="compact"
                      variant="outlined"
                      hide-details
                      @update:model-value="() => onIsoChange(row)"
                    />
                  </td>
                  <td>{{ row.display }}</td>
                  <td>{{ row.direction }}</td>
                </tr>
              </tbody>
            </v-table>
              </div>
            </div>
          </v-card>

          <!-- HTML editor -->
          <v-card v-show="activeSection === 'html_editor'" elevation="1" rounded="lg" class="bg-surface">
            <div class="pa-4 site-config-card-inner">
              <div class="site-config-card__header d-flex align-center justify-space-between flex-wrap gap-3">
                <h2 class="site-config-card__title">
                  {{ currentTitle }}
                </h2>
                <v-btn
                  v-if="saveVisible"
                  color="primary"
                  :loading="saving"
                  prepend-icon="mdi-content-save"
                  @click="saveCurrentSection"
                >
                  {{ tr('update') }}<span v-if="sectionDirty" class="ml-1" :title="tr('unsaved_changes')">*</span>
                </v-btn>
              </div>
            <label class="site-config-field__label">{{ tr('use_html_editor') }}</label>
            <div class="d-flex align-center ga-3 mt-1 flex-wrap">
              <v-switch
                v-model="settings.use_html_editor"
                true-value="yes"
                false-value="no"
                color="primary"
                density="comfortable"
                hide-details
                inset
              />
              <span class="text-body-2 text-medium-emphasis">{{ settings.use_html_editor === 'yes' ? tr('yes') : tr('no') }}</span>
            </div>
            </div>
          </v-card>

          <!-- Catalog -->
          <v-card v-show="activeSection === 'catalog'" elevation="1" rounded="lg" class="bg-surface">
            <div class="pa-4 site-config-card-inner">
              <div class="site-config-card__header d-flex align-center justify-space-between flex-wrap gap-3">
                <h2 class="site-config-card__title">
                  {{ currentTitle }}
                </h2>
                <v-btn
                  v-if="saveVisible"
                  color="primary"
                  :loading="saving"
                  prepend-icon="mdi-content-save"
                  @click="saveCurrentSection"
                >
                  {{ tr('update') }}<span v-if="sectionDirty" class="ml-1" :title="tr('unsaved_changes')">*</span>
                </v-btn>
              </div>
              <v-row dense>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('catalog_folder') }}</label>
                <div class="d-flex align-start ga-2">
                  <div class="flex-grow-1">
                    <v-text-field
                      v-model="settings.catalog_root"
                      variant="outlined"
                      density="comfortable"
                      hide-details
                    />
                    <div class="site-config-field__hint">{{ tr('instruction_catalog_root') }}</div>
                  </div>
                  <v-icon v-if="pathsOk.catalog_root" icon="mdi-check-circle" class="site-config-path-ok mt-2" />
                  <v-icon v-else icon="mdi-close-circle" class="site-config-path-bad mt-2" />
                </div>
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('ddi_import_folder') }}</label>
                <div class="d-flex align-start ga-2">
                  <div class="flex-grow-1">
                    <v-text-field
                      v-model="settings.ddi_import_folder"
                      variant="outlined"
                      density="comfortable"
                      hide-details
                    />
                    <div class="site-config-field__hint">{{ tr('instruction_ddi_import_folder') }}</div>
                  </div>
                  <v-icon v-if="pathsOk.ddi_import_folder" icon="mdi-check-circle" class="site-config-path-ok mt-2" />
                  <v-icon v-else icon="mdi-close-circle" class="site-config-path-bad mt-2" />
                </div>
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('data_catalog_page_size') }}</label>
                <div class="site-config-field--fixed-width">
                  <v-text-field
                    v-model="settings.catalog_records_per_page"
                    type="number"
                    min="1"
                    variant="outlined"
                    density="comfortable"
                    hide-details
                  />
                </div>
                <div class="site-config-field__hint">{{ tr('instruction_catalog_records_per_page') }}</div>
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('catalog_pager_numbers') }}</label>
                <div class="site-config-field--fixed-width">
                  <v-text-field
                    v-model="settings.catalog_pager_numbers"
                    type="number"
                    min="1"
                    max="15"
                    placeholder="5"
                    variant="outlined"
                    density="comfortable"
                    hide-details
                  />
                </div>
                <div class="site-config-field__hint">{{ tr('instruction_catalog_pager_numbers') }}</div>
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('catalog_variable_view') }}</label>
                <div class="d-flex align-center ga-3 mt-1 flex-wrap">
                  <v-switch
                    v-model="settings.catalog_variable_view"
                    true-value="yes"
                    false-value="no"
                    color="primary"
                    density="comfortable"
                    hide-details
                    inset
                  />
                  <span class="text-body-2 text-medium-emphasis">{{ settings.catalog_variable_view === 'yes' ? tr('yes') : tr('no') }}</span>
                </div>
                <div class="site-config-field__hint">{{ tr('catalog_variable_view_note') }}</div>
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('catalog_show_abstract') }}</label>
                <div class="d-flex align-center ga-3 mt-1 flex-wrap">
                  <v-switch
                    v-model="settings.catalog_show_abstract"
                    true-value="yes"
                    false-value="no"
                    color="primary"
                    density="comfortable"
                    hide-details
                    inset
                  />
                  <span class="text-body-2 text-medium-emphasis">{{ settings.catalog_show_abstract === 'yes' ? tr('yes') : tr('no') }}</span>
                </div>
                <div class="site-config-field__hint">{{ tr('catalog_show_abstract_note') }}</div>
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('catalog_public_search_ui') }}</label>
                <v-radio-group v-model="settings.catalog_public_search_ui" class="mt-1" hide-details>
                  <v-radio value="classic" :label="tr('catalog_public_search_ui_classic')" />
                  <v-radio value="vue" :label="tr('catalog_public_search_ui_vue')" />
                </v-radio-group>
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('data_types_nav_bar') }}</label>
                <div class="d-flex align-center ga-3 mt-1 flex-wrap">
                  <v-switch
                    v-model="settings.data_types_nav_bar"
                    true-value="yes"
                    false-value="no"
                    color="primary"
                    density="comfortable"
                    hide-details
                    inset
                  />
                  <span class="text-body-2 text-medium-emphasis">{{ settings.data_types_nav_bar === 'yes' ? tr('yes') : tr('no') }}</span>
                </div>
                <div class="site-config-field__hint">{{ tr('data_types_nav_bar_note') }}</div>
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('guests_hide_microdata_tab') }}</label>
                <div class="d-flex align-center ga-3 mt-1 flex-wrap">
                  <v-switch
                    v-model="settings.guests_hide_microdata_tab"
                    true-value="yes"
                    false-value="no"
                    color="primary"
                    density="comfortable"
                    hide-details
                    inset
                  />
                  <span class="text-body-2 text-medium-emphasis">{{ settings.guests_hide_microdata_tab === 'yes' ? tr('yes') : tr('no') }}</span>
                </div>
                <div class="site-config-field__hint">{{ tr('guests_hide_microdata_tab_note') }}</div>
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('data_classifications_enabled') }}</label>
                <div class="d-flex align-center ga-3 mt-1 flex-wrap">
                  <v-switch
                    v-model="settings.data_classifications_enabled"
                    true-value="yes"
                    false-value="no"
                    color="primary"
                    density="comfortable"
                    hide-details
                    inset
                  />
                  <span class="text-body-2 text-medium-emphasis">{{ settings.data_classifications_enabled === 'yes' ? tr('yes') : tr('no') }}</span>
                </div>
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('catalog_default_sort_by') }}</label>
                <div class="site-config-field--fixed-width">
                  <v-select
                    v-model="settings.catalog_default_sort_by"
                    :items="ui.catalog_sort_by_options || []"
                    item-title="label"
                    item-value="value"
                    variant="outlined"
                    density="comfortable"
                    hide-details
                  />
                </div>
                <div class="site-config-field__hint">{{ tr('catalog_default_sort_by_note') }}</div>
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('catalog_default_sort_order') }}</label>
                <div class="site-config-field--fixed-width">
                  <v-select
                    v-model="settings.catalog_default_sort_order"
                    :items="ui.catalog_sort_order_options || []"
                    item-title="label"
                    item-value="value"
                    variant="outlined"
                    density="comfortable"
                    hide-details
                  />
                </div>
              </v-col>
            </v-row>
            </div>
          </v-card>

          <!-- Catalog data types tab order (Catalog page settings, separate save) -->
          <v-card
            v-show="activeSection === 'catalog'"
            elevation="1"
            rounded="lg"
            class="bg-surface site-config-dataset-types-card"
          >
            <div class="pa-4 site-config-card-inner">
              <div class="site-config-card__header d-flex align-center justify-space-between flex-wrap gap-3">
                <h2 class="site-config-card__title">
                  {{ tr('dataset_type_tabs_order') }}
                </h2>
                <v-btn
                  color="primary"
                  :loading="datasetTypesSaving"
                  :disabled="!datasetTypes.length"
                  prepend-icon="mdi-content-save"
                  @click="saveDatasetTypesSection"
                >
                  {{ tr('update') }}<span v-if="datasetTypesDirty" class="ml-1" :title="tr('unsaved_changes')">*</span>
                </v-btn>
              </div>
              <div class="site-config-field__hint mb-3">{{ tr('dataset_type_tabs_order_note') }}</div>
              <div
                v-if="datasetTypes.length"
                :ref="registerDatasetTypesList"
                class="site-config-dataset-types-list"
              >
                <div
                  v-for="item in datasetTypes"
                  :key="item.code"
                  class="site-config-dataset-types-item d-flex align-center px-3 py-2"
                >
                  <span class="drag-handle mr-2 text-medium-emphasis flex-shrink-0" aria-hidden="true">
                    <v-icon size="20">mdi-drag-vertical</v-icon>
                  </span>
                  <span class="flex-grow-1 text-body-2">
                    {{ item.title || item.code }}
                    <span class="text-caption text-medium-emphasis ml-1">[{{ item.code }}]</span>
                  </span>
                </div>
              </div>
              <p v-else class="text-body-2 text-medium-emphasis mb-0">
                {{ tr('dataset_type_tabs_order_empty') }}
              </p>
            </div>
          </v-card>

          <!-- Display templates -->
          <v-card v-show="activeSection === 'display_templates'" elevation="1" rounded="lg" class="bg-surface">
            <div class="pa-4 site-config-card-inner">
              <div class="site-config-card__header d-flex align-center justify-space-between flex-wrap gap-3">
                <h2 class="site-config-card__title">
                  {{ currentTitle }}
                </h2>
                <div class="d-flex align-center ga-2 flex-wrap">
                  <v-btn
                    variant="outlined"
                    prepend-icon="mdi-open-in-new"
                    :href="displayManagerUrl"
                  >
                    {{ tr('open_display_manager') }}
                  </v-btn>
                  <v-btn
                    v-if="saveVisible"
                    color="primary"
                    :loading="saving"
                    prepend-icon="mdi-content-save"
                    @click="saveCurrentSection"
                  >
                    {{ tr('update') }}<span v-if="sectionDirty" class="ml-1" :title="tr('unsaved_changes')">*</span>
                  </v-btn>
                </div>
              </div>
              <v-row dense>
                <v-col cols="12">
                  <label class="site-config-field__label">{{ tr('legacy_study_templates') }}</label>
                  <div class="site-config-field__hint mb-3">{{ tr('legacy_study_templates_note') }}</div>
                  <div
                    v-for="row in catalogStudyTypes"
                    :key="row.value"
                    class="d-flex align-center ga-3 mt-1 flex-wrap"
                  >
                    <span class="text-body-2" style="min-width: 14rem;">{{ row.title }}</span>
                    <v-switch
                      v-model="useDisplayByType[row.value]"
                      color="primary"
                      density="comfortable"
                      hide-details
                      inset
                    />
                    <span class="text-body-2 text-medium-emphasis">
                      {{ useDisplayByType[row.value] ? tr('legacy_study_templates_json') : tr('legacy_study_templates_php') }}
                    </span>
                  </div>
                </v-col>
              </v-row>
            </div>
          </v-card>

          <!-- Data deposit -->
          <v-card v-show="activeSection === 'datadeposit'" elevation="1" rounded="lg" class="bg-surface">
            <div class="pa-4 site-config-card-inner">
              <div class="site-config-card__header d-flex align-center justify-space-between flex-wrap gap-3">
                <h2 class="site-config-card__title">
                  {{ currentTitle }}
                </h2>
                <v-btn
                  v-if="saveVisible"
                  color="primary"
                  :loading="saving"
                  prepend-icon="mdi-content-save"
                  @click="saveCurrentSection"
                >
                  {{ tr('update') }}<span v-if="sectionDirty" class="ml-1" :title="tr('unsaved_changes')">*</span>
                </v-btn>
              </div>
              <v-row dense>
                <v-col cols="12">
                  <label class="site-config-field__label">{{ tr('datadeposit_status') }}</label>
                  <div class="mt-2">
                    <v-chip
                      :color="depositEnabled ? 'success' : 'warning'"
                      variant="tonal"
                      size="small"
                    >
                      {{ depositEnabled ? tr('datadeposit_status_enabled') : tr('datadeposit_status_disabled') }}
                    </v-chip>
                  </div>
                  <div class="site-config-field__hint mt-2">{{ tr('datadeposit_status_note') }}</div>
                </v-col>
                <v-col cols="12">
                  <label class="site-config-field__label">{{ tr('deposit_max_upload_size') }}</label>
                  <div class="site-config-field--fixed-width">
                    <v-text-field
                      v-model="settings.deposit_max_upload_size"
                      variant="outlined"
                      density="comfortable"
                      type="number"
                      min="1"
                      max="16384"
                      hide-details="auto"
                    />
                  </div>
                  <div class="site-config-field__hint">{{ tr('deposit_max_upload_size_note') }}</div>
                </v-col>
                <v-col cols="12">
                  <label class="site-config-field__label">{{ tr('datadeposit_allowed_types') }}</label>
                  <div class="text-body-2 mt-2" style="word-break: break-word;">
                    {{ depositAllowedTypesLabel }}
                  </div>
                  <div class="site-config-field__hint mt-2">{{ tr('datadeposit_allowed_types_note') }}</div>
                </v-col>
              </v-row>
            </div>
          </v-card>

          <!-- Data tables -->
          <v-card v-show="activeSection === 'data_tables'" elevation="1" rounded="lg" class="bg-surface">
            <div class="pa-4 site-config-card-inner">
              <div class="site-config-card__header d-flex align-center justify-space-between flex-wrap gap-3">
                <h2 class="site-config-card__title">
                  {{ currentTitle }}
                </h2>
                <v-btn
                  v-if="saveVisible"
                  color="primary"
                  :loading="saving"
                  prepend-icon="mdi-content-save"
                  @click="saveCurrentSection"
                >
                  {{ tr('update') }}<span v-if="sectionDirty" class="ml-1" :title="tr('unsaved_changes')">*</span>
                </v-btn>
              </div>
              <p class="text-body-2 text-medium-emphasis mb-4">{{ tr('data_tables_settings_note') }}</p>
              <v-row dense>
                <v-col cols="12">
                  <label class="site-config-field__label">{{ tr('tables_api_cache_enabled') }}</label>
                  <div class="d-flex align-center ga-3 mt-1 flex-wrap">
                    <v-switch
                      v-model="settings.tables_api_cache_enabled"
                      true-value="yes"
                      false-value="no"
                      color="primary"
                      density="comfortable"
                      hide-details
                      inset
                    />
                    <span class="text-body-2 text-medium-emphasis">{{ settings.tables_api_cache_enabled === 'yes' ? tr('yes') : tr('no') }}</span>
                  </div>
                  <div class="site-config-field__hint">{{ tr('tables_api_cache_enabled_note') }}</div>
                </v-col>
                <v-col cols="12">
                  <label class="site-config-field__label">{{ tr('tables_api_cache_min_limit') }}</label>
                  <div class="site-config-field--fixed-width">
                    <v-text-field
                      v-model="settings.tables_api_cache_min_limit"
                      variant="outlined"
                      density="comfortable"
                      type="number"
                      min="1"
                      max="10000"
                      hide-details="auto"
                    />
                  </div>
                  <div class="site-config-field__hint">{{ tr('tables_api_cache_min_limit_note') }}</div>
                </v-col>
                <v-col cols="12">
                  <label class="site-config-field__label">{{ tr('tables_api_cache_max_entries') }}</label>
                  <div class="site-config-field--fixed-width">
                    <v-text-field
                      v-model="settings.tables_api_cache_max_entries"
                      variant="outlined"
                      density="comfortable"
                      type="number"
                      min="100"
                      max="100000"
                      hide-details="auto"
                    />
                  </div>
                  <div class="site-config-field__hint">{{ tr('tables_api_cache_max_entries_note') }}</div>
                </v-col>
              </v-row>
            </div>
          </v-card>

          <!-- Search -->
          <v-card v-show="activeSection === 'search'" elevation="1" rounded="lg" class="bg-surface">
            <div class="pa-4 site-config-card-inner">
              <div class="site-config-card__header d-flex align-center justify-space-between flex-wrap gap-3">
                <h2 class="site-config-card__title">
                  {{ currentTitle }}
                </h2>
                <v-btn
                  v-if="saveVisible"
                  color="primary"
                  :loading="saving"
                  prepend-icon="mdi-content-save"
                  @click="saveCurrentSection"
                >
                  {{ tr('update') }}<span v-if="sectionDirty" class="ml-1" :title="tr('unsaved_changes')">*</span>
                </v-btn>
              </div>

              <div class="d-flex align-center flex-wrap ga-2">
                <label class="site-config-field__label mb-0">{{ tr('search_engine_active_now') }}</label>
                <v-chip color="primary" size="small">{{ tr(`search_engine_${savedEngine}`) }}</v-chip>
                <label class="site-config-field__label mb-0 ml-4">{{ tr('search_index_engine_active_now') }}</label>
                <v-chip size="small" variant="tonal">{{ indexEngineLabel(savedIndexEngine) }}</v-chip>
              </div>

              <!-- Each header radio has its own group on the shared engineChoice: one group around every panel would also
                   capture the switches inside the panels (a v-switch joins the nearest selection group). -->
              <v-expansion-panels v-model="openEnginePanel" variant="accordion" class="mt-4">
                <v-expansion-panel v-for="group in ENGINE_GROUPS" :key="group" :value="group">
                  <v-expansion-panel-title>
                    <div class="d-flex align-center flex-wrap ga-2 w-100 pr-2">
                      <v-radio-group v-model="engineChoice" hide-details density="compact" class="flex-grow-0">
                        <v-radio :value="group" density="compact" hide-details @click.stop="openEnginePanel = group">
                          <template #label>
                            <span class="text-subtitle-1 font-weight-medium">{{ groupTitle(group) }}</span>
                          </template>
                        </v-radio>
                      </v-radio-group>
                      <v-chip v-if="group === 'nada_ai' && !nadaAiUrlEntered" size="x-small" variant="tonal" color="warning">
                        {{ tr('nada_ai_status_not_configured') }}
                      </v-chip>
                    </div>
                  </v-expansion-panel-title>
                  <v-expansion-panel-text>
                    <div class="site-config-field__hint">{{ groupNote(group) }}</div>

                    <template v-if="group === 'nada_ai'">
                      <section class="site-config-subsection">
                        <h3 class="site-config-subsection__title">{{ tr('nada_ai_connection') }}</h3>
                        <v-row>
                          <v-col cols="12">
                            <label class="site-config-field__label">{{ tr('nada_ai_url') }}</label>
                            <v-text-field
                              v-model="settings.nada_ai_url"
                              variant="outlined"
                              density="comfortable"
                              placeholder="https://ai.example.org"
                              :error-messages="nadaAiInUse && !nadaAiUrlEntered ? [tr('nada_ai_url_required')] : []"
                              :hide-details="!(nadaAiInUse && !nadaAiUrlEntered)"
                            />
                            <div class="site-config-field__hint">{{ tr('nada_ai_url_note') }}</div>
                          </v-col>
                          <v-col cols="12">
                            <label class="site-config-field__label">{{ tr('nada_ai_api_key') }}</label>
                            <v-text-field
                              v-model="settings.nada_ai_api_key"
                              variant="outlined"
                              density="comfortable"
                              type="password"
                              autocomplete="new-password"
                              :placeholder="secretsSet.nada_ai_api_key ? tr('secret_saved_placeholder') : ''"
                              hide-details
                            />
                            <div class="site-config-field__hint">{{ tr('nada_ai_api_key_note') }}</div>
                            <div v-if="secretsSet.nada_ai_api_key" class="d-flex align-center flex-wrap ga-2 mt-1">
                              <v-icon icon="mdi-check-circle" size="small" color="success" />
                              <span class="site-config-field__hint mt-0">{{ tr('secret_saved_hint') }}</span>
                              <v-btn size="small" variant="text" color="error" @click="askClearSecret('nada_ai_api_key')">
                                {{ tr('secret_clear') }}
                              </v-btn>
                            </div>
                          </v-col>
                        </v-row>
                      </section>

                      <section class="site-config-subsection">
                        <h3 class="site-config-subsection__title">{{ tr('nada_ai_behaviour') }}</h3>
                        <v-row>
                          <v-col cols="12">
                            <label class="site-config-field__label">{{ tr('nada_ai_on_outage') }}</label>
                            <v-radio-group v-model="settings.nada_ai_on_outage" density="comfortable" hide-details>
                              <v-radio value="database" :label="tr('nada_ai_on_outage_database')" />
                              <v-radio value="error" :label="tr('nada_ai_on_outage_error')" />
                            </v-radio-group>
                            <div class="site-config-field__hint">{{ tr('nada_ai_on_outage_note') }}</div>
                          </v-col>
                          <v-col cols="12">
                            <label class="site-config-field__label">{{ tr('nada_ai_multilingual') }}</label>
                            <div class="d-flex align-center ga-3 flex-wrap">
                              <v-switch
                                v-model="settings.nada_ai_multilingual"
                                true-value="yes"
                                false-value="no"
                                color="primary"
                                density="comfortable"
                                hide-details
                                inset
                              />
                              <span class="text-body-2 text-medium-emphasis">{{ settings.nada_ai_multilingual === 'yes' ? tr('yes') : tr('no') }}</span>
                            </div>
                            <div class="site-config-field__hint">{{ tr('nada_ai_multilingual_note') }}</div>
                          </v-col>
                        </v-row>
                      </section>

                      <section class="site-config-subsection">
                        <h3 class="site-config-subsection__title">{{ tr('nada_ai_advanced') }}</h3>
                        <v-row>
                          <v-col cols="12">
                            <label class="site-config-field__label">{{ tr('nada_ai_debug') }}</label>
                            <div class="d-flex align-center ga-3 flex-wrap">
                              <v-switch
                                v-model="settings.nada_ai_debug"
                                true-value="true"
                                false-value="false"
                                color="primary"
                                density="comfortable"
                                hide-details
                                inset
                              />
                              <span class="text-body-2 text-medium-emphasis">{{ settings.nada_ai_debug === 'true' ? tr('yes') : tr('no') }}</span>
                            </div>
                            <div class="site-config-field__hint">{{ tr('nada_ai_debug_note') }}</div>
                          </v-col>
                        </v-row>
                      </section>
                    </template>
                  </v-expansion-panel-text>
                </v-expansion-panel>
              </v-expansion-panels>

              <div class="site-config-subsection">
                <label class="site-config-field__label">{{ tr('search_index_engine') }}</label>
                <v-select
                  v-model="indexEngineChoice"
                  :items="indexEngineItems"
                  density="compact"
                  variant="outlined"
                  hide-details
                  style="max-width: 320px"
                />
                <div class="site-config-field__hint">{{ tr('search_index_engine_note') }}</div>
              </div>

              <v-dialog v-model="clearSecretDialog" max-width="440">
                <v-card>
                  <v-card-title class="text-h6">{{ tr('secret_clear_title') }}</v-card-title>
                  <v-card-text>
                    <strong>{{ tr(clearSecretKey) }}</strong>
                    <div class="mt-2">{{ tr('secret_clear_text') }}</div>
                  </v-card-text>
                  <v-card-actions class="justify-end px-6 pb-4">
                    <v-btn variant="text" @click="clearSecretDialog = false">{{ tr('cancel') }}</v-btn>
                    <v-btn color="error" variant="flat" :loading="clearingSecret" @click="confirmClearSecret">
                      {{ tr('secret_clear') }}
                    </v-btn>
                  </v-card-actions>
                </v-card>
              </v-dialog>
            </div>
          </v-card>

          <!-- Site notice -->
          <v-card v-show="activeSection === 'site_notice'" elevation="1" rounded="lg" class="bg-surface">
            <div class="pa-4 site-config-card-inner">
              <div class="site-config-card__header d-flex align-center justify-space-between flex-wrap gap-3">
                <h2 class="site-config-card__title">
                  {{ currentTitle }}
                </h2>
                <v-btn
                  v-if="saveVisible"
                  color="primary"
                  :loading="saving"
                  prepend-icon="mdi-content-save"
                  @click="saveCurrentSection"
                >
                  {{ tr('update') }}
                </v-btn>
              </div>
            <section class="site-notice-panel">
              <div class="site-notice-panel__header">
                <v-icon icon="mdi-page-layout-header" color="primary" />
                <div class="flex-grow-1">
                  <h3 class="site-notice-panel__title">{{ tr('Site header notice bar') }}</h3>
                  <p class="site-notice-panel__description">{{ tr('An amber bar at the top of every public page.') }}</p>
                </div>
              </div>
            <label class="site-config-field__label">{{ tr('Status') }}</label>
            <div class="d-flex align-center ga-3 mt-1 flex-wrap">
              <v-switch
                v-model="settings.site_notice_bar_enabled"
                true-value="yes"
                false-value="no"
                color="primary"
                density="comfortable"
                hide-details
                inset
              />
              <span class="text-body-2 text-medium-emphasis">{{ settings.site_notice_bar_enabled === 'yes' ? tr('Enabled') : tr('Disabled') }}</span>
            </div>
            <v-row dense class="mt-4">
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('Text') }}</label>
                <v-text-field v-model="settings.site_notice_bar_text" bg-color="surface" variant="outlined" density="comfortable" maxlength="255" hide-details />
                <div class="site-config-field__hint">{{ tr('Plain text. The bar is only shown if text is entered.') }}</div>
              </v-col>
            </v-row>
            </section>
            <section class="site-notice-panel">
              <div class="site-notice-panel__header">
                <v-icon icon="mdi-message-alert-outline" color="primary" />
                <div class="flex-grow-1">
                  <h3 class="site-notice-panel__title">{{ tr('Site notice dialog') }}</h3>
                  <p class="site-notice-panel__description">{{ tr('A pop-up that opens over public pages until the visitor closes it. It is not shown on admin pages or embedded charts and tables.') }}</p>
                </div>
              </div>
            <label class="site-config-field__label">{{ tr('Status') }}</label>
            <div class="d-flex align-center ga-3 mt-1 flex-wrap">
              <v-switch
                v-model="settings.site_notice_enabled"
                true-value="yes"
                false-value="no"
                color="primary"
                density="comfortable"
                hide-details
                inset
              />
              <span class="text-body-2 text-medium-emphasis">{{ settings.site_notice_enabled === 'yes' ? tr('Enabled') : tr('Disabled') }}</span>
            </div>
            <v-row dense class="mt-4">
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('Title') }}</label>
                <v-text-field v-model="settings.site_notice_title" bg-color="surface" variant="outlined" density="comfortable" maxlength="255" hide-details />
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('Message') }}</label>
                <v-textarea v-model="settings.site_notice_message" bg-color="surface" variant="outlined" density="comfortable" rows="5" maxlength="4000" hide-details />
                <div class="site-config-field__hint">{{ tr('Plain text. Line breaks are kept. The notice is only shown if a message is entered.') }}</div>
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('Remember dismissal for (minutes)') }}</label>
                <div class="site-config-field--fixed-width">
                  <v-text-field v-model="settings.site_notice_remember_minutes" bg-color="surface" variant="outlined" density="comfortable" type="number" min="0" hide-details />
                </div>
                <div class="site-config-field__hint">{{ tr('Use 0 to show the notice on every page load. Changing the title or message shows it again to everyone.') }}</div>
              </v-col>
            </v-row>
            </section>
            </div>
          </v-card>

          <!-- Login -->
          <v-card v-show="activeSection === 'login'" elevation="1" rounded="lg" class="bg-surface">
            <div class="pa-4 site-config-card-inner">
              <div class="site-config-card__header d-flex align-center justify-space-between flex-wrap gap-3">
                <h2 class="site-config-card__title">
                  {{ currentTitle }}
                </h2>
                <v-btn
                  v-if="saveVisible"
                  color="primary"
                  :loading="saving"
                  prepend-icon="mdi-content-save"
                  @click="saveCurrentSection"
                >
                  {{ tr('update') }}<span v-if="sectionDirty" class="ml-1" :title="tr('unsaved_changes')">*</span>
                </v-btn>
              </div>
            <label class="site-config-field__label">{{ tr('password_protect_website') }}</label>
            <v-radio-group v-model="settings.site_password_protect" class="mt-1">
              <v-radio value="yes" :label="tr('require_all_users_to_login')" />
              <v-radio value="no" :label="tr('login_not_required')" />
            </v-radio-group>
            <label class="site-config-field__label mt-4">{{ tr('site_user_register') }}</label>
            <v-radio-group v-model="settings.site_user_register" class="mt-1">
              <v-radio value="yes" :label="tr('site_user_register_enable')" />
              <v-radio value="no" :label="tr('site_user_register_disable')" />
            </v-radio-group>
            <v-row dense class="mt-4">
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('login_timeout_in_min') }}</label>
                <div class="site-config-field--fixed-width">
                  <v-text-field v-model="settings.login_timeout" variant="outlined" density="comfortable" type="number" hide-details />
                </div>
              </v-col>
              <v-col cols="12">
                <label class="site-config-field__label">{{ tr('min_password_length') }}</label>
                <div class="site-config-field--fixed-width">
                  <v-text-field v-model="settings.min_password_length" variant="outlined" density="comfortable" type="number" hide-details />
                </div>
              </v-col>
            </v-row>
            </div>
          </v-card>

          <!-- Analytics -->
          <v-card v-show="activeSection === 'analytics'" elevation="1" rounded="lg" class="bg-surface">
            <div class="pa-4 site-config-card-inner">
              <div class="site-config-card__header d-flex align-center justify-space-between flex-wrap gap-3">
                <h2 class="site-config-card__title">
                  {{ currentTitle }}
                </h2>
                <v-btn
                  v-if="saveVisible"
                  color="primary"
                  :loading="saving"
                  prepend-icon="mdi-content-save"
                  @click="saveCurrentSection"
                >
                  {{ tr('update') }}<span v-if="sectionDirty" class="ml-1" :title="tr('unsaved_changes')">*</span>
                </v-btn>
              </div>
            <label class="site-config-field__label">Google Analytics UA code</label>
            <div class="site-config-field--fixed-width">
              <v-text-field
                v-model="settings.google_ua_code"
                variant="outlined"
                density="comfortable"
                placeholder="UA-XXXXXXXX-X"
                hide-details
              />
            </div>
            <div class="site-config-field__hint">Legacy Universal Analytics property ID</div>
            </div>
          </v-card>

          <!-- Mail -->
          <v-card v-show="activeSection === 'mail'" elevation="1" rounded="lg" class="bg-surface">
            <div class="pa-4 site-config-card-inner">
              <div class="site-config-card__header d-flex align-center justify-space-between flex-wrap gap-3 mb-4">
                <h2 class="site-config-card__title">
                  {{ currentTitle }}
                </h2>
              </div>

            <div class="text-h6 font-weight-bold" style="margin-bottom: 28px;">{{ tr('test_email_configurations') }}</div>
            <v-progress-linear v-if="testEmailLoading" indeterminate color="primary" class="my-4" />

            <form v-show="!testEmailLoading" class="mt-3" @submit.prevent="submitTestEmail">
              <v-row dense>
                <v-col cols="12">
                  <label class="site-config-field__label d-block mb-2">{{ tr('smtp_host') }}</label>
                  <v-text-field
                    v-model="testEmailForm.smtp_host"
                    variant="outlined"
                    density="comfortable"
                    hide-details="auto"
                    autocomplete="off"
                  />
                </v-col>
                <v-col cols="12" sm="4">
                  <label class="site-config-field__label">{{ tr('smtp_port') }}</label>
                  <v-text-field
                    v-model="testEmailForm.smtp_port"
                    type="number"
                    variant="outlined"
                    density="comfortable"
                    hide-details="auto"
                    autocomplete="off"
                  />
                </v-col>
                <v-col cols="12">
                  <label class="site-config-field__label">{{ tr('test_email_use_smtp_authentication') }}</label>
                  <div class="mt-2">
                    <v-switch v-model="testEmailForm.smtp_auth" color="primary" density="comfortable" hide-details inset />
                  </div>
                </v-col>
                <v-col cols="12">
                  <label class="site-config-field__label">{{ tr('test_email_secure_connection') }}</label>
                  <v-radio-group v-model="testEmailForm.smtp_crypto" inline density="compact" class="mt-2">
                    <v-radio value="" :label="tr('smtp_crypto_none')" />
                    <v-radio value="tls" label="TLS" />
                    <v-radio value="ssl" label="SSL" />
                  </v-radio-group>
                </v-col>
                <v-col cols="12">
                  <label class="site-config-field__label">{{ tr('test_email_library') }}</label>
                  <v-select
                    v-model="testEmailForm.useragent"
                    :items="testEmailUseragents"
                    item-title="title"
                    item-value="value"
                    variant="outlined"
                    density="comfortable"
                    hide-details="auto"
                    class="mt-1"
                  />
                  <div class="site-config-field__hint">{{ tr('test_email_library_note') }}</div>
                </v-col>
                <v-col cols="12">
                  <label class="site-config-field__label">{{ tr('smtp_user') }}</label>
                  <v-text-field
                    v-model="testEmailForm.smtp_user"
                    type="email"
                    variant="outlined"
                    density="comfortable"
                    hide-details="auto"
                    autocomplete="username"
                  />
                </v-col>
                <v-col cols="12">
                  <label class="site-config-field__label">{{ tr('smtp_password') }}</label>
                  <v-text-field
                    v-model="testEmailForm.smtp_pass"
                    type="password"
                    variant="outlined"
                    density="comfortable"
                    hide-details="auto"
                    autocomplete="new-password"
                  />
                  <div class="site-config-field__hint">{{ tr('test_email_password_hint') }}</div>
                </v-col>
                <v-col cols="12">
                  <label class="site-config-field__label">{{ tr('test_email_from') }}</label>
                  <v-text-field v-model="testEmailForm.mail_from" type="email" variant="outlined" density="comfortable" hide-details="auto" />
                  <div class="site-config-field__hint">{{ tr('test_email_from_hint') }}</div>
                </v-col>
                <v-col cols="12">
                  <label class="site-config-field__label">{{ tr('test_email_to') }}</label>
                  <v-text-field
                    v-model="testEmailForm.mail_to"
                    type="email"
                    variant="outlined"
                    density="comfortable"
                    hide-details="auto"
                    :placeholder="tr('test_email_to_placeholder')"
                    autocomplete="off"
                  />
                </v-col>
                <v-col cols="12" class="mt-2">
                  <v-btn type="submit" color="primary" :loading="testEmailSending" prepend-icon="mdi-send">
                    {{ tr('test_email_send') }}
                  </v-btn>
                </v-col>
              </v-row>
            </form>

            <div v-if="testEmailFullResponse" class="mt-8">
              <div class="text-subtitle-2 font-weight-medium mb-2 mt-5 pt-5">Response</div>
              <v-textarea
                v-model="testEmailFullResponse"
                readonly
                variant="outlined"
                rows="12"
                hide-details
                class="test-email-response"
              />
            </div>
            </div>
          </v-card>

          </div>
        </div>
      </v-container>
    </v-main>
  </v-app>
</template>
