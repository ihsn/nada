<template>
  <div class="notes-panel">
    <div class="d-flex flex-wrap align-center np-inline">
      <v-spacer />
      <v-btn
        v-if="notes.length"
        size="small"
        variant="text"
        color="error"
        prepend-icon="mdi-delete-outline"
        class="text-none"
        :loading="deleting"
        @click="removeAll"
      >
        Remove all notes
      </v-btn>
    </div>

    <v-progress-linear v-if="loading" indeterminate color="primary" class="np-gap" />
    <v-alert v-if="loadError" type="warning" density="compact" variant="tonal" class="np-gap">
      {{ loadError }}
    </v-alert>

    <template v-if="!loading && !loadError">
      <div v-if="!notes.length" class="text-body-2 text-medium-emphasis np-gap">
        This indicator has no data notes.
      </div>

      <template v-else>
        <div class="d-flex flex-wrap align-center np-filters np-gap">
          <v-chip
            v-for="l in levelChips"
            :key="l.value"
            size="small"
            :variant="levelFilter === l.value ? 'flat' : 'tonal'"
            :color="l.color"
            class="text-none"
            @click="levelFilter = levelFilter === l.value ? '' : l.value"
          >
            {{ l.title }} · {{ l.count }}
          </v-chip>
          <v-spacer />
          <v-text-field
            v-model="search"
            density="compact"
            variant="outlined"
            hide-details
            clearable
            prepend-inner-icon="mdi-magnify"
            placeholder="Search notes"
            class="np-search"
          />
        </div>

        <v-alert
          v-if="unusedCount"
          type="warning"
          density="compact"
          variant="tonal"
          class="np-gap"
        >
          {{ unusedCount === 1 ? '1 cell note is' : `${unusedCount} cell notes are` }} not used in the data: no
          footnote cell holds its note ID.
        </v-alert>

        <v-data-table
          :headers="headers"
          :items="filteredNotes"
          item-value="id"
          density="compact"
          class="elevation-0 np-table"
          :items-per-page="25"
        >
          <template #[`item.level`]="{ item }">
            <v-chip size="x-small" label :color="levelInfo(item.level).color" class="text-no-wrap">
              {{ levelInfo(item.level).title }}
            </v-chip>
          </template>
          <template #[`item.type_label`]="{ item }">
            <span class="text-no-wrap">
              <span v-if="isFlagged(item)" class="np-flag" aria-hidden="true">&#9670;</span>
              {{ isGeneral(item) ? 'General' : item.type_label }}
            </span>
          </template>
          <template #[`item.note`]="{ item }">
            <span class="np-note">{{ item.note }}</span>
          </template>
          <template #[`item.scope`]="{ item }">
            <template v-if="item.kind === 'data'">
              <span>Note ID <code>{{ item.note_idno }}</code></span>
              <div v-if="item.cells === 0" class="text-warning text-caption">Not used in the data</div>
              <div v-else-if="item.cells != null" class="text-medium-emphasis text-caption">
                {{ item.cells.toLocaleString() }} {{ item.cells === 1 ? 'cell' : 'cells' }}
              </div>
            </template>
            <span v-else>{{ item.scope }}</span>
          </template>
        </v-data-table>

        <div class="text-caption text-medium-emphasis np-legend">
          <div v-for="l in LEVELS" :key="l.value" class="d-flex align-center np-legend-row">
            <v-chip size="x-small" label :color="l.color" class="np-legend-chip">{{ l.title }}</v-chip>
            <span>{{ l.description }}</span>
          </div>
        </div>
      </template>
    </template>
  </div>
</template>

<script setup>
import { ref, computed, inject, onMounted } from 'vue';
import { noteFlag } from '@/shared/timeseries/indicatorNotes.js';
import { useStudyTimeseriesApi } from '../composables/useStudyTimeseriesApi';

defineOptions({ name: 'NotesPanel' });

const props = defineProps({
  /** Numeric study id (surveys.id); the admin API is called with id_format=id. */
  studySid: { type: [String, Number], required: true },
});

const setMessage = inject('setMessage', () => {});
const { fetchNotes, deleteAllNotes } = useStudyTimeseriesApi(computed(() => String(props.studySid)));

/** Levels as on the Metadata Editor's Notes page. */
const LEVELS = [
  { value: 'indicator', title: 'Indicator', description: 'all data', color: 'blue' },
  { value: 'series', title: 'Series', description: 'complete series (a code for every dimension)', color: 'purple' },
  { value: 'subset', title: 'Subset', description: 'part of the data (some dimensions and/or a period)', color: 'green' },
  { value: 'cell', title: 'Cell', description: 'individual values, linked by a note ID in the data', color: 'amber-darken-2' },
];

const headers = [
  { title: 'Level', key: 'level', width: '110px' },
  { title: 'Category', key: 'type_label', width: '170px' },
  { title: 'Note', key: 'note' },
  { title: 'Applies to', key: 'scope', width: '30%' },
];

const loading = ref(true);
const loadError = ref('');
const deleting = ref(false);
const notes = ref([]);
const levelFilter = ref('');
const search = ref('');


function levelInfo(value) {
  return LEVELS.find((l) => l.value === value) || { title: value, color: undefined };
}

const levelChips = computed(() =>
  LEVELS.map((l) => ({ ...l, count: notes.value.filter((n) => n.level === l.value).length })).filter((l) => l.count > 0)
);

const filteredNotes = computed(() => {
  const q = String(search.value || '').trim().toLowerCase();
  return notes.value.filter((n) => {
    if (levelFilter.value && n.level !== levelFilter.value) return false;
    if (!q) return true;
    return [n.note, n.type_label, n.scope, n.note_idno].some((v) => v != null && String(v).toLowerCase().includes(q));
  });
});

/** Cell notes whose ID no footnote cell holds (only when counted). */
const unusedCount = computed(() => notes.value.filter((n) => n.kind === 'data' && n.cells === 0).length);

function isGeneral(n) {
  return !n.type || n.type === 'GENERAL';
}

function isFlagged(n) {
  return !!noteFlag(n);
}

async function load() {
  loading.value = true;
  loadError.value = '';
  try {
    const result = await fetchNotes();
    notes.value = Array.isArray(result.notes) ? result.notes : [];
  } catch (err) {
    loadError.value = err?.message || 'Could not load the notes.';
    notes.value = [];
  } finally {
    loading.value = false;
  }
}

async function removeAll() {
  const n = notes.value.length;
  const ok = window.confirm(
    `Remove all ${n} data ${n === 1 ? 'note' : 'notes'} of this indicator from the catalog?\n\n` +
      'Charts, tables and the data API will show no notes until they are published again from the Metadata Editor.'
  );
  if (!ok) return;
  deleting.value = true;
  try {
    const result = await deleteAllNotes();
    setMessage(`Removed ${result.deleted ?? n} data ${n === 1 ? 'note' : 'notes'}.`, 'success');
    await load();
  } catch (err) {
    setMessage(err?.message || 'Could not remove the notes.', 'error');
  } finally {
    deleting.value = false;
  }
}

onMounted(load);
</script>

<style scoped>
/* Own spacing classes: the admin theme also loads Bootstrap, whose mt-* utilities clash with Vuetify's. */
.np-inline {
  gap: 8px;
}

.np-gap {
  margin-top: 16px;
}

.np-filters {
  gap: 8px;
}

.np-search {
  max-width: 280px;
}

.np-search :deep(.v-field),
.np-table :deep(td) {
  font-size: 0.8125rem;
}

.np-table {
  margin-top: 12px;
}

.np-table :deep(td) {
  vertical-align: top;
  padding-top: 8px !important;
  padding-bottom: 8px !important;
}

.np-note {
  white-space: pre-line;
}

.np-flag {
  color: #e65100;
  margin-right: 2px;
}

.np-legend {
  margin-top: 16px;
}

.np-legend-row {
  gap: 8px;
  margin-bottom: 4px;
}

.np-legend-chip {
  min-width: 72px;
  justify-content: center;
}
</style>
