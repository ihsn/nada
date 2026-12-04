<template>
  <div class="catalog-variable-results-list">
    <div class="results-toolbar d-flex align-center flex-wrap mb-4" style="gap: 12px;">
      <div class="catalog-results-count flex-shrink-0">
        {{ resultsCountLabel }}
      </div>

      <v-spacer />

      <v-btn
        size="small"
        variant="outlined"
        color="primary"
        class="variable-results-compare-btn text-none"
        @click="onCompareClick"
      >
        <span class="variable-results-compare-btn__inner">
          <span>{{ t('compare') }}</span>
          <v-chip
            v-if="count > 0"
            size="x-small"
            variant="flat"
            color="primary"
            rounded
            class="variable-results-compare-btn__chip"
          >
            {{ count }}
          </v-chip>
        </span>
      </v-btn>

      <CatalogSortSelect variables :query="query" @sort="(by, order) => emit('sort', by, order)" />
    </div>

    <div class="variable-rows-panel">
      <div
        v-for="row in results.rows"
        :key="`${row.sid}-${row.vid}`"
        class="variable-row"
        @click="onCardClick(row, $event)"
      >
        <div class="variable-row__compare" @click.stop>
          <v-checkbox
            :model-value="isSelected(row.sid, row.vid)"
            density="compact"
            hide-details
            :title="t('mark_for_variable_comparison', 'Mark for variable comparison')"
            @update:model-value="(v) => onCompareToggle(row, v)"
          />
        </div>

        <div
          class="variable-row__icon"
          :title="t('variable_info')"
        >
          <v-icon size="18" class="variable-row__icon-glyph">{{ VARIABLE_ROW_ICON }}</v-icon>
        </div>

        <div class="variable-row__body">
          <div class="variable-row__title">
            <button
              type="button"
              class="variable-row__title-btn"
              @click.stop="openVariableDialog(row)"
            >
              {{ variableTitle(row) }}
            </button>
            <a
              :href="variablePageUrl(row)"
              target="_blank"
              rel="noopener noreferrer"
              class="variable-row__open"
              :title="t('open_in_new_window', 'Open in new window')"
              @click.stop
            >
              <v-icon size="14">$mdi-open-in-new</v-icon>
            </a>
          </div>

          <div v-if="row.qstn" class="variable-row__qstn">
            {{ row.qstn }}
          </div>

          <div class="variable-row__study">
            <a
              :href="studyUrl(row)"
              target="_blank"
              rel="noopener noreferrer"
              class="variable-row__study-link"
              @click.stop
            >
              {{ row.title }}
              <v-icon size="12" class="ms-1">$mdi-open-in-new</v-icon>
            </a>
            <div v-if="studyMeta(row)" class="variable-row__study-meta">
              {{ studyMeta(row) }}
            </div>
          </div>

          <div v-if="row.file_name || row.fid" class="variable-row__file">
            <span class="variable-row__file-label">{{ t('file') }}:</span>
            {{ row.file_name || row.fid }}
          </div>
        </div>
      </div>
    </div>

    <CatalogPager
      :results="results"
      :query="query"
      :window-size="pagerNumbers"
      @page="onPage"
      @cursor="(cursor) => emit('cursor', cursor)"
    />

    <CatalogPageSizeSelect
      :model-value="query.ps"
      @update:model-value="(size) => emit('page-size', size)"
    />

    <CatalogVariableDetailDialog
      v-if="detailOpen"
      v-model="detailOpen"
      :study-id="detailStudyId"
      :variable="detailVariable"
    />
  </div>
</template>

<script setup>
import { computed, defineAsyncComponent, ref } from 'vue';
import { useI18n } from '@/shared/composables/useI18n';
import { useAppConfig } from '@/shared/composables/useAppConfig';
import CatalogSortSelect from './CatalogSortSelect.vue';
import CatalogPageSizeSelect from './CatalogPageSizeSelect.vue';
import CatalogPager from './CatalogPager.vue';
import { useVariableCompareCart } from '../composables/useVariableCompareCart';
import { joinSiteUrl } from '../catalogUrls';
import { catalogResultsRange } from '../catalogResultsRange';
import { formatStudyYearRange } from '../catalogDate';

const CatalogVariableDetailDialog = defineAsyncComponent(
  () => import('./CatalogVariableDetailDialog.vue')
);

defineOptions({ name: 'CatalogVariableResultsList' });

const VARIABLE_ROW_ICON = '$mdi-text-box-outline';

const props = defineProps({
  results: { type: Object, required: true },
  query:   { type: Object, required: true },
});
const emit = defineEmits(['sort', 'page', 'cursor', 'page-size']);

const { t } = useI18n();
const { siteUrl, siteConfig } = useAppConfig();
/** Page numbers the pager shows around the current page (site setting). */
const pagerNumbers = computed(() => Number(siteConfig.value?.catalog_pager_numbers) || 5);
const { isSelected, toggleSelection, tryOpenCompare, count } = useVariableCompareCart();

const detailOpen = ref(false);
const detailStudyId = ref(null);
const detailVariable = ref(null);

const range = computed(() => catalogResultsRange(props.results, props.query));
const fromNum = computed(() => range.value.from);
const toNum = computed(() => range.value.to);
const displayTotal = computed(() => range.value.total);

const resultsCountLabel = computed(() =>
  t(
    'results_count_variables',
    '%s–%s of %s variables',
    fromNum.value.toLocaleString(),
    toNum.value.toLocaleString(),
    `${displayTotal.value.toLocaleString()}${range.value.lowerBound ? '+' : ''}`
  )
);

function variableTitle(row) {
  const parts = [row.name, row.labl].filter(Boolean);
  const unique = [...new Set(parts)];
  return unique.join(' - ') || row.labl || row.name || '';
}

function yearRange(row) {
  return formatStudyYearRange(row.year_start, row.year_end);
}

function studyMeta(row) {
  return [row.nation, yearRange(row), row.idno, row.authoring_entity].filter(Boolean).join(' · ');
}

function variablePageUrl(row) {
  return joinSiteUrl(siteUrl.value, `catalog/${row.sid}/variable/${row.vid}`);
}

function studyUrl(row) {
  return joinSiteUrl(siteUrl.value, `catalog/${row.sid}`);
}

function openVariableDialog(row) {
  detailStudyId.value = row.sid;
  detailVariable.value = row;
  detailOpen.value = true;
}

function onCompareToggle(row, checked) {
  toggleSelection(row.sid, row.vid, checked, t);
}

function onCompareClick() {
  tryOpenCompare(siteUrl.value, t);
}

function onCardClick(row, event) {
  if (event.target.closest('a, button, [role="button"], .variable-row__compare')) return;
  openVariableDialog(row);
}

function onPage(p) {
  emit('page', p);
}
</script>

<style scoped>
.variable-row__compare {
  flex-shrink: 0;
  padding-top: 6px;
}

.variable-row__compare :deep(.v-selection-control) {
  min-height: 0;
}

/* One white panel for the rows, like the study cards on the grey page */
.variable-rows-panel {
  background: var(--catalog-surface, #fff);
  border: 1px solid var(--catalog-border, #d0d5dd);
  border-radius: 10px;
  box-shadow: var(--catalog-shadow, 0 1px 3px rgba(15, 23, 42, 0.08));
  overflow: hidden;
}

.variable-row {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  padding: 14px 16px;
  border-bottom: 1px solid var(--catalog-border-subtle, #e3e7ec);
  cursor: pointer;
}

.variable-row:last-child {
  border-bottom: 0;
}

.variable-row__icon {
  flex-shrink: 0;
  width: 32px;
  height: 32px;
  display: flex;
  align-items: center;
  justify-content: center;
  border-radius: 8px;
  background: #eef2f7;
  border: 1px solid rgba(15, 23, 42, 0.08);
  transition: background-color 0.15s ease, border-color 0.15s ease;
}

.variable-row:hover .variable-row__icon {
  background: #e3eaf3;
  border-color: rgba(21, 101, 192, 0.22);
}

.variable-row__icon-glyph {
  color: var(--catalog-link, #1565c0) !important;
}

.variable-row__body {
  flex: 1;
  min-width: 0;
}


.variable-row__title {
  display: flex;
  align-items: flex-start;
  gap: 6px;
}

.variable-row__title-btn {
  flex: 1;
  min-width: 0;
  border: 0;
  padding: 0;
  background: transparent;
  text-align: left;
  font-size: var(--catalog-font-title, 1.25rem);
  font-weight: 600;
  line-height: 1.35;
  color: var(--catalog-link, #1565c0);
  cursor: pointer;
}

.variable-row__title-btn:hover {
  text-decoration: underline;
}

.variable-row__open {
  flex-shrink: 0;
  color: var(--catalog-text-faint, rgba(26, 35, 50, 0.62));
  line-height: 1;
  padding-top: 1px;
}

.variable-row__open:hover {
  color: var(--catalog-link, #1565c0);
}

.variable-row__qstn {
  margin-top: 4px;
  font-size: var(--catalog-font-body, 1rem);
  line-height: 1.5;
  color: var(--catalog-text-secondary, rgba(26, 35, 50, 0.82));
}

.variable-row__file {
  margin-top: 4px;
  font-size: var(--catalog-font-ui, 0.875rem);
  line-height: 1.4;
  color: var(--catalog-text-muted, rgba(26, 35, 50, 0.68));
}

.variable-row__file-label {
  font-weight: 500;
}

.variable-row__study {
  margin-top: 6px;
  font-size: var(--catalog-font-ui, 0.875rem);
  line-height: 1.4;
  color: var(--catalog-text-muted, rgba(26, 35, 50, 0.68));
}

.variable-row__study-link {
  color: inherit;
  text-decoration: none;
}

.variable-row__study-link:hover {
  color: var(--catalog-link, #1565c0);
  text-decoration: underline;
}

.variable-row__study-meta {
  margin-top: 2px;
}

.results-toolbar {
  border-bottom: 1px solid rgba(0, 0, 0, 0.06);
  padding-bottom: 12px;
}

.variable-results-compare-btn {
  border-radius: 4px; /* the sort dropdown's outlined field corners */
}

.variable-results-compare-btn__inner {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}

.variable-results-compare-btn__chip {
  flex-shrink: 0;
}

.variable-results-compare-btn__chip :deep(.v-chip__content) {
  padding-inline: 6px;
}
</style>
