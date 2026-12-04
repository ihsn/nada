import { ref } from 'vue';
import axios from 'axios';
import { useAppConfig } from '@/shared/composables/useAppConfig';
import { useI18n } from '@/shared/composables/useI18n';

export function useFacetsApi() {
  const { apiBaseUrl } = useAppConfig();
  const { t } = useI18n();
  const loading = ref(false);
  const error   = ref(null);

  function base() {
    return apiBaseUrl.value || '';
  }

  async function listFacets() {
    loading.value = true;
    error.value   = null;
    try {
      const { data } = await axios.get(base());
      if (data.status !== 'success') throw new Error(data.message || t('facets_err_load_facets', 'Failed to load facets'));
      return data.facets || [];
    } catch (e) {
      error.value = e;
      throw e;
    } finally {
      loading.value = false;
    }
  }

  async function getFacet(name) {
    loading.value = true;
    error.value   = null;
    try {
      const { data } = await axios.get(`${base()}get/${encodeURIComponent(name)}`);
      if (data.status !== 'success') throw new Error(data.message || t('facets_err_not_found', 'Facet not found'));
      return data.facet;
    } catch (e) {
      error.value = e;
      throw e;
    } finally {
      loading.value = false;
    }
  }

  async function saveFacet(payload) {
    loading.value = true;
    error.value   = null;
    try {
      const { data } = await axios.post(base(), payload);
      if (data.status !== 'success') throw new Error(data.message || t('facets_save_failed', 'Save failed.'));
      return data;
    } catch (e) {
      error.value = e;
      throw e;
    } finally {
      loading.value = false;
    }
  }

  async function deleteFacet(id) {
    loading.value = true;
    error.value   = null;
    try {
      const { data } = await axios.post(`${base()}delete/${id}`);
      if (data.status !== 'success') throw new Error(data.message || t('facets_err_delete', 'Delete failed'));
      return true;
    } catch (e) {
      error.value = e;
      throw e;
    } finally {
      loading.value = false;
    }
  }

  async function getOrdering() {
    loading.value = true;
    error.value   = null;
    try {
      const { data } = await axios.get(`${base()}ordering`);
      if (data.status !== 'success') throw new Error(data.message || t('facets_err_load_ordering', 'Failed to load ordering'));
      return { ordering: data.ordering, facets: data.facets };
    } catch (e) {
      error.value = e;
      throw e;
    } finally {
      loading.value = false;
    }
  }

  /** payload: { tabs: { all: [names], <type>: [names] | null (use the All list) } } */
  async function saveOrdering(payload) {
    loading.value = true;
    error.value   = null;
    try {
      const { data } = await axios.post(`${base()}reorder/`, payload);
      if (data.status !== 'success') throw new Error(data.message || t('facets_err_save_ordering', 'Save failed'));
      return true;
    } catch (e) {
      error.value = e;
      throw e;
    } finally {
      loading.value = false;
    }
  }

  async function getTerms(id) {
    loading.value = true;
    error.value   = null;
    try {
      const { data } = await axios.get(`${base()}terms/${id}`);
      if (data.status !== 'success') throw new Error(data.message || t('facets_err_load_terms', 'Failed to load terms'));
      return { facet: data.facet, terms: data.terms };
    } catch (e) {
      error.value = e;
      throw e;
    } finally {
      loading.value = false;
    }
  }

  async function getStats() {
    loading.value = true;
    error.value   = null;
    try {
      const { data } = await axios.get(`${base()}stats`);
      if (data.status !== 'success') throw new Error(data.message || t('facets_err_load_stats', 'Failed to load stats'));
      return { stats: data.stats, studiesCount: data.studies_count };
    } catch (e) {
      error.value = e;
      throw e;
    } finally {
      loading.value = false;
    }
  }

  async function reindex(startRow = 0, limit = 30, signal = null) {
    const { data } = await axios.post(`${base()}reindex/${startRow}/${limit}`, null, { signal });
    return data.result;
  }

  async function clearIndex() {
    await axios.post(`${base()}clear_index/`);
  }

  return {
    loading, error,
    listFacets, getFacet, saveFacet, deleteFacet,
    getOrdering, saveOrdering,
    getTerms,
    getStats, reindex, clearIndex,
  };
}
