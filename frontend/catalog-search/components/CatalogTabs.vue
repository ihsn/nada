<template>
  <div v-if="typeList.length" ref="outerRef" class="catalog-tabs-outer">
    <nav
      class="catalog-tabs-wrap"
      :aria-label="t('filter_by_type')"
    >
      <button
        type="button"
        class="catalog-tab"
        :class="{ 'catalog-tab--active': modelValue === '' }"
        @click="onTab('')"
      >
        {{ t('any') }}
        <span v-if="grandTotal !== null" class="tab-count">{{ grandTotal.toLocaleString() }}</span>
      </button>

      <button
        v-for="type in visibleTypes"
        :key="type.code"
        type="button"
        class="catalog-tab"
        :class="{ 'catalog-tab--active': modelValue === type.code }"
        @click="onTab(type.code)"
      >
        {{ type.label }}
        <span v-if="type.found != null" class="tab-count">
          {{ Number(type.found).toLocaleString() }}
        </span>
      </button>

      <v-menu
        v-if="overflowTypes.length"
        location="bottom start"
        transition="fade-transition"
      >
        <template #activator="{ props: menuProps }">
          <button
            v-bind="menuProps"
            type="button"
            class="catalog-tab catalog-tab--more"
          >
            {{ t('tab_more_types', 'More') }}
            <v-icon size="16" class="catalog-tab__chevron">$mdi-chevron-down</v-icon>
          </button>
        </template>
        <v-list density="compact" class="catalog-more-list pa-0">
          <v-list-item
            v-for="type in overflowTypes"
            :key="type.code"
            :active="modelValue === type.code"
            class="catalog-more-item"
            @click="onTab(type.code)"
          >
            <v-list-item-title class="d-flex align-center justify-space-between ga-2">
              <span>{{ type.label }}</span>
              <span
                v-if="type.found != null"
                class="catalog-more-count text-medium-emphasis"
              >
                {{ Number(type.found).toLocaleString() }}
              </span>
            </v-list-item-title>
          </v-list-item>
        </v-list>
      </v-menu>
    </nav>

    <!-- Off-screen sizing for responsive fold into "More". -->
    <div class="catalog-tabs-measure" aria-hidden="true">
      <button ref="measureAllRef" type="button" class="catalog-tab" tabindex="-1">
        {{ t('any') }}
        <span v-if="grandTotal !== null" class="tab-count">{{ grandTotal.toLocaleString() }}</span>
      </button>
      <button
        v-for="(type, index) in typeList"
        :key="'measure-' + type.code"
        :ref="(el) => setMeasureTypeRef(el, index)"
        type="button"
        class="catalog-tab"
        tabindex="-1"
      >
        {{ type.label }}
        <span v-if="type.found != null" class="tab-count">
          {{ Number(type.found).toLocaleString() }}
        </span>
      </button>
      <button ref="measureMoreRef" type="button" class="catalog-tab catalog-tab--more" tabindex="-1">
        {{ t('tab_more_types', 'More') }}
        <v-icon size="16" class="catalog-tab__chevron">$mdi-chevron-down</v-icon>
      </button>
    </div>
  </div>
</template>

<script setup>
import { computed, ref, watch, onMounted, onUnmounted, nextTick } from 'vue';
import { useI18n } from '@/shared/composables/useI18n';
import { catalogDatasetTypeLabel } from '../catalogDatasetTypeLabel';

defineOptions({ name: 'CatalogTabs' });

const props = defineProps({
  modelValue: { type: String, default: '' },
  tabs: { type: Object, default: null },
});
const emit = defineEmits(['update:modelValue', 'change']);

const { t } = useI18n();

const outerRef = ref(null);
const measureAllRef = ref(null);
const measureMoreRef = ref(null);
const measureTypeRefs = ref([]);

/**
 * Codes of type tabs shown in the main row (in display order), or null = show all.
 * When the active type would otherwise fold into "More", it is promoted into this row
 * so "More" stays available for the remaining types.
 */
const visibleCodes = ref(null);

const typeList = computed(() => {
  if (!props.tabs?.types) return [];
  const counts = props.tabs?.search_counts_by_type ?? null;
  // Drivers list only the types that have matches, so once a search returned counts a missing type means 0.
  // Only when there are no search counts at all (variable view) is the catalog-wide total shown instead.
  const hasSearchCounts = counts !== null && Object.keys(counts).length > 0;
  return Object.entries(props.tabs.types).map(([code, item]) => {
    const catalogTotal = typeof item === 'object' ? item.found : null;
    const searchCount = counts && Object.prototype.hasOwnProperty.call(counts, code)
      ? counts[code]
      : (hasSearchCounts ? 0 : null);
    return {
      code,
      label: catalogDatasetTypeLabel(
        t,
        code,
        typeof item === 'object' ? item.title : item
      ),
      found: searchCount != null ? searchCount : catalogTotal,
    };
  });
});

const visibleTypes = computed(() => {
  const list = typeList.value;
  if (!list.length || visibleCodes.value === null) return list;
  const set = new Set(visibleCodes.value);
  return list.filter((x) => set.has(x.code));
});

const overflowTypes = computed(() => {
  const list = typeList.value;
  if (!list.length || visibleCodes.value === null) return [];
  const set = new Set(visibleCodes.value);
  return list.filter((x) => !set.has(x.code));
});

const grandTotal = computed(() => {
  const counts = props.tabs?.search_counts_by_type;
  if (counts && typeof counts === 'object') {
    return Object.values(counts).reduce((sum, n) => sum + (Number(n) || 0), 0);
  }
  const types = props.tabs?.types;
  if (!types) return null;
  return Object.values(types).reduce((sum, item) => {
    const n = typeof item === 'object' ? Number(item.found) : 0;
    return sum + (isNaN(n) ? 0 : n);
  }, 0);
});

let resizeObserver = null;

function setMeasureTypeRef(el, index) {
  if (el) {
    measureTypeRefs.value[index] = el;
  }
}

function layoutTabs() {
  const outer = outerRef.value;
  const allEl = measureAllRef.value;
  const moreEl = measureMoreRef.value;
  if (!outer || !allEl || !moreEl) return;

  const containerWidth = outer.clientWidth;
  if (containerWidth <= 0) return;

  const allWidth = allEl.offsetWidth;
  const moreWidth = moreEl.offsetWidth;

  const list = typeList.value;
  const typeWidths = list.map((_, index) =>
    measureTypeRefs.value[index]?.offsetWidth ?? 0
  );
  const total = typeWidths.length;

  let visible = 0;
  let used = allWidth;

  for (let i = 0; i < total; i++) {
    const tabWidth = typeWidths[i];
    const hiddenAfter = total - (i + 1);
    const reserveMore = hiddenAfter > 0 ? moreWidth : 0;

    if (used + tabWidth + reserveMore <= containerWidth) {
      used += tabWidth;
      visible++;
    } else {
      break;
    }
  }

  if (visible >= total) {
    visibleCodes.value = null;
    return;
  }

  const activeIndex = list.findIndex((x) => x.code === props.modelValue);
  if (activeIndex < visible) {
    visibleCodes.value = list.slice(0, visible).map((x) => x.code);
    return;
  }

  // Active type would be hidden in "More": reserve room for it (and "More"),
  // then fill the rest of the row in order with the other types.
  const codes = new Set([list[activeIndex].code]);
  used = allWidth + typeWidths[activeIndex] + moreWidth;
  for (let i = 0; i < total; i++) {
    if (i === activeIndex) continue;
    if (used + typeWidths[i] > containerWidth) break;
    used += typeWidths[i];
    codes.add(list[i].code);
  }
  visibleCodes.value = list.filter((x) => codes.has(x.code)).map((x) => x.code);
}

function scheduleLayout() {
  nextTick(() => layoutTabs());
}

onMounted(() => {
  scheduleLayout();
  resizeObserver = new ResizeObserver(() => layoutTabs());
  if (outerRef.value) {
    resizeObserver.observe(outerRef.value);
  }
});

onUnmounted(() => {
  resizeObserver?.disconnect();
});

watch(typeList, () => {
  measureTypeRefs.value = [];
  scheduleLayout();
});

watch(grandTotal, scheduleLayout);
watch(() => props.modelValue, scheduleLayout);

function onTab(value) {
  emit('update:modelValue', value ?? '');
  emit('change');
}
</script>

<style scoped>
.catalog-tabs-outer {
  position: relative;
  width: 100%;
  min-width: 0;
  max-width: 100%;
  /* A white bar on the grey page, like the cards and the facet panel */
  border: 1px solid var(--catalog-border, #d0d5dd);
  background: var(--catalog-surface, #fff);
  border-radius: 10px;
  box-shadow: var(--catalog-shadow, 0 1px 3px rgba(15, 23, 42, 0.08));
  padding: 0 6px;
}

.catalog-tabs-wrap {
  display: flex;
  flex-wrap: nowrap;
  align-items: flex-end;
  width: 100%;
  overflow: hidden;
}

.catalog-tabs-measure {
  position: absolute;
  left: 0;
  top: 0;
  display: flex;
  flex-wrap: nowrap;
  align-items: flex-end;
  visibility: hidden;
  pointer-events: none;
  height: 0;
  overflow: hidden;
  white-space: nowrap;
}

.catalog-tab {
  display: inline-flex;
  align-items: center;
  flex-shrink: 0;
  min-height: 48px;
  padding: 0 16px;
  border: none;
  border-bottom: 3px solid transparent;
  background: transparent;
  font-size: var(--catalog-font-ui, 0.875rem);
  font-weight: 500;
  font-family: inherit;
  color: var(--catalog-text-muted, rgba(26, 35, 50, 0.68));
  cursor: pointer;
  border-radius: 0;
  text-transform: none;
  letter-spacing: 0.01em;
  white-space: nowrap;
}

.catalog-tab:hover {
  color: var(--catalog-link, #1565c0);
}

.catalog-tab--active {
  color: var(--catalog-link, #1565c0);
  font-weight: 600;
  border-bottom-color: var(--catalog-link, #1565c0);
}

.catalog-tab--more .catalog-tab__chevron {
  margin-left: 4px;
  opacity: 0.7;
}

.tab-count {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  background: #e8f0fb;
  color: #0f4f99;
  border-radius: 10px;
  font-size: var(--catalog-font-small, 0.75rem);
  font-weight: 600;
  padding: 1px 7px;
  margin-left: 6px;
  line-height: 18px;
}

.catalog-tab--active .tab-count {
  background: var(--catalog-link, #1565c0);
  color: #fff;
}

.catalog-more-list {
  min-width: 220px;
  max-height: 70vh;
  overflow-y: auto;
}

.catalog-more-count {
  font-size: var(--catalog-font-small, 0.75rem);
}
</style>
