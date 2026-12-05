<template>
  <v-card elevation="1">
    <button
      type="button"
      class="queue-header"
      :aria-expanded="open ? 'true' : 'false'"
      aria-controls="solr-queue-body"
      @click="open = !open"
    >
      <span class="solr-card-title queue-header-title"
        >Search index queue (NADA worker)</span
      >
      <span v-if="data" class="queue-header-summary text-body-2">
        <span
          class="solr-status-dot"
          :class="
            workerRunning ? 'solr-status-dot--ok' : 'solr-status-dot--err'
          "
        />
        {{ workerRunning ? "Worker running" : "Worker not running" }}
        <template v-if="Number(queue.pending) || Number(queue.failed)">
          · {{ fmt(queue.pending) }} waiting, {{ fmt(queue.failed) }} failed
        </template>
      </span>
      <v-icon
        :icon="open ? 'mdi-chevron-up' : 'mdi-chevron-down'"
        aria-hidden="true"
      />
    </button>
    <v-expand-transition>
      <div v-show="open" id="solr-queue-body">
        <v-divider />
        <v-card-text class="pa-5">
          <p class="text-body-2 text-medium-emphasis queue-desc">
            The NADA worker keeps the Solr index up to date from the search
            index queue: changes from edits first, then reindexes queued here.
            You can leave this page while it works.
          </p>

          <v-alert
            v-if="background.error"
            type="error"
            variant="tonal"
            density="compact"
            class="mb-4"
          >
            {{ background.error }}
          </v-alert>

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
          <template v-else-if="data">
            <div class="d-flex align-center flex-wrap ga-2 mb-2 text-body-2">
              <span
                class="solr-status-dot"
                :class="
                  workerRunning ? 'solr-status-dot--ok' : 'solr-status-dot--err'
                "
              />
              <span class="font-weight-medium">
                {{ workerRunning ? "Worker running" : "Worker not running" }}
              </span>
              <span
                v-if="worker && worker.heartbeat_at"
                class="text-medium-emphasis"
              >
                · last heartbeat {{ ago(worker.heartbeat_at) }}
                <template v-if="worker.host">on {{ worker.host }}</template>
              </span>
            </div>
            <v-alert
              v-if="!workerRunning"
              type="info"
              variant="tonal"
              density="comfortable"
              class="mb-4"
            >
              Queuing is available while the worker runs. Start it with
              <code>php index.php cli/worker run</code>, as a service (see
              install/WORKER_SERVICE.md). Without a worker, index from the
              browser (Index studies, Index variables, Index citations).
            </v-alert>
          </template>

          <v-alert
            v-if="data && data.index_engine !== 'solr'"
            type="info"
            variant="tonal"
            density="comfortable"
            class="mb-4"
          >
            The index engine (search_index_engine) is {{ data.index_engine }},
            not Solr: the queue is not processed for Solr.
          </v-alert>

          <!-- the queue -->
          <div v-if="data" class="queue-section">
            <div class="text-body-2 mb-1">
              Changes from edits are indexed
              <strong>{{
                data.processing === "worker"
                  ? "by the worker"
                  : "during the web request"
              }}</strong>
              <span class="text-medium-emphasis"
                >(search_index_processing)</span
              >
            </div>
            <div class="text-body-2 mb-3">
              <strong>{{ fmt(queue.live_pending) }}</strong> edits and
              <strong>{{ fmt(queue.sync_pending) }}</strong> reindex items
              waiting, <strong>{{ fmt(queue.failed) }}</strong> failed
              <span v-if="queue.oldest_pending_at" class="text-medium-emphasis">
                · oldest {{ ago(queue.oldest_pending_at) }}
              </span>
              <span
                v-if="queue.last_result_at && backgroundActive"
                class="text-medium-emphasis"
              >
                · last indexed {{ ago(queue.last_result_at) }}
              </span>
            </div>

            <v-row dense class="mb-1">
              <v-col cols="12" sm="6" md="4">
                <div class="solr-field">
                  <label class="solr-field-label" for="solr-queue-what"
                    >Reindex</label
                  >
                  <v-select
                    id="solr-queue-what"
                    v-model="choice"
                    :items="choices"
                    variant="outlined"
                    density="comfortable"
                    hide-details
                  />
                </div>
              </v-col>
            </v-row>
            <div class="d-flex flex-wrap ga-3 queue-actions">
              <v-btn
                color="primary"
                prepend-icon="mdi-playlist-plus"
                :disabled="!canQueue"
                :loading="background.busy === 'reindex'"
                @click="confirmOpen = true"
              >
                Queue full reindex
              </v-btn>
              <v-btn
                color="warning"
                variant="tonal"
                prepend-icon="mdi-cancel"
                :disabled="!backgroundActive || !!background.busy"
                :loading="background.busy === 'cancel'"
                @click="cancelReindex"
              >
                Cancel reindex
              </v-btn>
              <v-btn
                variant="tonal"
                prepend-icon="mdi-replay"
                :disabled="!queue.failed || !workerRunning || !!background.busy"
                :loading="background.busy === 'retry'"
                @click="retryFailedQueue"
              >
                Retry failed
              </v-btn>
            </div>
            <div class="text-caption text-medium-emphasis mt-2">
              A full reindex queues every study (with its variables) or
              citation. The worker indexes them in batches, after any edits.
              Cancel removes the reindex items not indexed yet; edits stay.
            </div>
          </div>

          <!-- the tracking: what search_index_state says against the catalog -->
          <div v-if="tracking" class="queue-section">
            <div class="text-body-2 font-weight-medium mb-2">
              Index tracking
            </div>
            <div class="text-body-2 mb-1">
              {{ fmt(tracking.indexed) }} recorded indexed<template
                v-if="tracking.failed"
              >
                , {{ fmt(tracking.failed) }} failed</template
              >
              <span v-if="tracking.tracked_since" class="text-medium-emphasis">
                · tracked since
                {{ new Date(tracking.tracked_since * 1000).toLocaleString() }}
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
              <span class="text-medium-emphasis"
                >(deleted from the catalog, still in the index)</span
              >
            </div>
            <v-btn
              size="small"
              variant="tonal"
              prepend-icon="mdi-sync"
              :disabled="!trackingWork || !workerRunning || !!background.busy"
              :loading="background.busy === 'sync'"
              @click="syncTracking"
            >
              Queue missing and stale
            </v-btn>
            <div class="text-caption text-medium-emphasis mt-2">
              Tracking starts afresh when the index engine changes. Indexing
              from the browser records what it indexes too, except a pass over
              the variables.
            </div>
          </div>
        </v-card-text>
      </div>
    </v-expand-transition>

    <v-dialog v-model="confirmOpen" max-width="480">
      <v-card>
        <v-card-title>Queue a full reindex?</v-card-title>
        <v-card-text class="text-body-2">
          {{ choiceLabel }}: every item is queued for the worker and indexed
          again. The index stays searchable meanwhile.
        </v-card-text>
        <v-card-actions>
          <v-spacer />
          <v-btn variant="text" @click="confirmOpen = false">Cancel</v-btn>
          <v-btn color="primary" variant="flat" @click="onQueue">Queue</v-btn>
        </v-card-actions>
      </v-card>
    </v-dialog>
  </v-card>
</template>

<script setup>
import { computed, ref } from "vue";
import { useSolrOps } from "../composables/useSolrOps.js";

defineOptions({ name: "SearchIndexQueuePanel" });

const {
  background,
  backgroundActive,
  queueReindex,
  cancelReindex,
  retryFailedQueue,
  syncTracking,
} = useSolrOps();

const choices = [
  { title: "Studies (with variables) and citations", value: "all" },
  { title: "Studies (with variables)", value: "studies" },
  { title: "Citations", value: "citations" },
];
const choice = ref("all");
const choiceLabel = computed(
  () => choices.find((c) => c.value === choice.value)?.title || "",
);
const confirmOpen = ref(false);
const open = ref(false);

const data = computed(() => background.data);
const queue = computed(() => data.value?.queue || {});
const worker = computed(() => data.value?.worker || null);
const workerRunning = computed(() => !!worker.value?.running);
const tracking = computed(() => data.value?.tracking || null);
// queuing only while a worker runs: otherwise nothing would process it
const canQueue = computed(
  () =>
    data.value?.index_engine === "solr" &&
    workerRunning.value &&
    !background.busy,
);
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

function onQueue() {
  confirmOpen.value = false;
  queueReindex(choice.value);
}

function fmt(n) {
  if (n === undefined || n === null || n === "") return "—";
  const num = Number(n);
  return Number.isFinite(num) ? num.toLocaleString() : String(n);
}

/** Time since a server time, against the server's clock (data.now). */
function ago(ts) {
  const now = Number(data.value?.now) || Math.floor(Date.now() / 1000);
  const s = Math.max(0, now - Number(ts));
  if (s < 60) return `${s} s ago`;
  if (s < 3600) return `${Math.floor(s / 60)} min ago`;
  if (s < 86400) return `${Math.floor(s / 3600)} h ago`;
  return new Date(Number(ts) * 1000).toLocaleString();
}
</script>

<style scoped>
.queue-header {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  width: 100%;
  padding-right: 1rem;
  text-align: left;
  background: none;
  border: 0;
  cursor: pointer;
  color: inherit;
}

.queue-header:focus-visible {
  outline: 2px solid rgb(var(--v-theme-primary));
  outline-offset: -2px;
}

.queue-header-title {
  flex: 1 1 auto;
}

.queue-header-summary {
  display: inline-flex;
  align-items: center;
  gap: 0.4rem;
  color: rgba(var(--v-theme-on-surface), 0.7);
}

.queue-desc {
  margin: 0 0 1.25rem;
  line-height: 1.5;
}

.queue-actions {
  margin-top: 0.75rem;
}

.queue-section {
  margin-top: 1.5rem;
  padding-top: 1.25rem;
  border-top: 1px solid rgba(var(--v-theme-on-surface), 0.08);
}
</style>
