<template>
  <div class="sort-control d-flex align-center flex-shrink-0">
    <v-select
      :model-value="activeValue"
      :items="sortOptions"
      item-title="label"
      item-value="value"
      density="compact"
      variant="outlined"
      rounded="lg"
      hide-details
      menu-icon="$mdi-chevron-down"
      :aria-label="t('sort_by_label', 'Sort by')"
      class="sort-select"
      :menu-props="{ contentClass: 'sort-select-menu', offset: 4 }"
      @update:model-value="onSelect"
    />
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { useI18n } from '@/shared/composables/useI18n';
import {
  buildCatalogSortOptions,
  catalogSortSelectionKey,
  parseCatalogSortValue,
} from '../catalogSortOptions';

defineOptions({ name: 'CatalogSortSelect' });

const props = defineProps({
  query: { type: Object, required: true },
  /** The variable view's sorts (relevance, study title, variable name). */
  variables: { type: Boolean, default: false },
});
const emit = defineEmits(['sort']);

const { t } = useI18n();

const sortOptions = computed(() => buildCatalogSortOptions(t, { variables: props.variables }));

const activeValue = computed(() => {
  // a variable browse (no keyword) with no sort chosen is sorted by study title, not relevance
  const keywords = props.variables ? (props.query.vk || props.query.sk) : props.query.sk;
  if (props.variables && !props.query.sort_by && !keywords) {
    return catalogSortSelectionKey('title', 'asc');
  }
  return catalogSortSelectionKey(props.query.sort_by, props.query.sort_order);
});

function onSelect(composite) {
  const { sortBy, sortOrder } = parseCatalogSortValue(composite);
  emit('sort', sortBy, sortOrder);
}
</script>

<style scoped>
.sort-select {
  min-width: 180px;
}

/* White field with the same border, radius and height as the other toolbar controls */
.sort-select :deep(.v-field) {
  min-height: 36px;
  background: var(--catalog-surface, #fff);
  color: var(--catalog-text, #1a2332);
  box-shadow: var(--catalog-shadow, 0 1px 3px rgba(15, 23, 42, 0.08));
  cursor: pointer;
}

.sort-select :deep(.v-field__outline) {
  --v-field-border-opacity: 1;
  color: var(--catalog-border, #d0d5dd);
}

.sort-select:hover :deep(.v-field__outline) {
  color: var(--catalog-text-faint, #5b6473);
}

.sort-select :deep(.v-field--focused .v-field__outline) {
  color: var(--catalog-link, #1565c0);
}

.sort-select :deep(.v-field__input) {
  min-height: 36px;
  padding-top: 0;
  padding-bottom: 0;
  font-size: var(--catalog-font-ui, 0.9375rem);
}

.sort-select :deep(.v-select__selection-text) {
  font-size: var(--catalog-font-ui, 0.9375rem);
  font-weight: 600;
  color: var(--catalog-text, #1a2332);
}

.sort-select :deep(.v-field__append-inner .v-icon) {
  opacity: 1;
  color: var(--catalog-text-muted, #485262);
}

/* On phones the select takes the space and the label stays short */
@media (max-width: 599px) {
  .sort-select {
    min-width: 150px;
  }
}
</style>

<style>
/* The menu is teleported, so these styles are not scoped */
.sort-select-menu .v-list {
  padding: 4px;
  border: 1px solid var(--catalog-border, #d0d5dd);
  border-radius: 8px !important;
  box-shadow: 0 8px 24px rgba(15, 23, 42, 0.14) !important;
}

.sort-select-menu .v-list-item {
  min-height: 36px !important;
  padding: 4px 12px !important;
  border-radius: 6px !important;
}

.sort-select-menu .v-list-item-title {
  font-size: var(--catalog-font-ui, 0.9375rem) !important;
  line-height: 1.3;
  color: var(--catalog-text, #1a2332);
}

.sort-select-menu .v-list-item:hover > .v-list-item__overlay {
  opacity: 0.05;
}

/* The chosen sort: blue text on a light blue row, not Vuetify's faint primary overlay */
.sort-select-menu .v-list-item--active {
  background: #e8f0fb;
}

.sort-select-menu .v-list-item--active > .v-list-item__overlay {
  opacity: 0 !important;
}

.sort-select-menu .v-list-item--active .v-list-item-title {
  color: var(--catalog-link, #1565c0);
  font-weight: 600;
}
</style>
