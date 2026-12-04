<template>
  <div class="tables-tab-panel pa-4">
    <div class="tables-tab-toolbar mb-4">
      <span class="text-subtitle-1 font-weight-medium">Server cache</span>
      <v-chip
        v-if="info"
        size="small"
        class="ml-2"
        :color="info.enabled ? 'success' : 'grey'"
        variant="tonal"
      >
        {{ info.enabled ? 'Enabled' : 'Disabled' }}
      </v-chip>
      <v-btn
        variant="text"
        size="small"
        class="ml-1"
        prepend-icon="mdi-cog-outline"
        :href="settingsUrl"
      >
        Settings
      </v-btn>
      <v-spacer />
      <v-btn
        size="small"
        variant="outlined"
        prepend-icon="mdi-refresh"
        class="mr-2"
        :loading="loading"
        @click="loadCacheInfo"
      >
        Refresh
      </v-btn>
      <v-btn
        color="primary"
        size="small"
        prepend-icon="mdi-cached"
        :loading="clearing"
        :disabled="loading"
        @click="clearCache"
      >
        Clear cache
      </v-btn>
    </div>

    <v-alert v-if="error" type="error" variant="tonal" density="compact" class="mb-4">{{ error }}</v-alert>

    <template v-if="info">
      <v-row dense class="mb-2">
        <v-col cols="12" sm="6">
          <v-card variant="outlined" class="pa-3">
            <div class="text-caption text-medium-emphasis">Cached files</div>
            <div class="text-h6">{{ totalFiles.toLocaleString() }}</div>
          </v-card>
        </v-col>
        <v-col cols="12" sm="6">
          <v-card variant="outlined" class="pa-3">
            <div class="text-caption text-medium-emphasis">Last cleared</div>
            <div class="text-h6">{{ info.last_cleared ? formatTime(info.last_cleared) : 'Never' }}</div>
          </v-card>
        </v-col>
      </v-row>

      <v-table density="compact">
        <thead>
          <tr>
            <th>Type</th>
            <th class="text-right">Files</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="row in rows" :key="row.key">
            <td>
              {{ row.label }}
              <div class="text-caption text-medium-emphasis">{{ row.hint }}</div>
            </td>
            <td class="text-right">{{ row.files.toLocaleString() }}</td>
          </tr>
        </tbody>
      </v-table>
    </template>

    <div v-else-if="loading" class="text-center py-6">
      <v-progress-circular indeterminate color="primary" />
    </div>
  </div>
</template>

<script setup>
import { ref, computed, inject, onMounted } from 'vue';
import { useTablesApi } from '../../composables/useTablesApi';
import { useAppConfig } from '@/shared/composables/useAppConfig';

const props = defineProps({
  dbId: { type: String, required: true },
  tableId: { type: String, required: true },
});

const setMessage = inject('setMessage', () => {});

const api = useTablesApi();
const { siteUrl } = useAppConfig();
// cache settings: Site configurations > Data tables
const settingsUrl = computed(() => `${(siteUrl.value || '').replace(/\/$/, '')}/admin/configurations#/data_tables`);
const info = ref(null);
const loading = ref(false);
const clearing = ref(false);
const error = ref('');

const TYPES = [
  { key: 'data', label: 'Data responses', hint: (i) => `Requests with limit of ${i.min_limit.toLocaleString()} or more` },
  { key: 'count', label: 'Filtered row counts', hint: () => 'Totals used for paging through filtered data' },
  { key: 'aggregate', label: 'Aggregate responses', hint: () => 'Grouped counts' },
  { key: 'aggcount', label: 'Aggregate group counts', hint: () => 'Totals used for paging through groups' },
];

const rows = computed(() => {
  if (!info.value) return [];
  const types = info.value.types || {};
  const out = TYPES.map((t) => ({
    key: t.key,
    label: t.label,
    hint: t.hint(info.value),
    files: types[t.key]?.files || 0,
  }));
  // any other entry type the server reports
  Object.keys(types)
    .filter((k) => !TYPES.some((t) => t.key === k))
    .forEach((k) => out.push({ key: k, label: k, hint: '', files: types[k].files }));
  out.push({
    key: 'exports',
    label: 'Export files',
    hint: 'Bulk JSON/CSV exports, reused for 5 hours',
    files: info.value.exports?.files || 0,
  });
  return out;
});

const totalFiles = computed(() => rows.value.reduce((n, r) => n + r.files, 0));

function formatTime(seconds) {
  return new Date(seconds * 1000).toLocaleString();
}

async function loadCacheInfo() {
  loading.value = true;
  error.value = '';
  try {
    info.value = await api.fetchTableCacheInfo(props.dbId, props.tableId);
  } catch (e) {
    error.value = 'Could not load cache info: ' + (e.response?.data?.message || e.message);
  } finally {
    loading.value = false;
  }
}

async function clearCache() {
  clearing.value = true;
  try {
    const data = await api.clearTableCache(props.dbId, props.tableId);
    const n = Number(data.files_deleted) || 0;
    setMessage(
      n > 0
        ? `Server cache cleared: ${n.toLocaleString()} file${n === 1 ? '' : 's'} removed.`
        : 'Server cache cleared: nothing was cached for this table.',
      'success'
    );
    await loadCacheInfo();
  } catch (e) {
    setMessage('Could not clear the cache: ' + (e.response?.data?.message || e.message), 'error');
  } finally {
    clearing.value = false;
  }
}

onMounted(() => loadCacheInfo());

defineExpose({ loadCacheInfo });
</script>
