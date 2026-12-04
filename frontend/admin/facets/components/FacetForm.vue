<template>
  <div>
    <!-- Facet details -->
    <v-card elevation="1" class="mb-4">
      <v-card-title class="text-subtitle-1 font-weight-medium pa-4 pb-3">{{ t('facets_details', 'Facet Details') }}</v-card-title>
      <v-divider />
      <v-card-text class="pa-4">
        <v-alert v-if="system" type="info" variant="tonal" density="compact" class="mb-4">
          {{ t('facets_system_notice', 'This is a system facet. Only its title can be changed; its values come from NADA. Choose the catalog tabs it shows on under "Facets by data type".') }}
        </v-alert>
        <v-row>
          <v-col cols="12" md="3">
            <div class="field-group">
              <label class="field-label">{{ t('facets_name', 'Name') }} <span class="text-error">*</span></label>
              <v-text-field
                v-model="form.name"
                variant="outlined"
                density="compact"
                hide-details="auto"
                :placeholder="t('facets_name_placeholder', 'A short name with no spaces')"
                :hint="t('facets_name_hint', 'Used as the unique identifier')"
                persistent-hint
                :disabled="nameDisabled"
              />
            </div>
          </v-col>
          <v-col cols="12" md="5">
            <div class="field-group">
              <label class="field-label">{{ t('facets_field_title', 'Title') }} <span class="text-error">*</span></label>
              <v-text-field
                v-model="form.title"
                variant="outlined"
                density="compact"
                hide-details="auto"
                :placeholder="t('facets_title_placeholder', 'Display title')"
              />
            </div>
          </v-col>
          <v-col v-if="!system" cols="12" md="4">
            <div class="field-group">
              <label class="field-label">{{ t('facets_status', 'Status') }} <span class="text-error">*</span></label>
              <v-select
                v-model="form.enabled"
                variant="outlined"
                density="compact"
                hide-details="auto"
                :hint="t('facets_status_hint', 'Disabled: hidden on every catalog tab and not indexed')"
                persistent-hint
                :items="[{ title: t('facets_enabled', 'Enabled'), value: '1' }, { title: t('facets_disabled', 'Disabled'), value: '0' }]"
              />
            </div>
          </v-col>
        </v-row>
      </v-card-text>
    </v-card>

    <!-- Mappings -->
    <v-card v-if="!system" elevation="1">
      <v-card-title class="text-subtitle-1 font-weight-medium pa-4 pb-3">{{ t('facets_mappings', 'Mappings') }}</v-card-title>
      <v-divider />
      <v-data-table
        :headers="tableHeaders"
        :items="dataTypes"
        item-value="self"
        hide-default-footer
        :items-per-page="-1"
        class="elevation-0 mappings-table"
      >
        <template #item="{ item: dtype }">
          <tr>
            <td class="font-weight-medium">{{ typeLabels[dtype] || dtype }}</td>
            <td>
              <v-combobox
                v-model="form.options[dtype].field"
                :items="getFieldItems(dtype)"
                item-title="text"
                item-value="value"
                :return-object="false"
                variant="outlined"
                density="compact"
                hide-details
                clearable
                class="my-1"
                @update:model-value="fieldChanged(dtype, $event)"
              />
            </td>
            <td>
              <v-combobox
                v-model="form.options[dtype].subfield"
                :items="getSubfieldItems(dtype, form.options[dtype].field)"
                :disabled="!isSubfieldEnabled(dtype, form.options[dtype].field)"
                variant="outlined"
                density="compact"
                hide-details
                clearable
                :placeholder="isSubfieldEnabled(dtype, form.options[dtype].field) && !getSubfieldItems(dtype, form.options[dtype].field).length ? t('facets_custom_value', 'Custom value…') : ''"
                class="my-1"
              />
            </td>
            <td>
              <v-combobox
                v-if="isSubfieldEnabled(dtype, form.options[dtype].field)"
                v-model="form.options[dtype].filter"
                :items="getSubfieldItems(dtype, form.options[dtype].field)"
                variant="outlined"
                density="compact"
                hide-details
                clearable
                :placeholder="getSubfieldItems(dtype, form.options[dtype].field).length ? '' : t('facets_custom_value', 'Custom value…')"
                class="my-1"
              />
            </td>
            <td>
              <v-text-field
                v-if="isSubfieldEnabled(dtype, form.options[dtype].field)"
                v-model="form.options[dtype].filter_value"
                variant="outlined"
                density="compact"
                hide-details
                class="my-1"
              />
            </td>
          </tr>
        </template>
      </v-data-table>
    </v-card>
  </div>
</template>

<script setup>
import { inject } from 'vue';
import { APP_CONFIG_KEY } from '@/shared/composables/useAppConfig';
import { useI18n } from '@/shared/composables/useI18n';

const props = defineProps({
  form:         { type: Object,  required: true },
  nameDisabled: { type: Boolean, default: false },
  /** System (core) facet: only the title can be edited. */
  system:       { type: Boolean, default: false },
});

const { t } = useI18n();
const config    = inject(APP_CONFIG_KEY, window.APP_CONFIG || {});
const dataTypes = config.dataTypes || [];
const fields    = config.fields    || {};
const typeLabels = config.dataTypeLabels || {};

const tableHeaders = [
  { title: t('facets_col_data_type', 'Data Type'),       key: 'dtype',        sortable: false, width: 130 },
  { title: t('facets_col_field', 'Field'),               key: 'field',        sortable: false, minWidth: 200 },
  { title: t('facets_col_subfield', 'Subfield (composite types)'), key: 'subfield', sortable: false, minWidth: 180 },
  { title: t('facets_col_filter', 'Filter'),             key: 'filter',       sortable: false, minWidth: 180 },
  { title: t('facets_col_filter_value', 'Filter Value'), key: 'filter_value', sortable: false, minWidth: 160 },
];

function getFieldItems(dtype) {
  const typeFields = fields[dtype] || {};
  const items = [{ text: t('facets_select', '— Select —'), value: '' }];
  for (const [key, field] of Object.entries(typeFields)) {
    if (!field) continue;
    if (field.items)                  items.push({ text: key + ' *', value: key });
    else if (field.type === 'string') items.push({ text: key, value: key });
  }
  return items;
}

function resolveKey(k) {
  return (k && typeof k === 'object') ? k.value : k;
}

function getSubfields(dtype, fieldKey) {
  fieldKey = resolveKey(fieldKey);
  if (!fieldKey || typeof fieldKey !== 'string') return false;
  const f = (fields[dtype] || {})[fieldKey];
  if (!f || f.type !== 'array') return false;
  return (f.items && f.items.properties) || false;
}

function getSubfieldItems(dtype, fieldKey) {
  const props = getSubfields(dtype, fieldKey);
  return props ? Object.keys(props) : [];
}

function isSubfieldEnabled(dtype, fieldKey) {
  fieldKey = resolveKey(fieldKey);
  if (!fieldKey) return false;
  const f = (fields[dtype] || {})[fieldKey];
  if (!f) return true;
  return f.type === 'array';
}

function fieldChanged(dtype, fieldKey) {
  fieldKey = resolveKey(fieldKey);
  if (!fieldKey) { props.form.options[dtype].subfield = ''; return; }
  const f = (fields[dtype] || {})[fieldKey];
  if (f && f.type === 'array') {
    try {
      const keys = Object.keys(f.items.properties);
      props.form.options[dtype].subfield = keys.length ? keys[0] : '';
    } catch {
      props.form.options[dtype].subfield = '';
    }
  } else {
    props.form.options[dtype].subfield = '';
  }
}
</script>

<style scoped>
.field-group {
  margin-bottom: 4px;
}
.field-label {
  display: block;
  font-size: 0.8rem;
  font-weight: 600;
  color: rgba(0, 0, 0, 0.7);
  margin-bottom: 4px;
}
</style>
