import { reactive, ref, computed, watch, onMounted, onUnmounted } from 'vue';
import { useAppConfig } from '@/shared/composables/useAppConfig';
import { usePublicCatalogConfig } from './usePublicCatalogConfig';
import { useI18n } from '@/shared/composables/useI18n';
import {
  DEFAULT_QUERY,
  STANDARD_QUERY_KEYS,
  parseRouteQuery,
  serializeRouteQuery,
  catalogQueryFingerprint,
  normalizeYearRange,
  isVariableViewTab,
  isCatalogVariableViewEnabled,
} from '../catalogQuery';
import { readLocationQuery, writeLocationQuery } from '../catalogLocationQuery';
import { activeFilterChipColorIndex } from '../catalogFilterChipColors';
import {
  formatSingleFilterDisplayValue,
  parseMultiFilterValue,
} from '../catalogFilterLabels';

const FILTER_KEYS = ['country', 'region', 'dtype', 'data_class', 'type', 'tag', 'from', 'to', 'collection', 'sk', 'database'];

/** Merge featured studies at top and dedupe. Featured pins belong on page 1 only. */
function mergeFeaturedRows(result, featuredStudies) {
  if (!result?.rows || !Array.isArray(featuredStudies) || !featuredStudies.length) {
    return result;
  }
  if (Number(result.page ?? 1) > 1) {
    return result;
  }

  const featuredIds = new Set(featuredStudies.map((s) => s.id));
  const rows = [];

  for (const study of featuredStudies) {
    rows.push({ ...study, featured: true });
  }

  for (const row of result.rows) {
    if (!featuredIds.has(row.id)) {
      rows.push(row);
    }
  }

  return { ...result, rows };
}

let activeAbortController = null;

/**
 * Repo + data-type tab — database (static) sidebar facets only change when this changes. Facets counted by nada-ai
 * (facet_mode "dynamic") describe one search and come with every response, so they are never cached.
 */
function facetsContextKey(activeRepo, tabType) {
  return `${activeRepo || ''}|${tabType || ''}`;
}

export function useCatalogSearch() {
  const { apiBaseUrl, siteUrl, siteConfig, config } = useAppConfig();
  const { activeRepo } = usePublicCatalogConfig();
  const { t } = useI18n();

  /** Source of truth from the browser URL (updated on push/replace and back/forward). */
  const locationQuery = ref(readLocationQuery());

  /** Mutable mirror of URL query — updated whenever the URL changes (including back/forward). */
  const query = reactive({ ...DEFAULT_QUERY });

  const results            = ref(null);
  const searchType         = ref('study');
  const facets             = ref(null);
  const tabs               = ref(null);
  const site               = ref(null);
  const enabledFilters     = ref(null); // null until the server sends the tab's list; [] = no facets
  const relatedCollections = ref({});
  const loading            = ref(false);
  const error              = ref(null);
  const hasSearched        = ref(false);
  const semanticDebug      = ref(null);
  /** "Page not found" when the requested page was past what the search pages (the first page is shown), or null. */
  const pagingNotice       = ref(null);
  let cachedFacetsContextKey = null;
  let initialBootstrapConsumed = false;

  // The server answered 404 for a page past what the search pages (an old link, a hand-made URL) and rendered the
  // first page of the same search instead: show that page's URL, and say the requested page was not found.
  if (config.value?.pageNotFound) {
    const firstPage = { ...locationQuery.value };
    delete firstPage.page;
    delete firstPage.cursor;
    writeLocationQuery(firstPage, { replace: true });
    locationQuery.value = firstPage;
    pagingNotice.value = t('pager_page_not_found', 'Page not found.');
  }

  function applyRouteToQuery() {
    const parsed = parseRouteQuery(locationQuery.value);
    for (const key of Object.keys(query)) {
      if (!STANDARD_QUERY_KEYS.has(key) && !(key in DEFAULT_QUERY)) {
        delete query[key];
      }
    }
    Object.assign(query, { ...DEFAULT_QUERY, ...parsed });
  }

  /**
   * Push or replace URL query from current `query` state.
   * URL change triggers the location watcher → fresh API search.
   *
   * Any navigation drops the variable search cursor (it belongs to one search, sort and page size), except following
   * one (`keepCursor`, from goToCursor).
   */
  function navigateFromState(replace = false, { keepCursor = false } = {}) {
    if (!keepCursor) {
      query.cursor = '';
    }
    pagingNotice.value = null;
    const { from, to } = normalizeYearRange(query.from, query.to);
    query.from = from;
    query.to = to;
    const nextQuery = serializeRouteQuery(query);
    writeLocationQuery(nextQuery, { replace });
    locationQuery.value = nextQuery;
  }

  function syncFromPopState() {
    locationQuery.value = readLocationQuery();
  }

  onMounted(() => {
    window.addEventListener('popstate', syncFromPopState);
  });

  onUnmounted(() => {
    window.removeEventListener('popstate', syncFromPopState);
  });

  const hasActiveFilters = computed(() =>
    ['country', 'region', 'dtype', 'data_class', 'database', 'type', 'tag', 'from', 'to', 'collection'].some(
      (k) => query[k] !== '' && query[k] != null
    )
  );

  function pushMultiValueFilterChips(out, key, label, rawValue, facetData, labelResolver = null) {
    const parts = parseMultiFilterValue(rawValue);
    for (const id of parts) {
      const chipKey = `${key}:${id}`;
      const display = labelResolver
        ? labelResolver(id)
        : formatSingleFilterDisplayValue(key, id, facetData, t);
      out.push({
        key,
        chipKey,
        label,
        value: display,
        rawId: id,
        colorIndex: activeFilterChipColorIndex(key, chipKey),
      });
    }
  }

  const activeFilters = computed(() => {
    const out = [];
    const facetData = facets.value;
    const fieldLabels = {
      sk: t('keywords'),
      country: t('filter_by_country', 'Country'),
      region: t('filter_by_region', 'Region'),
      dtype: t('filter_by_dtype', 'Data access'),
      data_class: t('data_classification', 'Classification'),
      database: t('filter_by_database', 'Dataset'),
      type: t('filter_by_type', 'Data type'),
      tag: t('filter_by_tag', 'Tag'),
      collection: t('filter_by_collection', 'Collection'),
    };

    for (const key of FILTER_KEYS) {
      if (key === 'from' || key === 'to') continue;
      if (!query[key]) continue;
      if (key === 'sk') {
        out.push({
          key,
          chipKey: key,
          label: fieldLabels[key],
          value: query[key],
          rawId: null,
          colorIndex: activeFilterChipColorIndex(key, key),
        });
        continue;
      }
      pushMultiValueFilterChips(out, key, fieldLabels[key] || key, query[key], facetData);
    }

    if (facetData) {
      for (const [facetKey, facet] of Object.entries(facetData)) {
        if (!facet || facet.type !== 'user' || !query[facetKey]) continue;
        pushMultiValueFilterChips(
          out,
          facetKey,
          facet.title || facetKey,
          query[facetKey],
          facetData
        );
      }
    }

    if (query.from || query.to) {
      out.push({
        key: 'year',
        chipKey: 'year',
        label: t('filter_by_year', 'Year'),
        value: [query.from, query.to].filter(Boolean).join('–'),
        isYear: true,
        rawId: null,
        colorIndex: activeFilterChipColorIndex('year', 'year', { isYear: true }),
      });
    }
    return out;
  });

  const showTypeTabs = computed(() => {
    const cfg = site.value?.data_types_nav_bar ?? '';
    return cfg === 'yes' || cfg === true;
  });

  const isVariableView = computed(() => query.view === 'v');

  const showVariableToggle = computed(() => {
    const cfg = site.value ?? siteConfig.value ?? {};
    if (!isCatalogVariableViewEnabled(cfg)) return false;
    return isVariableViewTab(query.tab_type);
  });

  function setSearchView(mode) {
    if (mode === 'variable') {
      query.view = 'v';
    } else {
      query.view = '';
      query.vk   = '';
      query.vf   = '';
    }
    query.page = 1;
    return navigateFromState(false);
  }

  function clearFilter(key) {
    if (key === 'year') {
      query.from = '';
      query.to   = '';
    } else {
      query[key] = '';
    }
  }

  /** Remove one value from a comma-separated multi-select filter. */
  function clearFilterValue(key, rawId) {
    if (key === 'year') {
      query.from = '';
      query.to   = '';
      return;
    }
    if (rawId == null || rawId === '') {
      query[key] = '';
      return;
    }
    const parts = parseMultiFilterValue(query[key]);
    const next = parts.filter((part) => String(part) !== String(rawId));
    query[key] = next.join(',');
  }

  function clearAllFilters() {
    ['country', 'region', 'dtype', 'data_class', 'database', 'type', 'tag', 'collection', 'from', 'to', 'view', 'vk', 'vf'].forEach(
      (k) => { query[k] = ''; }
    );
    for (const key of Object.keys(query)) {
      if (!STANDARD_QUERY_KEYS.has(key)) {
        query[key] = '';
      }
    }
  }

  function setSort(by, order) {
    query.sort_by    = by;
    query.sort_order = order;
    query.page       = 1;
    return navigateFromState(false);
  }

  function resetPage() {
    query.page = 1;
    return navigateFromState(false);
  }

  function goToPage(page) {
    query.page = page;
    return navigateFromState(true);
  }

  /** A variable search page past the numbered pages: the next_cursor or prev_cursor of the page shown. */
  function goToCursor(cursor) {
    query.cursor = cursor;
    query.page = DEFAULT_QUERY.page; // the page number comes back with the result
    return navigateFromState(true, { keepCursor: true });
  }

  function setPageSize(ps) {
    query.ps   = ps;
    query.page = 1;
    return navigateFromState(false);
  }

  function setImageView(mode) {
    query.image_view = mode === 'gallery' ? 'thumbnail' : '';
    query.page = 1;
    return navigateFromState(false);
  }

  function applyBrowseResponse(json, { updateResults = true } = {}) {
    if (!json || json.status !== 'success') {
      return false;
    }

    let result = json.result ?? { rows: [], found: 0, total: 0, page: 1 };
    searchType.value = json.search_type ?? 'study';
    if (updateResults && json.featured_studies && searchType.value !== 'variable') {
      result = mergeFeaturedRows(result, json.featured_studies);
    }

    if (updateResults) {
      results.value = result;
      semanticDebug.value = result.debug ?? null;
      relatedCollections.value = json.related_collections ?? {};
    }

    site.value = json.site ?? site.value;

    if (json.facets != null) {
      facets.value = json.facets;
      cachedFacetsContextKey = json.facet_mode === 'dynamic'
        ? null
        : facetsContextKey(activeRepo.value, query.tab_type);
    }

    if (Array.isArray(json.enabled_filters)) {
      enabledFilters.value = json.enabled_filters;
    }

    const searchTabs = json.tabs ?? {};
    tabs.value = {
      types: searchTabs.types ?? facets.value?.types ?? tabs.value?.types,
      search_counts_by_type: searchTabs.search_counts_by_type ?? {},
      active_tab: searchTabs.active_tab ?? json.tab_type ?? query.tab_type ?? '',
    };

    return true;
  }

  function tryConsumeInitialBootstrap() {
    if (initialBootstrapConsumed) {
      return false;
    }

    const bootstrap = config.value?.initialSearch;
    const expectedKey = config.value?.initialSearchQueryKey;
    if (!bootstrap || bootstrap.status !== 'success' || !expectedKey) {
      return false;
    }

    const currentKey = catalogQueryFingerprint(locationQuery.value);
    const bootstrapKey = bootstrap.queryKey ?? expectedKey;
    if (currentKey !== bootstrapKey && currentKey !== expectedKey) {
      return false;
    }

    initialBootstrapConsumed = true;
    error.value = null;
    semanticDebug.value = null;
    applyBrowseResponse(bootstrap, { updateResults: true });
    loading.value = false;
    hasSearched.value = true;
    return true;
  }

  async function fetchSearch({ silent = false, facetsOnly = false } = {}) {
    if (activeAbortController) {
      activeAbortController.abort();
    }
    activeAbortController = new AbortController();
    const { signal } = activeAbortController;

    if (!silent) {
      loading.value = true;
    }
    error.value   = null;
    if (!facetsOnly) {
      semanticDebug.value = null;
    }

    const apiParams = new URLSearchParams();
    apiParams.set('catalog_browse', '1');

    const repo = activeRepo.value;
    if (repo) apiParams.set('repo', repo);

    const contextKey = facetsContextKey(repo, query.tab_type);
    const needCatalogFacets = contextKey !== cachedFacetsContextKey || facets.value == null;
    if (needCatalogFacets) {
      apiParams.set('include_facets', '1');
    }

    const strKeys = [
      'sk', 'tab_type', 'type', 'collection', 'region', 'dtype', 'data_class', 'database',
      'country', 'tag', 'from', 'to', 'sort_by', 'sort_order',
      'view', 'vk', 'vf', 'image_view', 'cursor',
    ];
    for (const key of strKeys) {
      if (query[key] !== '' && query[key] != null) apiParams.set(key, query[key]);
    }

    for (const key of Object.keys(query)) {
      if (!STANDARD_QUERY_KEYS.has(key) && query[key] !== '' && query[key] != null) {
        apiParams.set(key, query[key]);
      }
    }

    apiParams.set('page', query.page);
    apiParams.set('ps',   query.ps);

    const url = apiBaseUrl.value + 'search?' + apiParams.toString();

    try {
      const res = await fetch(url, { credentials: 'same-origin', signal });
      const json = await res.json().catch(() => null);
      if (restartPagingAfter(json)) {
        return;
      }
      if (!res.ok || !json) throw new Error('HTTP ' + res.status);
      if (json.status !== 'success') {
        let msg = json.message || json.errors || 'Search failed';
        if (json.semantic_debug) {
          semanticDebug.value = json.semantic_debug;
        }
        throw new Error(msg);
      }

      applyBrowseResponse(json, { updateResults: !facetsOnly });
    } catch (e) {
      if (e.name === 'AbortError') return;
      error.value = e.message;
    } finally {
      if (!signal.aborted) {
        if (!silent) {
          loading.value = false;
        }
        hasSearched.value = true;
      }
    }
  }

  /**
   * A page the server cannot serve there — a page number past its numbered pages (page_out_of_range) or a cursor that
   * is not this search's (cursor_invalid), found after the page loaded (e.g. Back/Forward to a stale cursor): show the
   * first page of the same search with "Page not found", as the server does for the same URL.
   * @returns {boolean} whether the response was such a paging limit
   */
  function restartPagingAfter(json) {
    const code = json?.error_code;
    if (code !== 'page_out_of_range' && code !== 'cursor_invalid') {
      return false;
    }
    if (!query.cursor && Number(query.page) <= 1) {
      return false; // already on the first page: nothing to go back to, let the error show
    }
    query.page = DEFAULT_QUERY.page;
    navigateFromState(true); // drops the cursor
    pagingNotice.value = t('pager_page_not_found', 'Page not found.');
    return true;
  }

  /**
   * URL is the source of truth: any change (including back/forward) re-runs search.
   * SSR bootstrap is used once when it matches the current query.
   */
  watch(
    locationQuery,
    async () => {
      applyRouteToQuery();
      if (tryConsumeInitialBootstrap()) {
        return;
      }
      await fetchSearch();
    },
    { deep: true, immediate: true }
  );

  /** Leaving study/geospatial tab clears variable view (legacy only offers toggle on those tabs). */
  watch(
    () => query.tab_type,
    (tab) => {
      if (!isVariableViewTab(tab) && query.view === 'v') {
        query.view = '';
        query.vk   = '';
        query.vf   = '';
        navigateFromState(true);
      }
    }
  );

  return {
    query, results, searchType, facets, tabs, site, semanticDebug,
    enabledFilters, relatedCollections,
    loading, error, showTypeTabs, hasSearched, pagingNotice,
    hasActiveFilters, activeFilters, isVariableView, showVariableToggle,
    resetPage, goToPage, goToCursor, setSort, setPageSize, setImageView, clearFilter, clearFilterValue, clearAllFilters, setSearchView,
    siteUrl,
  };
}
