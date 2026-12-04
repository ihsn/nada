<template>
  <div class="catalog-page-size">
    <span class="catalog-page-size__label">
      {{ t('select_number_of_records_per_page') }}:
    </span>
    <div class="catalog-page-size__options" role="group" :aria-label="t('select_number_of_records_per_page')">
      <button
        v-for="size in PAGE_SIZES"
        :key="size"
        type="button"
        class="catalog-page-size__btn"
        :class="{ 'catalog-page-size__btn--active': modelValue === size }"
        :aria-pressed="modelValue === size"
        @click="emit('update:modelValue', size)"
      >
        {{ size }}
      </button>
    </div>
  </div>
</template>

<script setup>
import { useI18n } from '@/shared/composables/useI18n';

defineOptions({ name: 'CatalogPageSizeSelect' });

defineProps({
  modelValue: { type: Number, required: true },
});

const emit = defineEmits(['update:modelValue']);

const { t } = useI18n();

const PAGE_SIZES = [15, 30, 50];
</script>

<style scoped>
.catalog-page-size {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 6px 10px;
  margin-top: 28px;
}

.catalog-page-size__label {
  font-size: var(--catalog-font-small, 0.8125rem);
  line-height: 1.4;
  color: var(--catalog-text-muted, rgba(26, 35, 50, 0.68));
}

.catalog-page-size__options {
  display: inline-flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 4px;
}

.catalog-page-size__btn {
  appearance: none;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  min-width: 1.875rem;
  padding: 5px 7px;
  border: 1px solid var(--catalog-border, #d0d5dd);
  border-radius: 4px;
  background: var(--catalog-surface, #fff);
  color: rgb(var(--v-theme-primary, 21, 101, 192));
  font-size: var(--catalog-font-small, 0.8125rem);
  font-weight: 500;
  line-height: 1;
  cursor: pointer;
  transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}

.catalog-page-size__btn:hover {
  background: var(--catalog-surface-subtle, #f6f8fa);
  border-color: rgba(15, 23, 42, 0.18);
}

.catalog-page-size__btn:focus-visible {
  outline: 2px solid rgb(var(--v-theme-primary, 21, 101, 192));
  outline-offset: 2px;
}

.catalog-page-size__btn--active {
  background: rgb(var(--v-theme-primary, 21, 101, 192));
  border-color: rgb(var(--v-theme-primary, 21, 101, 192));
  color: #fff;
  font-weight: 600;
}

.catalog-page-size__btn--active:hover {
  background: rgb(var(--v-theme-primary, 21, 101, 192));
  filter: brightness(0.95);
}
</style>
