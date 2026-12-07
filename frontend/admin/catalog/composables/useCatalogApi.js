import { ref } from 'vue';
import axios from 'axios';
import { useAppConfig } from '@/shared/composables/useAppConfig';

/**
 * Composable for admin catalog API: list/search via GET …/api/admin/catalog and filter_options.
 * Uses apiBaseUrl from app config; returns reactive state and fetch helpers.
 */
export function useCatalogApi() {
  const { apiBaseUrl, csrfToken, csrfTokenName } = useAppConfig();
  const loading = ref(false);
  const error = ref(null);

  function csrfHeaders(extra = {}) {
    const name = csrfTokenName.value || 'ncsrf';
    const tok = csrfToken.value || '';
    const headers = { ...extra };
    if (tok) {
      headers[name] = tok;
      headers['X-CSRF-TOKEN'] = tok;
      headers['X-Requested-With'] = 'XMLHttpRequest';
    }
    return headers;
  }

  async function search(params) {
    loading.value = true;
    error.value = null;
    try {
      const base = (apiBaseUrl.value || '').replace(/\/+$/, '');
      const { data } = await axios.get(base, { params });
      if (data.status !== 'success') throw new Error(data.message || 'Search failed');
      return data.result;
    } catch (e) {
      error.value = e;
      console.error('Catalog search error:', e);
      return { rows: [], total: 0, page: 1, page_size: 15 };
    } finally {
      loading.value = false;
    }
  }

  /**
   * @param {Object} [params] - optional query params, e.g. { owner_repo: 'repo-id' }
   */
  async function fetchFilterOptions(params = {}) {
    error.value = null;
    try {
      const base = apiBaseUrl.value || '';
      const { data } = await axios.get(`${base}filter_options`, { params });
      return {
        countries: data.countries || [],
        collections: data.collections || [],
        tags: data.tags || [],
        dataAccess: data.data_access || [],
        dataTypes: data.dataset_types || [],
      };
    } catch (e) {
      error.value = e;
      console.error('Filter options error:', e);
      return { countries: [], collections: [], tags: [], dataAccess: [], dataTypes: [] };
    }
  }

  /**
   * Update study options (e.g. published) via POST api/admin/catalog/options/{id}?id_format=id
   * @param {number|string} id - study id (surveys.id)
   * @param {Object} payload - e.g. { published: 0|1 }
   */
  async function updateOptions(id, payload) {
    if (id == null || id === '') throw new Error('id required');
    const base = apiBaseUrl.value || '';
    const url = `${base}options/${encodeURIComponent(String(id))}`;
    const { data } = await axios.post(url, payload, {
      params: { id_format: 'id' },
      headers: csrfHeaders({ 'Content-Type': 'application/json' }),
      withCredentials: true,
    });
    if (data.status !== 'success') throw new Error(data.message || 'Update failed');
    return data;
  }

  /**
   * Delete study by id via POST api/admin/catalog/delete/{id}?id_format=id
   * @param {number|string} id - study id (surveys.id)
   */
  async function deleteStudy(id) {
    if (id == null || id === '') throw new Error('id required');
    const base = apiBaseUrl.value || '';
    const url = `${base}delete/${encodeURIComponent(String(id))}`;
    const { data } = await axios.post(url, {}, {
      params: { id_format: 'id' },
      headers: csrfHeaders({ 'Content-Type': 'application/json' }),
      withCredentials: true,
    });
    if (data.status !== 'success') throw new Error(data.message || 'Delete failed');
    return data;
  }

  /**
   * @param {Object} params
   * @param {string} [params.owner_repo]
   * @param {number} [params.page]
   * @param {number} [params.ps]
   */
  async function fetchBatchStudiesPage(params = {}) {
    const base = apiBaseUrl.value || '';
    const { data } = await axios.get(`${base}batch_studies`, { params, withCredentials: true });
    if (data.status !== 'success') throw new Error(data.message || 'batch_studies failed');
    return data.result;
  }

  /**
   * Load all compact study rows for batch UIs (paginates until complete).
   */
  async function fetchAllBatchStudies(ownerRepo, opts = {}) {
    const ps = opts.ps ?? 500;
    const all = [];
    let page = 1;
    let total = null;
    while (true) {
      const params = { page, ps, dataset_types: 'survey' };
      if (ownerRepo && String(ownerRepo).trim() !== '') {
        params.owner_repo = ownerRepo;
      }
      const result = await fetchBatchStudiesPage(params);
      all.push(...(result.rows || []));
      if (!result.rows?.length || all.length >= result.total) break;
      page += 1;
    }
    return all;
  }

  /**
   * @param {string} repositoryid - ACL context (e.g. central)
   */
  async function fetchBatchImportFiles(repositoryid) {
    const base = apiBaseUrl.value || '';
    const { data } = await axios.get(`${base}batch_import_files`, {
      params: { repositoryid: repositoryid || 'central' },
      withCredentials: true,
    });
    if (data.status !== 'success') throw new Error(data.message || 'batch_import_files failed');
    return data;
  }

  /**
   * POST api/admin/catalog/batch_import (session auth; JSON body).
   * @param {AbortSignal} [reqConfig.signal] - cancel in-flight request
   */
  async function postBatchImportFile(fileIdB64, repositoryid, overwrite, reqConfig = {}) {
    const base = apiBaseUrl.value || '';
    const { data } = await axios.post(
      `${base}batch_import`,
      {
        id: fileIdB64,
        repositoryid,
        overwrite: !!overwrite,
      },
      {
        withCredentials: true,
        headers: { 'Content-Type': 'application/json' },
        signal: reqConfig.signal,
      }
    );
    return data;
  }

  /**
   * POST api/admin/catalog/batch_refresh/{sid}?id_format=id
   * @param {AbortSignal} [reqConfig.signal]
   */
  async function postRefreshStudy(sid, reqConfig = {}) {
    const base = apiBaseUrl.value || '';
    const url = `${base}batch_refresh/${encodeURIComponent(String(sid))}`;
    const { data } = await axios.post(url, {}, {
      params: { id_format: 'id' },
      withCredentials: true,
      headers: { 'Content-Type': 'application/json' },
      signal: reqConfig.signal,
    });
    return data;
  }

  /**
   * POST api/admin/catalog/batch_generate_ddi/{sid}?id_format=id
   * @param {AbortSignal} [reqConfig.signal]
   */
  async function fetchGenerateDdi(sid, reqConfig = {}) {
    const base = apiBaseUrl.value || '';
    const url = `${base}batch_generate_ddi/${encodeURIComponent(String(sid))}`;
    const { data } = await axios.post(url, {}, {
      params: { id_format: 'id' },
      withCredentials: true,
      headers: { 'Content-Type': 'application/json' },
      signal: reqConfig.signal,
    });
    return data;
  }

  /**
   * GET api/admin/catalog/list_collections
   * @returns {Promise<Array<{id:number|null, repositoryid:string, title:string}>>}
   */
  async function listCollections() {
    const base = apiBaseUrl.value || '';
    const { data } = await axios.get(`${base}list_collections`, { withCredentials: true });
    if (data.status !== 'success') throw new Error(data.message || 'list_collections failed');
    return data.collections || [];
  }

  /**
   * GET api/admin/catalog/featured_studies
   */
  async function listFeaturedStudies() {
    const base = apiBaseUrl.value || '';
    const { data } = await axios.get(`${base}featured_studies`, { withCredentials: true });
    if (data.status !== 'success') throw new Error(data.message || 'featured_studies failed');
    return data.studies || [];
  }

  /**
   * POST api/admin/catalog/{id}/transfer_ownership?id_format=id
   * @param {number|string} id - surveys.id
   * @param {string} repositoryid - target collection idno
   */
  async function transferOwnership(id, repositoryid) {
    if (id == null || id === '') throw new Error('id required');
    if (!repositoryid) throw new Error('repositoryid required');
    const base = apiBaseUrl.value || '';
    const url = `${base}${encodeURIComponent(String(id))}/transfer_ownership`;
    const { data } = await axios.post(
      url,
      { repositoryid },
      {
        params: { id_format: 'id' },
        withCredentials: true,
        headers: csrfHeaders({ 'Content-Type': 'application/json' }),
      }
    );
    if (data.status !== 'success') throw new Error(data.message || 'Transfer failed');
    return data;
  }

  /**
   * GET api/admin/catalog/{id}/collections?id_format=id
   * Returns { owner, linked } — owner collection idno and the other collections the study is linked to.
   * @param {number|string} id - surveys.id
   */
  async function getStudyCollections(id) {
    if (id == null || id === '') throw new Error('id required');
    const base = apiBaseUrl.value || '';
    const { data } = await axios.get(`${base}${encodeURIComponent(String(id))}/collections`, {
      params: { id_format: 'id' },
      withCredentials: true,
    });
    if (data.status !== 'success') throw new Error(data.message || 'Failed to load study collections');
    const rows = Array.isArray(data.datasets) ? data.datasets : [];
    const owner = String(rows[0]?.collection_owner || '').toLowerCase();
    const linked = [...new Set(
      rows
        .map((r) => String(r.linked_collection || '').toLowerCase())
        .filter((rid) => rid !== '' && rid !== owner)
    )];
    return { owner, linked };
  }

  /**
   * POST api/admin/catalog/{id}/collections?id_format=id
   * @param {number|string} id - surveys.id
   * @param {string[]} linkCollections - collection idnos
   * @param {'update'|'replace'} mode - update adds to existing links; replace sets the full list
   */
  async function setStudyCollections(id, linkCollections, mode = 'update') {
    if (id == null || id === '') throw new Error('id required');
    const base = apiBaseUrl.value || '';
    const { data } = await axios.post(
      `${base}${encodeURIComponent(String(id))}/collections`,
      { link_collections: linkCollections, mode },
      {
        params: { id_format: 'id' },
        withCredentials: true,
        headers: csrfHeaders({ 'Content-Type': 'application/json' }),
      }
    );
    if (data.status !== 'success') throw new Error(data.message || 'Failed to update study collections');
    return data;
  }

  return {
    loading,
    error,
    search,
    getStudyCollections,
    setStudyCollections,
    fetchFilterOptions,
    updateOptions,
    deleteStudy,
    fetchBatchStudiesPage,
    fetchAllBatchStudies,
    fetchBatchImportFiles,
    postBatchImportFile,
    postRefreshStudy,
    fetchGenerateDdi,
    listCollections,
    listFeaturedStudies,
    transferOwnership,
  };
}
