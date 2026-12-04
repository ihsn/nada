<template>
  <div class="empty-state text-center pa-12">
    <v-icon size="72" color="grey-lighten-2" class="mb-4">$mdi-text-search-variant</v-icon>
    <div class="text-h6 font-weight-medium mb-2">
      {{ t('no_records_found') }}
    </div>
    <div v-if="keyword" class="empty-state__hint mb-1">
      <strong>&ldquo;{{ keyword }}&rdquo;</strong>
    </div>
    <div class="empty-state__hint mb-6">
      {{ t('catalog_search_empty_hint') }}
    </div>
    <v-btn
      color="primary"
      variant="tonal"
      prepend-icon="$mdi-refresh"
      @click="emit('reset')"
    >
      {{ t('reset_search') }}
    </v-btn>
  </div>
</template>

<script setup>
import { useI18n } from '@/shared/composables/useI18n';

defineOptions({ name: 'CatalogResultsEmpty' });

defineProps({
  keyword: { type: String, default: '' },
});
const emit = defineEmits(['reset']);

const { t } = useI18n();
</script>

<style scoped>
.empty-state {
  border: 1px solid var(--catalog-border, #d0d5dd);
  border-radius: 10px;
  background: var(--catalog-surface, #fff);
}

.empty-state__hint {
  font-size: var(--catalog-font-body, 1rem);
  color: var(--catalog-text-muted, rgba(26, 35, 50, 0.68));
}
</style>
