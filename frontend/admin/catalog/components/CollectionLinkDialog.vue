<template>
  <v-dialog
    :model-value="modelValue"
    max-width="520"
    persistent
    @update:model-value="$emit('update:modelValue', $event)"
  >
    <v-card>
      <v-card-title class="text-h6 d-flex align-center justify-space-between">
        <span>{{ t('manage_study_collections', 'Add or remove from collection') }}</span>
        <v-btn icon variant="text" size="small" :disabled="saving" @click="close">
          <v-icon icon="mdi-close" />
        </v-btn>
      </v-card-title>
      <v-divider />
      <v-card-text class="px-6 py-5">
        <v-alert v-if="error" type="error" density="compact" class="mb-4" closable @click:close="error = ''">
          {{ error }}
        </v-alert>
        <v-radio-group v-model="mode" inline hide-details class="mb-4" :disabled="saving">
          <v-radio :label="t('add_to_collection', 'Add to collection')" value="add" />
          <v-radio :label="t('remove_study_from_collection', 'Remove from collection')" value="remove" />
        </v-radio-group>
        <div class="link-field mb-3">
          <div class="link-field-label">{{ t('collections', 'Collections') }}</div>
          <v-select
            v-model="repositoryids"
            multiple
            chips
            closable-chips
            :items="collectionItems"
            item-title="label"
            item-value="value"
            :loading="loadingCollections"
            :disabled="saving || loadingCollections"
            variant="outlined"
            density="compact"
            hide-details="auto"
          />
        </div>
        <p class="text-caption text-medium-emphasis mb-0">
          {{ t('collection_link_owner_note', 'This does not change the owner collection. Use Transfer owner for that.') }}
        </p>
      </v-card-text>
      <v-divider />
      <v-card-actions class="px-6 py-4">
        <v-spacer />
        <v-btn variant="text" :disabled="saving" @click="close">{{ t('cancel', 'Cancel') }}</v-btn>
        <v-btn color="primary" :loading="saving" :disabled="!repositoryids.length" @click="submit">
          {{ mode === 'remove' ? t('remove', 'Remove') : t('add', 'Add') }}
        </v-btn>
      </v-card-actions>
    </v-card>
  </v-dialog>
</template>

<script setup>
import { computed, ref, watch } from 'vue';
import { useI18n } from '@/shared/composables/useI18n';
import { useCatalogApi } from '../composables/useCatalogApi';

defineOptions({ name: 'CollectionLinkDialog' });

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  /** @type {{ id: number|string, title?: string }[]} */
  studies: { type: Array, default: () => [] },
});
const emit = defineEmits(['update:modelValue', 'done']);

const { t } = useI18n();
const { listCollections, getStudyCollections, setStudyCollections } = useCatalogApi();

const mode = ref('add');
const repositoryids = ref([]);
const collections = ref([]);
const loadingCollections = ref(false);
const saving = ref(false);
const error = ref('');

const collectionItems = computed(() =>
  collections.value.map((c) => ({
    value: c.repositoryid,
    label: `${c.title} (${String(c.repositoryid).toUpperCase()})`,
  }))
);

function close() {
  emit('update:modelValue', false);
}

async function loadCollections() {
  loadingCollections.value = true;
  error.value = '';
  try {
    collections.value = await listCollections();
  } catch (e) {
    error.value = e?.message || 'Failed to load collections';
    collections.value = [];
  } finally {
    loadingCollections.value = false;
  }
}

/**
 * Per study: read its current links, then add or remove the chosen collections.
 * The owner collection is never added as a link. A study with nothing to change is counted as skipped.
 */
async function submit() {
  if (!repositoryids.value.length || !props.studies.length) return;
  const targets = repositoryids.value.map((rid) => String(rid).toLowerCase());
  saving.value = true;
  error.value = '';
  let changed = 0;
  let skipped = 0;
  let failed = 0;
  try {
    for (const s of props.studies) {
      try {
        const { owner, linked } = await getStudyCollections(s.id);
        if (mode.value === 'add') {
          const toAdd = targets.filter((rid) => rid !== owner && !linked.includes(rid));
          if (!toAdd.length) {
            skipped += 1;
            continue;
          }
          await setStudyCollections(s.id, toAdd, 'update');
        } else {
          const remaining = linked.filter((rid) => !targets.includes(rid));
          if (remaining.length === linked.length) {
            skipped += 1;
            continue;
          }
          await setStudyCollections(s.id, remaining, 'replace');
        }
        changed += 1;
      } catch (e) {
        console.error('Collection update failed for id', s.id, e);
        failed += 1;
      }
    }
    if (failed > 0 && failed === props.studies.length) {
      error.value = t('collection_link_failed', 'Could not update collections for the selected studies.');
      return;
    }
    emit('done', { mode: mode.value, repositoryids: targets, changed, skipped, failed, total: props.studies.length });
    close();
  } finally {
    saving.value = false;
  }
}

watch(
  () => props.modelValue,
  (open) => {
    repositoryids.value = [];
    error.value = '';
    if (open) {
      mode.value = 'add';
      loadCollections();
    }
  }
);
</script>

<style scoped>
.link-field-label {
  font-size: 0.8125rem;
  font-weight: 600;
  margin-bottom: 6px;
  color: rgba(var(--v-theme-on-surface), 0.9);
}
</style>
