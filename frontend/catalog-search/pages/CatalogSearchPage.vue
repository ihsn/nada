<template>
  <v-app>
    <v-main class="catalog-search-main">
      <v-container class="catalog-search-container pb-12 pt-0">
        <!-- Every page needs one h1; a collection shows its title as the h1 below -->
        <h1 v-if="!activeRepoInfo" class="d-sr-only">{{ t('central_data_catalog') }}</h1>

        <template v-if="!searchInline">
          <div v-if="activeRepoInfo" class="collection-info d-flex mb-2">
            <div class="collection-thumbnail-container d-none d-sm-block">
              <img
                :src="repoThumbnail"
                class="rounded"
                alt=""
                @error="repoThumbFailed = true"
              />
            </div>

            <div class="collection-info-body">
              <h1 class="collection-title">{{ activeRepoInfo.title }}</h1>
              <div class="mb-2">
                <a :href="aboutRepoUrl" class="repo-badge">{{ t('about') }}</a>
                <a :href="centralCatalogUrl" class="repo-badge">
                  <v-icon size="12" class="me-1">$mdi-arrow-left</v-icon>
                  {{ t('central_data_catalog') }}
                </a>
              </div>
              <p v-if="activeRepoInfo.short_text" class="collection-description mb-0">
                {{ activeRepoInfo.short_text }}
              </p>
            </div>
          </div>

          <CatalogSearchBar
            v-model="query.sk"
            :loading="loading"
            :search-engine="searchEngine"
            class="catalog-search-bar-block"
            @search="resetPage"
            @reset="onResetAll"
          />

          <CatalogTabs
            v-if="showTypeTabs && tabs && !isVariableView"
            v-model="query.tab_type"
            :tabs="tabs"
            class="catalog-type-tabs"
            @change="resetPage"
          />
        </template>

        <v-row class="catalog-results-row">
          <!-- 992px and wider: facets in a sidebar. Narrower: in the filters drawer below. -->
          <v-col v-if="showSidebarFacets && mdAndUp" cols="3">
            <CatalogFacets
              :facets="facets"
              :query="query"
              :enabled-filters="enabledFilters"
              :facet-titles="facetTitles"
              :central-catalog="!activeRepoInfo"
              @change="resetPage"
            />
          </v-col>

          <v-col :cols="showSidebarFacets && mdAndUp ? 9 : 12">
            <template v-if="searchInline">
              <CatalogSearchBar
                v-model="query.sk"
                :loading="loading"
                :search-engine="searchEngine"
                class="mb-4"
                @search="resetPage"
                @reset="onResetAll"
              />
              <CatalogTabs
                v-if="showTypeTabs && tabs && !isVariableView"
                v-model="query.tab_type"
                :tabs="tabs"
                class="catalog-type-tabs mb-4"
                @change="resetPage"
              />
            </template>

            <div v-if="showFiltersButton" class="mobile-filters-bar mb-3">
              <button
                ref="filtersButton"
                type="button"
                class="mobile-filters-btn"
                aria-haspopup="dialog"
                :aria-expanded="filtersOpen"
                @click="filtersOpen = true"
              >
                <v-icon icon="$mdi-filter-outline" size="18" aria-hidden="true" />
                <span>{{ t('filters', 'Filters') }}</span>
                <span v-if="activeFilterCount" class="mobile-filters-btn__count">
                  <span class="d-sr-only">: </span>{{ activeFilterCount }}
                </span>
              </button>
            </div>

            <div
              v-if="showResultsOptionsBar"
              class="results-options-bar d-flex flex-wrap align-center justify-space-between mb-3"
            >
              <CatalogViewToggle
                v-if="showVariableToggle"
                :model-value="isVariableView ? 'variable' : 'study'"
                @update:model-value="setSearchView"
              />
              <div v-else />

              <div class="results-options-switches d-flex align-center flex-wrap">
                <v-switch
                  v-if="abstractToggleVisible && !isVariableView"
                  v-model="showAbstract"
                  density="compact"
                  hide-details
                  color="primary"
                  :label="t('Show abstract', 'Show abstract')"
                  class="results-option-switch flex-shrink-0"
                />
                <v-switch
                  v-if="debugModeAvailable && !isVariableView"
                  v-model="showDebug"
                  density="compact"
                  hide-details
                  color="primary"
                  label="Show debug"
                  class="results-option-switch flex-shrink-0"
                />
              </div>
            </div>

            <div v-if="activeFilters.length" class="active-filters-bar d-flex flex-wrap align-center ga-2 mb-4">
              <v-chip
                v-for="f in activeFilters"
                :key="f.chipKey"
                class="active-filter-chip"
                size="small"
                closable
                variant="flat"
                :style="filterChipStyle(f.colorIndex)"
                @click:close="onClearFilterChip(f)"
              >
                {{ f.value }}
              </v-chip>
              <v-btn
                size="x-small"
                variant="text"
                color="error"
                @click="onResetAll"
              >
                {{ t('reset_search') }}
              </v-btn>
            </div>

            <v-alert
              v-if="error"
              type="error"
              variant="tonal"
              class="mb-4"
              :text="error"
              closable
            />
            <div v-if="pagingNotice" class="catalog-paging-notice mb-4" role="status">
              <span class="catalog-paging-notice__text">{{ pagingNotice }}</span>
              <button
                type="button"
                class="catalog-paging-notice__close"
                :aria-label="t('close', 'Close')"
                @click="dismissPagingNotice"
              >
                <v-icon icon="$close" size="16" />
              </button>
            </div>

            <SemanticSearchDebug
              v-if="!loading && showDebug && semanticDebug"
              :debug="semanticDebug"
              class="mb-4"
            />

            <template v-if="loading">
              <v-skeleton-loader
                v-for="i in 5"
                :key="i"
                type="list-item-three-line"
                class="mb-3 rounded"
              />
            </template>

            <template v-else>
              <CatalogVariableResultsList
                v-if="isVariableView && displayRowCount > 0"
                :results="results"
                :query="query"
                @sort="setSort"
                @page="onPage"
                @cursor="onCursor"
                @page-size="setPageSize"
              />
              <CatalogResultsList
                v-else-if="!isVariableView && displayRowCount > 0"
                :results="results"
                :query="query"
                :related-collections="relatedCollections"
                :citations="results?.citations"
                :data-classifications="facets?.data_class"
                :show-abstract="showAbstract && abstractToggleVisible"
                :show-debug="showDebug"
                @sort="setSort"
                @page="onPage"
                @cursor="onCursor"
                @page-size="setPageSize"
                @image-view="setImageView"
              />
              <CatalogResultsEmpty v-else-if="hasSearched" :keyword="query.sk" @reset="onResetAll" />
            </template>
          </v-col>
        </v-row>
      </v-container>
    </v-main>

    <v-dialog
      v-if="showSidebarFacets && !mdAndUp"
      v-model="filtersOpen"
      content-class="catalog-filters-drawer"
      transition="slide-x-transition"
      scrollable
      :aria-label="t('filters', 'Filters')"
    >
      <div class="catalog-filters-drawer__panel">
        <div class="catalog-filters-drawer__header">
          <h2 class="catalog-filters-drawer__title">{{ t('filters', 'Filters') }}</h2>
          <button
            v-if="activeFilterCount"
            type="button"
            class="catalog-filters-drawer__clear"
            @click="onClearAllFilters"
          >
            {{ t('clear_all_filters', 'Clear all') }}
          </button>
          <button
            type="button"
            class="catalog-filters-drawer__close"
            :aria-label="t('close', 'Close')"
            @click="filtersOpen = false"
          >
            <v-icon icon="$mdi-close" size="22" />
          </button>
        </div>

        <div class="catalog-filters-drawer__body">
          <CatalogFacets
            class="catalog-facets--in-drawer"
            :facets="facets"
            :query="query"
            :enabled-filters="enabledFilters"
              :facet-titles="facetTitles"
            :central-catalog="!activeRepoInfo"
            @change="resetPage"
          />
        </div>

        <div class="catalog-filters-drawer__footer">
          <button type="button" class="catalog-filters-drawer__done" @click="filtersOpen = false">
            {{ showResultsLabel }}
          </button>
        </div>
      </div>
    </v-dialog>

    <CatalogVariableCompareCart v-if="compareCartCount > 0" />
  </v-app>
</template>

<script setup>
import { computed, defineAsyncComponent, nextTick, ref, watch } from 'vue';
import { useDisplay } from 'vuetify';
import { useAppConfig } from '@/shared/composables/useAppConfig';
import { usePublicCatalogConfig } from '../composables/usePublicCatalogConfig';
import { useI18n } from '@/shared/composables/useI18n';
import { useCatalogSearch } from '../composables/useCatalogSearch';
import { useVariableCompareCart } from '../composables/useVariableCompareCart';
import CatalogSearchBar    from '../components/CatalogSearchBar.vue';
import CatalogTabs         from '../components/CatalogTabs.vue';
import CatalogFacets       from '../components/CatalogFacets.vue';
import CatalogViewToggle          from '../components/CatalogViewToggle.vue';
import CatalogResultsList         from '../components/CatalogResultsList.vue';
import CatalogResultsEmpty        from '../components/CatalogResultsEmpty.vue';
import { joinSiteUrl, catalogSearchUrl } from '../catalogUrls';
import { activeFilterChipBackground } from '../catalogFilterChipColors';
import { defaultCatalogIconUrl, resolveCollectionThumbnailUrl } from '../catalogThumbnail';

const CatalogVariableResultsList = defineAsyncComponent(
  () => import('../components/CatalogVariableResultsList.vue')
);
const SemanticSearchDebug = defineAsyncComponent(
  () => import('../components/SemanticSearchDebug.vue')
);
const CatalogVariableCompareCart = defineAsyncComponent(
  () => import('../components/CatalogVariableCompareCart.vue')
);

defineOptions({ name: 'CatalogSearchPage' });

const { siteConfig, baseUrl } = useAppConfig();
const { activeRepoInfo } = usePublicCatalogConfig();
const { t } = useI18n();
const { count: compareCartCount } = useVariableCompareCart();

const {
  query, results, facets, tabs, site, semanticDebug,
  enabledFilters, facetTitles, relatedCollections,
  loading, error, showTypeTabs, hasSearched, pagingNotice,
  activeFilters, isVariableView, showVariableToggle,
  resetPage, goToPage, goToCursor, setSort, setPageSize, setImageView, clearFilter, clearFilterValue, clearAllFilters, setSearchView,
  siteUrl,
} = useCatalogSearch();

const showSidebarFacets = computed(() => Boolean(facets.value));

// Below 992px the facets move into a drawer opened by a "Filters" button. 992px is where the
// theme's Bootstrap container grows to 960px; narrower, a sidebar column is too thin to read.
const SIDEBAR_MIN_WIDTH = 992;
const { width: viewportWidth } = useDisplay();
const mdAndUp = computed(() => viewportWidth.value >= SIDEBAR_MIN_WIDTH);
const filtersOpen = ref(false);
const showFiltersButton = computed(() => showSidebarFacets.value && !mdAndUp.value);
// Facet filters only: the keyword has its own box and is not set in the drawer
const facetFilterChips = computed(() => activeFilters.value.filter((f) => f.key !== 'sk'));
const activeFilterCount = computed(() => facetFilterChips.value.length);

const showResultsLabel = computed(() => {
  const found = Number(results.value?.found ?? 0);
  return found > 0
    ? t('show_n_results', 'Show %s results', found.toLocaleString())
    : t('show_results', 'Show results');
});

// Going back to a wide screen with the drawer open: close it, the sidebar takes over
watch(mdAndUp, (wide) => {
  if (wide) filtersOpen.value = false;
});

// Closing the drawer (button, Esc or the backdrop) returns focus to the Filters button
const filtersButton = ref(null);
watch(filtersOpen, (open, wasOpen) => {
  if (!open && wasOpen) {
    nextTick(() => filtersButton.value?.focus());
  }
});

const showAbstract = ref(false);
const showDebug = ref(false);

const displayRowCount = computed(() => results.value?.rows?.length ?? 0);

const abstractToggleVisible = computed(() => site.value?.catalog_show_abstract !== 'no');

function isTruthyConfigFlag(value) {
  return value === true || value === 1 || value === '1' || value === 'yes';
}

const debugModeAvailable = computed(() =>
  isTruthyConfigFlag(site.value?.catalog_search_debug)
  || isTruthyConfigFlag(siteConfig.value?.catalog_search_debug)
);

const searchEngine = computed(
  () => site.value?.search_engine ?? siteConfig.value?.search_engine ?? 'database'
);

const showResultsOptionsBar = computed(() =>
  showVariableToggle.value
  || (abstractToggleVisible.value && !isVariableView.value)
  || debugModeAvailable.value
);

const searchInline = computed(() => {
  const orientation = site.value?.search_box_orientation
    ?? siteConfig.value?.search_box_orientation
    ?? 'default';
  return orientation === 'inline';
});

const repoThumbFailed = ref(false);

watch(
  () => activeRepoInfo.value?.repositoryid,
  () => { repoThumbFailed.value = false; }
);

const repoThumbnail = computed(() => {
  if (repoThumbFailed.value) {
    return defaultCatalogIconUrl(baseUrl.value, siteUrl.value);
  }
  return resolveCollectionThumbnailUrl(
    activeRepoInfo.value?.thumbnail,
    baseUrl.value,
    siteUrl.value
  );
});

const aboutRepoUrl = computed(() => {
  const id = activeRepoInfo.value?.repositoryid;
  return id ? joinSiteUrl(siteUrl.value, `collections/${id}/about`) : '#';
});

const centralCatalogUrl = computed(() => catalogSearchUrl(siteUrl.value, null));

function filterChipStyle(colorIndex) {
  return {
    '--chip-bg': activeFilterChipBackground(colorIndex),
    color: '#fff',
  };
}

function onClearFilterChip(chip) {
  if (chip.isYear) {
    clearFilter('year');
  } else if (chip.rawId != null && chip.rawId !== '') {
    clearFilterValue(chip.key, chip.rawId);
  } else {
    clearFilter(chip.key);
  }
  resetPage();
}

/** Drawer "Clear all": every facet filter, but not the keyword or the study/variable view. */
function onClearAllFilters() {
  const keys = new Set(facetFilterChips.value.map((f) => f.key));
  keys.forEach((key) => clearFilter(key));
  resetPage();
}

function onResetAll() {
  query.sk = '';
  clearAllFilters();
  resetPage();
}

function onPage(page) {
  goToPage(page);
  window.scrollTo({ top: 0, behavior: 'smooth' });
}

function dismissPagingNotice() {
  pagingNotice.value = null;
}

function onCursor(cursor) {
  goToCursor(cursor);
  window.scrollTo({ top: 0, behavior: 'smooth' });
}
</script>

<style scoped>
.catalog-search-main {
  padding-top: 0 !important;
}

/* "Page not found" when a requested page was past what the search pages: readable dark text on a pale background */
.catalog-paging-notice {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  padding: 10px 12px 10px 14px;
  border: 1px solid #f3d38a;
  border-left: 4px solid #d99a00;
  border-radius: 6px;
  background: #fff8e6;
  color: #3d2e00;
  font-size: 0.875rem;
  line-height: 1.45;
}

.catalog-paging-notice__text {
  flex: 1;
}

.catalog-paging-notice__close {
  appearance: none;
  display: inline-flex;
  padding: 2px;
  border: 0;
  border-radius: 4px;
  background: transparent;
  color: #6b5413;
  cursor: pointer;
}

.catalog-paging-notice__close:hover {
  background: rgba(61, 46, 0, 0.08);
}

.catalog-paging-notice__close:focus-visible {
  outline: 2px solid #d99a00;
  outline-offset: 1px;
}

/* Tight top spacing below site header / breadcrumbs — no extra title band. */
.catalog-search-container {
  margin-top: 0;
  padding-top: 0 !important;
}

.collection-thumbnail-container {
  display: inline-block;
  width: 100px;
  height: 100px;
  overflow: hidden;
  margin-right: 20px;
  flex-shrink: 0;
}

.collection-thumbnail-container img {
  width: 100%;
  position: relative;
  top: 50%;
  transform: translateY(-50%);
}

.collection-title {
  font-size: var(--catalog-font-count, 1.5rem);
  font-weight: 600;
  line-height: 1.3;
  margin-bottom: 0.25rem;
  color: var(--catalog-text, #1a2332);
}

.collection-description {
  font-size: var(--catalog-font-body, 1rem);
  color: var(--catalog-text-secondary, rgba(26, 35, 50, 0.82));
}

.repo-badge {
  display: inline-block;
  font-weight: normal;
  font-size: var(--catalog-font-ui, 0.875rem);
  border: 1px solid gainsboro;
  border-radius: 10rem;
  padding: 0.25em 0.6em;
  margin-right: 0.35rem;
  color: inherit;
  text-decoration: none;
  background: #f8f9fa;
}

.repo-badge:hover {
  background: #e9ecef;
  text-decoration: none;
}

.catalog-search-bar-block {
  margin-bottom: 1rem;
}

.catalog-type-tabs {
  margin-top: 0;
  margin-bottom: 1.25rem;
  min-width: 0;
  max-width: 100%;
}

.catalog-results-row {
  margin-top: 0;
}

.ga-2 {
  gap: 8px;
}

.active-filters-bar {
  border-bottom: 1px solid var(--catalog-border-subtle, #e3e7ec);
  padding-bottom: 12px;
}

.active-filter-chip {
  border-radius: 4px !important;
  background-color: var(--chip-bg) !important;
  color: #fff !important;
}

.active-filter-chip :deep(.v-chip__close) {
  margin-inline-start: 8px;
  color: #fff !important;
  opacity: 0.92;
}

.active-filter-chip :deep(.v-chip__close:hover) {
  opacity: 0.75;
}

.results-options-bar {
  width: 100%;
  gap: 8px 16px;
}

.results-options-switches {
  gap: 4px 16px;
  justify-content: flex-end;
}

.results-option-switch :deep(.v-label) {
  font-size: var(--catalog-font-ui, 0.875rem);
  color: var(--catalog-text-muted, rgba(26, 35, 50, 0.68));
}

/* Phones and tablets: the "Filters" button that opens the drawer */
.mobile-filters-btn {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  height: 40px;
  padding: 0 16px;
  border: 1px solid var(--catalog-border, #d0d5dd);
  border-radius: 8px;
  background: var(--catalog-surface, #fff);
  box-shadow: var(--catalog-shadow, 0 1px 3px rgba(15, 23, 42, 0.08));
  font-size: var(--catalog-font-ui, 0.9375rem);
  font-weight: 600;
  color: var(--catalog-text, #1a2332);
  cursor: pointer;
}

.mobile-filters-btn:hover {
  border-color: var(--catalog-link, #1565c0);
}

.mobile-filters-btn:focus-visible {
  outline: 2px solid var(--catalog-link, #1565c0);
  outline-offset: 2px;
}

.mobile-filters-btn__count {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 22px;
  height: 22px;
  padding: 0 6px;
  border-radius: 11px;
  background: var(--catalog-link, #1565c0);
  color: #fff;
  font-size: var(--catalog-font-small, 0.8125rem);
  font-weight: 600;
}

/* Drawer contents (the frame itself is styled below, unscoped, because the dialog is teleported) */
.catalog-filters-drawer__panel {
  display: flex;
  flex-direction: column;
  height: 100%;
  background: var(--catalog-surface, #fff);
}

.catalog-filters-drawer__header {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 12px 8px 12px 16px;
  border-bottom: 1px solid var(--catalog-border-subtle, #e3e7ec);
}

.catalog-filters-drawer__title {
  flex: 1;
  margin: 0;
  font-size: 1.125rem;
  font-weight: 600;
  color: var(--catalog-text, #1a2332);
}

.catalog-filters-drawer__clear {
  padding: 6px 8px;
  border: 0;
  border-radius: 6px;
  background: transparent;
  font-size: var(--catalog-font-ui, 0.9375rem);
  color: var(--catalog-link, #1565c0);
  cursor: pointer;
}

.catalog-filters-drawer__close {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 40px;
  height: 40px;
  border: 0;
  border-radius: 50%;
  background: transparent;
  color: var(--catalog-text-muted, #485262);
  cursor: pointer;
}

.catalog-filters-drawer__clear:hover,
.catalog-filters-drawer__close:hover {
  background: rgba(15, 23, 42, 0.06);
}

.catalog-filters-drawer__clear:focus-visible,
.catalog-filters-drawer__close:focus-visible,
.catalog-filters-drawer__done:focus-visible {
  outline: 2px solid var(--catalog-link, #1565c0);
  outline-offset: 2px;
}

.catalog-filters-drawer__body {
  flex: 1;
  overflow-y: auto;
  overscroll-behavior: contain;
}

.catalog-filters-drawer__footer {
  padding: 12px 16px;
  border-top: 1px solid var(--catalog-border-subtle, #e3e7ec);
}

.catalog-filters-drawer__done {
  width: 100%;
  height: 44px;
  border: 0;
  border-radius: 8px;
  background: var(--catalog-link, #1565c0);
  color: #fff;
  font-size: 1rem;
  font-weight: 600;
  cursor: pointer;
}

.catalog-filters-drawer__done:hover {
  filter: brightness(0.95);
}
</style>

<style>
/* The filters drawer frame: a full-height panel from the left edge */
.v-overlay__content.catalog-filters-drawer {
  position: fixed;
  top: 0;
  bottom: 0;
  left: 0;
  width: min(360px, 88vw) !important;
  max-width: none !important;
  height: 100% !important;
  max-height: none !important;
  margin: 0 !important;
  border-radius: 0 12px 12px 0;
  overflow: hidden;
  box-shadow: 0 8px 32px rgba(15, 23, 42, 0.24);
}
</style>
