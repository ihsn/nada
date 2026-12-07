<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/*
|--------------------------------------------------------------------------
| Indicator / SDMX-style timeseries observations (MongoDB)
|--------------------------------------------------------------------------
|
| Collections: {collection_prefix}{data_structure_id}, e.g. indicator_ts_42
|
*/
$config['indicator_timeseries_collection_prefix'] = 'indicator_ts_';
/** Rows buffered before Mongo flush during CSV import (and rehash); caps memory per batch. */
$config['indicator_timeseries_bulk_batch_size']     = 5000;
/** Max documents per insertMany; larger API/CSV batches are split automatically. */
$config['indicator_timeseries_max_bulk_insert']     = 5000;
$config['indicator_timeseries_key_hash_algorithm']  = 'sha256';
/** Prefix stored before hex digest, e.g. "sha256:" — empty string for raw hex */
$config['indicator_timeseries_key_hash_prefix']     = 'sha256:';

/** Default / max page size for GET data */
$config['indicator_timeseries_default_page_size'] = 100;
$config['indicator_timeseries_max_page_size']       = 500;

/** Max Mongo observation rows scanned for GET …/chart (server-side chart aggregation). */
$config['indicator_timeseries_chart_max_raw_rows'] = 5000;

/** Max observation rows in a pivot-table export (HTML/XLSX); the export says so when the selection has more. */
$config['indicator_timeseries_export_max_rows'] = 10000;

/*
| Filter lists that narrow to the current selection (GET …/filter-options with from/to/d[…]/c[…]).
| Each filter shows how many observations each code has given the other selections; codes with
| none are greyed out. Counts come from MongoDB, one grouping query per filter, so:
|   - indicators with more observations than max_rows keep the static lists (0 = no limit);
|   - max_time_ms is the total time allowed per request; filters not counted by then stay static;
|   - results are cached per indicator + selection for cache_ttl seconds, and dropped when the
|     indicator's data is re-imported.
*/
$config['indicator_timeseries_contextual_filters']             = true;
$config['indicator_timeseries_contextual_filters_max_rows']    = 1000000;
$config['indicator_timeseries_contextual_filters_max_time_ms'] = 1500;
$config['indicator_timeseries_contextual_filters_cache_ttl']   = 3600;

/*
|--------------------------------------------------------------------------
| CSV import → study folder + resources row
|--------------------------------------------------------------------------
|
| The import file is always copied to the survey catalogue folder as
| {surveys.id}_indicator_data.csv (see Dataset_model::get_indicator_timeseries_import_csv_filename).
| A resources row is also upserted so the file appears under microdata/downloads listings;
| resource_idno is fixed below; filename in resources matches the canonical CSV name.
|
| Legacy copies as {timeseries_csv_resource_idno}.csv are removed on DSD change / detach when present.
|
*/
$config['timeseries_csv_resource_idno']   = 'ts_csv_latest';
/** Bare dctype code: "dat/micro" (microdata) or "dat" (database). */
$config['timeseries_csv_resource_dctype'] = 'dat/micro';
