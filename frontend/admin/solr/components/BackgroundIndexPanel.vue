<template>
  <v-card elevation="1">
    <v-card-title class="solr-card-title">{{ title }}</v-card-title>
    <v-divider />
    <v-card-text class="pa-5">
      <p class="text-body-2 text-medium-emphasis bg-index-desc">
        The NADA worker indexes in the background: you can leave this page, and a restart of the
        worker continues where it stopped. Only one background run at a time.
      </p>

      <!-- the worker -->
      <v-alert
        v-if="data && !data.worker_tables"
        type="warning"
        variant="tonal"
        density="comfortable"
        class="mb-4"
      >
        The worker tables are missing. Run the migrations:
        <code>php index.php cli/migrate latest</code>
      </v-alert>
      <div v-else-if="data" class="d-flex align-center flex-wrap ga-2 mb-4 text-body-2">
        <span
          class="solr-status-dot"
          :class="workerRunning ? 'solr-status-dot--ok' : 'solr-status-dot--err'"
        />
        <span class="font-weight-medium">
          {{ workerRunning ? 'Worker running' : 'Worker not running' }}
        </span>
        <span v-if="worker && worker.heartbeat_at" class="text-medium-emphasis">
          · last heartbeat {{ ago(worker.heartbeat_at) }}
          <template v-if="worker.host">on {{ worker.host }}</template>
        </span>
      </div>
      <v-alert
        v-if="data && data.worker_tables && !workerRunning"
        type="info"
        variant="tonal"
        density="comfortable"
        class="mb-4"
      >
        A background run waits until the worker starts:
        <code>php index.php cli/worker run</code>, as a service (see install/WORKER_SERVICE.md).
      </v-alert>
      <v-alert v-if="background.error" type="error" variant="tonal" density="compact" class="mb-4">
        {{ background.error }}
      </v-alert>

      <!-- what to index -->
      <v-row v-if="!what" dense class="mb-1">
        <v-col cols="12" sm="6" md="4">
          <div class="solr-field">
            <label class="solr-field-label" for="solr-bg-what">Index</label>
            <v-select
              id="solr-bg-what"
              v-model="choice"
              :items="choices"
              variant="outlined"
              density="comfortable"
              hide-details
              :disabled="backgroundActive"
            />
          </div>
        </v-col>
      </v-row>

      <div class="d-flex flex-wrap ga-3 bg-index-actions">
        <v-btn
          color="primary"
          prepend-icon="mdi-cloud-upload-outline"
          :disabled="!canStart"
          :loading="background.busy === 'start'"
          @click="start"
        >
          Run in the background
        </v-btn>
        <v-btn
          color="warning"
          variant="tonal"
          prepend-icon="mdi-cancel"
          :disabled="!backgroundActive"
          :loading="background.busy === 'cancel'"
          @click="cancelBackground"
        >
          Cancel
        </v-btn>
      </div>
      <div v-if="startHint" class="text-caption text-medium-emphasis mt-2">{{ startHint }}</div>

      <!-- the newest run -->
      <div v-if="run" class="bg-index-run">
        <v-alert
          v-if="backgroundActive && !workerRunning"
          type="info"
          variant="tonal"
          density="compact"
          class="mb-3"
        >
          This run waits for the worker. Meanwhile you can still index from the browser; if you do,
          cancel this run, or it starts when the worker does.
        </v-alert>
        <div class="d-flex align-center flex-wrap ga-2 mb-3 text-body-2">
          <v-chip size="small" :color="statusColor" variant="tonal">{{ statusLabel }}</v-chip>
          <span class="font-weight-medium">{{ runLabel }}</span>
          <span class="text-medium-emphasis">· started {{ when(run.started_at) }}</span>
        </div>

        <div v-for="part in run.parts" :key="part" class="mb-3">
          <div class="d-flex justify-space-between text-body-2 mb-1">
            <span>
              {{ partLabel(part) }}
              <span v-if="part === run.part && backgroundActive" class="text-medium-emphasis">
                (now)
              </span>
            </span>
            <span class="solr-mono">
              {{ fmt(run.done?.[part]) }}
              <template v-if="run.totals?.[part] != null">/ {{ fmt(run.totals[part]) }}</template>
            </span>
          </div>
          <v-progress-linear
            :model-value="pct(part)"
            :indeterminate="part === run.part && run.status === 'running' && !run.totals?.[part]"
            height="8"
            rounded
            :color="run.status === 'failed' ? 'error' : 'primary'"
          />
        </div>

        <v-alert
          v-if="run.status === 'waiting'"
          type="warning"
          variant="tonal"
          density="compact"
          class="mt-2"
        >
          Try {{ run.attempts }} failed: {{ run.last_error }}. Tried again {{ when(run.run_after) }}.
        </v-alert>
        <v-alert
          v-else-if="run.status === 'failed'"
          type="error"
          variant="tonal"
          density="compact"
          class="mt-2"
        >
          {{ run.last_error || 'Failed.' }} Start it again to continue from the beginning.
        </v-alert>
        <v-alert
          v-else-if="run.status === 'finished'"
          type="success"
          variant="tonal"
          density="compact"
          class="mt-2"
        >
          Finished {{ when(run.updated_at) }}. Each part was committed.
        </v-alert>
      </div>

      <!-- the search index queue (changes from edits) -->
      <div v-if="showQueue && data" class="bg-index-run">
        <div class="text-body-2 font-weight-medium mb-2">Changes from edits (search index queue)</div>
        <div class="text-body-2 mb-1">
          Processing:
          <strong>{{ data.processing === 'worker' ? 'by the worker' : 'during the web request' }}</strong>
          <span v-if="data.index_engine !== 'solr'" class="text-medium-emphasis">
            (index engine {{ data.index_engine }}: not Solr)
          </span>
        </div>
        <div class="text-body-2 mb-3">
          {{ fmt(data.queue?.pending) }} waiting, {{ fmt(data.queue?.failed) }} failed
          <span v-if="data.queue?.oldest_pending_at" class="text-medium-emphasis">
            · oldest {{ ago(data.queue.oldest_pending_at) }}
          </span>
        </div>
        <v-btn
          size="small"
          variant="tonal"
          prepend-icon="mdi-replay"
          :disabled="!data.queue?.failed"
          :loading="background.busy === 'retry'"
          @click="retryFailedQueue"
        >
          Retry failed
        </v-btn>
      </div>

      <!-- the tracking: what search_index_state says against the catalog -->
      <div v-if="showQueue && tracking" class="bg-index-run">
        <div class="text-body-2 font-weight-medium mb-2">Index tracking</div>
        <div class="text-body-2 mb-1">
          {{ fmt(tracking.indexed) }} recorded indexed<template v-if="tracking.failed">
            , {{ fmt(tracking.failed) }} failed</template
          >
          <span v-if="tracking.tracked_since" class="text-medium-emphasis">
            · tracked since {{ new Date(tracking.tracked_since * 1000).toLocaleDateString() }}
          </span>
        </div>
        <div class="text-body-2 mb-1">
          Missing: {{ fmt(tracking.missing?.studies) }} studies,
          {{ fmt(tracking.missing?.citations) }} citations
          <span class="text-medium-emphasis">(not recorded indexed)</span>
        </div>
        <div class="text-body-2 mb-3">
          Stale: {{ fmt(tracking.stale?.studies) }} studies,
          {{ fmt(tracking.stale?.citations) }} citations
          <span class="text-medium-emphasis">(deleted from the catalog, still in the index)</span>
        </div>
        <v-btn
          size="small"
          variant="tonal"
          prepend-icon="mdi-sync"
          :disabled="!trackingWork || !workerRunning || backgroundActive"
          :loading="background.busy === 'sync'"
          @click="syncTracking"
        >
          Queue missing and stale
        </v-btn>
        <div class="text-caption text-medium-emphasis mt-2">
          A full run above records everything it indexes. Queue missing and stale sends only those
          to the worker<template v-if="!workerRunning"> (start the worker first)</template>.
        </div>
      </div>
    </v-card-text>
  </v-card>
</template>

<script setup>
import { computed, ref } from 'vue';
import { useSolrOps } from '../composables/useSolrOps.js';

defineOptions({ name: 'BackgroundIndexPanel' });

const props = defineProps({
  title: { type: String, default: 'In the background (NADA worker)' },
  /** studies | variables | citations | survey; empty: a choice, all by default */
  what: { type: String, default: '' },
  /** the study, for what = survey */
  sid: { type: [String, Number], default: '' },
  /** browser indexing is running on this page */
  browserRunning: { type: Boolean, default: false },
  showQueue: { type: Boolean, default: false },
});

const {
  background,
  backgroundActive,
  startBackground,
  cancelBackground,
  retryFailedQueue,
  syncTracking,
} = useSolrOps();

const choices = [
  { title: 'Studies, variables and citations', value: 'all' },
  { title: 'Studies', value: 'studies' },
  { title: 'Variables', value: 'variables' },
  { title: 'Citations', value: 'citations' },
];
const choice = ref('all');

const data = computed(() => background.data);
const worker = computed(() => data.value?.worker || null);
const workerRunning = computed(() => !!worker.value?.running);
const run = computed(() => data.value?.run || null);
const tracking = computed(() => data.value?.tracking || null);
const trackingWork = computed(() => {
  const t = tracking.value;
  if (!t) return false;
  return (
    Number(t.missing?.studies || 0) +
      Number(t.missing?.citations || 0) +
      Number(t.stale?.studies || 0) +
      Number(t.stale?.citations || 0) >
    0
  );
});

const sidValue = computed(() => String(props.sid ?? '').trim());
const canStart = computed(
  () =>
    !!data.value?.worker_tables &&
    !backgroundActive.value &&
    !props.browserRunning &&
    !background.busy &&
    (props.what !== 'survey' || /^\d+$/.test(sidValue.value))
);
const startHint = computed(() => {
  if (props.browserRunning) return 'Indexing from this browser is running: stop it first.';
  if (props.what === 'survey' && !/^\d+$/.test(sidValue.value)) {
    return 'Enter a survey id above to index that study and its variables in the background.';
  }
  return '';
});

const statusLabels = {
  pending: 'Waiting for the worker',
  running: 'Running',
  waiting: 'Waiting to try again',
  finished: 'Finished',
  failed: 'Failed',
  cancelled: 'Cancelled',
};
const statusLabel = computed(() => statusLabels[run.value?.status] || run.value?.status || '');
const statusColor = computed(
  () =>
    ({
      pending: 'info',
      running: 'primary',
      waiting: 'warning',
      finished: 'success',
      failed: 'error',
      cancelled: 'grey',
    })[run.value?.status] || 'grey'
);
const runLabel = computed(() => {
  const r = run.value;
  if (!r) return '';
  if (r.what === 'all') return 'Studies, variables and citations';
  if (r.what === 'survey') return `Study ${r.sid} and its variables`;
  return partLabel(r.what);
});

function partLabel(part) {
  if (part === 'survey') return `Study ${run.value?.sid ?? ''}`;
  return { studies: 'Studies', variables: 'Variables', citations: 'Citations' }[part] || part;
}

function pct(part) {
  const r = run.value;
  const total = Number(r?.totals?.[part]) || 0;
  const done = Number(r?.done?.[part]) || 0;
  if (r?.status === 'finished') return 100;
  if (!total) return 0;
  return Math.min(100, (done / total) * 100);
}

function start() {
  const what = props.what || choice.value;
  startBackground(what, what === 'survey' ? sidValue.value : null);
}

function fmt(n) {
  if (n === undefined || n === null || n === '') return '—';
  const num = Number(n);
  return Number.isFinite(num) ? num.toLocaleString() : String(n);
}

/** Seconds since a server time, against the server's clock (data.now). */
function ago(ts) {
  const now = Number(data.value?.now) || Math.floor(Date.now() / 1000);
  const s = Math.max(0, now - Number(ts));
  if (s < 60) return `${s} s ago`;
  if (s < 3600) return `${Math.floor(s / 60)} min ago`;
  if (s < 86400) return `${Math.floor(s / 3600)} h ago`;
  return new Date(Number(ts) * 1000).toLocaleString();
}

function when(ts) {
  if (!ts) return '';
  const now = Number(data.value?.now) || Math.floor(Date.now() / 1000);
  if (Number(ts) > now) return `in ${Math.max(1, Math.round((Number(ts) - now) / 60))} min`;
  return ago(ts);
}
</script>

<style scoped>
.bg-index-desc {
  margin: 0 0 1.25rem;
  line-height: 1.5;
}

.bg-index-actions {
  margin-top: 0.75rem;
}

.bg-index-run {
  margin-top: 1.5rem;
  padding-top: 1.25rem;
  border-top: 1px solid rgba(var(--v-theme-on-surface), 0.08);
}
</style>
