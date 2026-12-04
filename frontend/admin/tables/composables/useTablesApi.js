import { ref } from 'vue';
import axios from 'axios';
import { useAppConfig } from '@/shared/composables/useAppConfig';
import { useResumableUpload } from '@/shared/composables/useResumableUpload';

export function useTablesApi() {
  const { apiBaseUrl, catalogApiBaseUrl, csrfToken, csrfTokenName } = useAppConfig();
  const resumable = useResumableUpload();
  const loading = ref(false);
  const error = ref(null);

  const base = () => (apiBaseUrl.value || '').replace(/\/$/, '');
  const catalogBase = () =>
    (catalogApiBaseUrl.value || apiBaseUrl.value?.replace(/\/api\/tables\/?$/, '/api/catalog') || '')
      .replace(/\/$/, '');

  function csrfHeaders() {
    const name = csrfTokenName.value || 'ncsrf';
    const tok = csrfToken.value || '';
    if (!tok) return {};
    return {
      [name]: tok,
      'X-CSRF-TOKEN': tok,
      'X-Requested-With': 'XMLHttpRequest',
    };
  }

  /** Message from axios error body (e.g. HTTP 400 JSON `{ message }`). */
  function apiErrorMessage(error, fallback = 'Request failed') {
    const data = error?.response?.data;
    if (data && typeof data === 'object' && data.message) {
      return String(data.message);
    }
    if (typeof data === 'string' && data.trim()) {
      return data.trim();
    }
    if (error?.message) {
      return error.message;
    }
    return fallback;
  }

  /**
   * Upload CSV/ZIP via resumable chunks, then register with tables upload endpoint.
   *
   * @param {string} dbId
   * @param {string} tableId
   * @param {File} file
   * @param {(ev: { loaded: number, total: number, chunkIndex?: number, totalChunks?: number, attempt?: number, maxAttempts?: number }) => void} [onProgress]
   * @param {{ uploadId?: string, onSession?: (ev: { upload_id: string }) => void }} [options]
   */
  async function uploadTableFile(dbId, tableId, file, onProgress, options = {}) {
    const completed = await resumable.uploadFile(file, {
      metadata: {
        source: 'tables',
        allowed_types: 'csv,zip,txt',
        db_id: dbId,
        table_id: tableId,
      },
      onProgress,
      uploadId: options.uploadId,
      onSession: options.onSession,
    });

    const { data } = await axios.post(
      `${base()}/upload/${dbId}/${tableId}`,
      { upload_id: completed.upload_id },
      {
        withCredentials: true,
        headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
      }
    );
    if (data.status !== 'success') {
      throw new Error(data.message || 'TABLE_UPLOAD_FAILED');
    }
    return data;
  }

  async function fetchTables({ limit = 15, offset = 0 } = {}) {
    loading.value = true;
    error.value = null;
    try {
      const { data } = await axios.get(base(), { params: { limit, offset } });
      if (data.status !== 'success') {
        throw new Error(data.message || 'Failed to load tables');
      }
      const tablesObj = data.tables || {};
      const tables = Object.values(tablesObj).map((table) => ({
        ...table,
        _id: table._id || table.table_id,
        table_key: table._id || table.table_id || `table_${Math.random()}`,
      }));
      return { tables, total: data.total || 0 };
    } catch (e) {
      error.value = e;
      throw e;
    } finally {
      loading.value = false;
    }
  }

  async function deleteTable(dbId, tableId, deleteDefinition = true) {
    const { data } = await axios.post(`${base()}/delete/${dbId}/${tableId}`, {
      delete_definition: deleteDefinition,
    });
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to delete table');
    }
    return data;
  }

  /** Server cache file counts for a table. */
  async function fetchTableCacheInfo(dbId, tableId) {
    const { data } = await axios.get(`${base()}/cache_info/${dbId}/${tableId}`);
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to load cache info');
    }
    return data.cache;
  }

  /** Clear the server-side API cache and export files for a table. */
  async function clearTableCache(dbId, tableId) {
    const { data } = await axios.post(`${base()}/cache_clear/${dbId}/${tableId}`);
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to clear the cache');
    }
    return data;
  }

  async function createTable(dbId, tableId, payload) {
    const { data } = await axios.post(`${base()}/create_table/${dbId}/${tableId}`, payload);
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to create table');
    }
    return data;
  }

  async function fetchTableInfo(dbId, tableId) {
    const { data } = await axios.get(`${base()}/info/${dbId}/${tableId}`);
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to load table info');
    }
    return data.result;
  }

  function storedCsvDownloadUrl(dbId, tableId) {
    return `${base()}/download/${dbId}/${tableId}`;
  }

  async function validateTable(dbId, tableId) {
    const { data } = await axios.get(`${base()}/validate/${dbId}/${tableId}`, {
      withCredentials: true,
      headers: csrfHeaders(),
    });
    if (data.status !== 'success') {
      throw new Error(data.message || 'Validation failed');
    }
    return data;
  }

  /**
   * Run chunked import until complete. @param {string} importPath e.g. `/import/db/t` or `/import/reload/db/t`
   */
  async function runImportChunks(dbId, tableId, importPath = 'import', { onProgress, shouldCancel } = {}) {
    const path = importPath.replace(/^\//, '');
    const url = `${base()}/${path}/${dbId}/${tableId}`;
    let hasMore = true;
    let lastResult = null;
    while (hasMore) {
      if (shouldCancel && shouldCancel()) {
        break;
      }
      let importResult;
      try {
        const { data } = await axios.post(
          url,
          { db_id: dbId, table_id: tableId },
          {
            withCredentials: true,
            headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
          }
        );
        importResult = data;
      } catch (e) {
        throw new Error(apiErrorMessage(e, 'Import failed'));
      }
      lastResult = importResult;
      if (importResult.status !== 'success') {
        throw new Error(importResult.message || 'Import failed');
      }
      const progress = importResult.progress || {};
      const terminal = ['completed', 'completed_with_errors', 'failed'].includes(progress.import_status);
      if (onProgress) {
        onProgress(importResult, progress);
      }
      hasMore = progress.has_more === true && !terminal;
      if (hasMore) {
        await new Promise((r) => setTimeout(r, 500));
      }
    }
    return lastResult;
  }

  /**
   * Last import progress (status only, nothing is imported). Returns null when the table has no stored CSV.
   */
  async function fetchImportStatus(dbId, tableId) {
    try {
      const { data } = await axios.post(
        `${base()}/import/${dbId}/${tableId}`,
        { status: true },
        {
          withCredentials: true,
          headers: { 'Content-Type': 'application/json', ...csrfHeaders() },
        }
      );
      return data.status === 'success' ? data.progress || null : null;
    } catch {
      return null;
    }
  }

  async function updateTableInfo(dbId, tableId, payload) {
    const { data } = await axios.put(`${base()}/update_table/${dbId}/${tableId}`, payload);
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to update table');
    }
    return data;
  }

  async function fetchFields(dbId, tableId) {
    const { data } = await axios.get(`${base()}/fields/${dbId}/${tableId}`);
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to load fields');
    }
    return data.fields || [];
  }

  async function fetchField(dbId, tableId, fieldName) {
    const { data } = await axios.get(`${base()}/field/${dbId}/${tableId}/${fieldName}`);
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to load field');
    }
    return data.field;
  }

  async function upsertField(dbId, tableId, fieldData) {
    const { data } = await axios.post(`${base()}/fields/${dbId}/${tableId}`, fieldData);
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to save field');
    }
    return data;
  }

  async function deleteField(dbId, tableId, fieldName) {
    const { data } = await axios.post(`${base()}/fields/${dbId}/${tableId}/${fieldName}/delete`);
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to delete field');
    }
    return data;
  }

  async function populateFields(dbId, tableId) {
    const { data } = await axios.post(`${base()}/fields/${dbId}/${tableId}/populate`);
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to populate schema');
    }
    return data;
  }

  async function syncFields(dbId, tableId) {
    const { data } = await axios.post(`${base()}/fields/${dbId}/${tableId}/sync`);
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to sync fields');
    }
    return data;
  }

  async function convertFieldTypes(dbId, tableId, payload) {
    const { data } = await axios.post(`${base()}/convert_field_types/${dbId}/${tableId}`, payload);
    if (data.status !== 'success' && data.status !== 'partial') {
      throw new Error(data.message || 'Failed to convert data types');
    }
    return data;
  }

  async function fetchIndexes(dbId, tableId) {
    const { data } = await axios.get(`${base()}/indexes/${dbId}/${tableId}`);
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to load indexes');
    }
    const result = data.result || {};
    return Object.keys(result).map((name) => ({ name, key: result[name] }));
  }

  async function createIndex(dbId, tableId, indexFields) {
    const { data } = await axios.post(`${base()}/indexes/${dbId}/${tableId}`, {
      index_fields: indexFields,
    });
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to create index');
    }
    return data;
  }

  async function createTextIndex(dbId, tableId, indexFields) {
    const { data } = await axios.post(`${base()}/text_index/${dbId}/${tableId}`, {
      index_fields: indexFields,
    });
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to create text index');
    }
    return data;
  }

  async function deleteIndex(dbId, tableId, indexName) {
    const { data } = await axios.post(`${base()}/indexes/${dbId}/${tableId}/${indexName}/delete`);
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to delete index');
    }
    return data;
  }

  async function deleteAllIndexes(dbId, tableId) {
    const { data } = await axios.post(`${base()}/indexes/${dbId}/${tableId}/all`);
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to delete all indexes');
    }
    return data;
  }

  async function applySavedIndexes(dbId, tableId, missingOnly = true) {
    const { data } = await axios.post(`${base()}/indexes/${dbId}/${tableId}/apply`, {
      missing_only: missingOnly,
    });
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to apply indexes');
    }
    return data;
  }

  async function syncIndexDefinitions(dbId, tableId) {
    const { data } = await axios.post(`${base()}/indexes/${dbId}/${tableId}/sync_definition`);
    if (data.status !== 'success') {
      throw new Error(data.message || 'Failed to sync index definitions');
    }
    return data;
  }

  async function fetchStudyLinks(dbId, tableId) {
    const { data } = await axios.get(`${base()}/${dbId}/${tableId}/studies`);
    if (data.status !== 'success') {
      throw new Error(data.error || 'Failed to load study links');
    }
    return data.studies || [];
  }

  async function searchCatalogStudies(query) {
    const { data } = await axios.get(`${catalogBase()}/search`, {
      params: { sk: query, ps: 20, page: 1 },
    });
    return data.result?.rows || [];
  }

  async function attachStudy(dbId, tableId, idno) {
    const { data } = await axios.post(`${base()}/attach_to_study`, {
      db_id: dbId,
      table_id: tableId,
      idno,
    });
    if (data.status !== 'success') {
      throw new Error(data.error || 'Failed to attach study');
    }
    return data;
  }

  async function detachStudy(dbId, tableId, sid) {
    const { data } = await axios.post(`${base()}/detach_from_study`, {
      db_id: dbId,
      table_id: tableId,
      sid,
    });
    if (data.status !== 'success') {
      throw new Error(data.error || 'Failed to detach study');
    }
    return data;
  }

  function apiUrl(table, endpoint) {
    const dbId = table.db_id || table.metadata?.db_id;
    const tableId =
      table.table_id ||
      table.metadata?.table_id ||
      (table._id ? String(table._id).replace(`table_${dbId}_`, '') : '');
    const urls = {
      info: `${base()}/info/${dbId}/${tableId}`,
      fields: `${base()}/fields/${dbId}/${tableId}`,
      data: `${base()}/data/${dbId}/${tableId}`,
    };
    return urls[endpoint] || '';
  }

  function exportDefinitionUrl(dbId, tableId) {
    return `${base()}/export_definition/${dbId}/${tableId}`;
  }

  function importErrorsUrl(dbId, tableId) {
    return `${base()}/import_errors/${dbId}/${tableId}`;
  }

  async function downloadImportErrors(dbId, tableId) {
    try {
      const response = await axios.get(importErrorsUrl(dbId, tableId), {
        responseType: 'blob',
        withCredentials: true,
        headers: csrfHeaders(),
      });
      const blob = new Blob([response.data], { type: 'application/x-ndjson' });
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = `${dbId}_${tableId}_import_errors.ndjson`;
      document.body.appendChild(a);
      a.click();
      a.remove();
      URL.revokeObjectURL(url);
    } catch (e) {
      const data = e.response?.data;
      if (data instanceof Blob) {
        const text = await data.text();
        try {
          const json = JSON.parse(text);
          throw new Error(json.message || 'Failed to download import errors');
        } catch (inner) {
          if (inner instanceof SyntaxError) {
            throw new Error('Failed to download import errors');
          }
          throw inner;
        }
      }
      throw e;
    }
  }

  return {
    loading,
    error,
    base,
    fetchTables,
    deleteTable,
    clearTableCache,
    fetchTableCacheInfo,
    createTable,
    fetchTableInfo,
    storedCsvDownloadUrl,
    validateTable,
    runImportChunks,
    fetchImportStatus,
    updateTableInfo,
    fetchFields,
    fetchField,
    upsertField,
    deleteField,
    populateFields,
    syncFields,
    convertFieldTypes,
    fetchIndexes,
    createIndex,
    createTextIndex,
    deleteIndex,
    deleteAllIndexes,
    applySavedIndexes,
    syncIndexDefinitions,
    fetchStudyLinks,
    searchCatalogStudies,
    attachStudy,
    detachStudy,
    apiUrl,
    exportDefinitionUrl,
    importErrorsUrl,
    downloadImportErrors,
    uploadTableFile,
    csrfHeaders,
  };
}
