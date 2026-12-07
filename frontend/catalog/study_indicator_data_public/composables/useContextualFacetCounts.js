import { watch, onBeforeUnmount } from 'vue';
import debounce from 'lodash/debounce';

/**
 * Filter lists that narrow to the current selection.
 *
 * After each filter change, asks `filter-options` for counts under the current selection and sets
 * `matchCount` on each item of `codelistSelectItems` (observations with that code that match every
 * other filter). Items with `matchCount === 0` have no data for the selection; the sidebar greys
 * them out. When the server keeps a list static (large indicator, time limit) or the request fails,
 * `matchCount` is cleared and the list shows as before.
 *
 * @param {{
 *   fetchContextualFilterOptions: (filters: object) => Promise<{ filters?: Array<object> }>;
 *   codelistSelectItems: import('vue').Ref<Record<string, Array<{ title: string; value: string; matchCount?: number }>>>;
 *   buildFilters: () => object;
 *   snapshot: () => string;
 *   isReady: () => boolean;
 * }} opts
 */
export function useContextualFacetCounts({
  fetchContextualFilterOptions,
  codelistSelectItems,
  buildFilters,
  snapshot,
  isReady,
}) {
  let seq = 0;

  /** @param {Record<string, Map<string, number>>} countsByName */
  function setMatchCounts(countsByName) {
    const next = {};
    for (const [name, items] of Object.entries(codelistSelectItems.value || {})) {
      const counts = countsByName[name];
      next[name] = (Array.isArray(items) ? items : []).map((it) => ({
        ...it,
        matchCount: counts ? (counts.get(String(it.value)) ?? 0) : undefined,
      }));
    }
    codelistSelectItems.value = next;
  }

  async function refresh() {
    const mine = ++seq;
    const filters = buildFilters();
    if (!filters || Object.keys(filters).length === 0) {
      setMatchCounts({});
      return;
    }
    try {
      const result = await fetchContextualFilterOptions(filters);
      if (mine !== seq) return;
      const countsByName = {};
      for (const facet of Array.isArray(result?.filters) ? result.filters : []) {
        const name = String(facet?.component_name ?? '').trim();
        if (!name || !facet.contextual) continue;
        const m = new Map();
        for (const opt of Array.isArray(facet.options) ? facet.options : []) {
          m.set(String(opt?.code ?? ''), Number(opt?.match_count ?? 0));
        }
        countsByName[name] = m;
      }
      setMatchCounts(countsByName);
    } catch {
      if (mine === seq) setMatchCounts({});
    }
  }

  const debouncedRefresh = debounce(() => {
    void refresh();
  }, 250);

  watch(snapshot, () => {
    if (isReady()) debouncedRefresh();
  });

  onBeforeUnmount(() => {
    debouncedRefresh.cancel();
    seq++;
  });

  return { refresh, debouncedRefresh };
}
