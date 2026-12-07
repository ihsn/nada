<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once APPPATH . '/libraries/MY_REST_Controller.php';

/**
 * Public Timeseries API (read-only).
 *
 * Base: /api/timeseries — no auth required (see application/config/rest.php).
 *
 * Study data (catalogue dataset idno; must be published OR caller has dataset view access):
 *   GET .../data/{idno}/schema
 *   GET .../data/{idno}/export     — canonical JSON export (data_structure + components + codelist summary)
 *   GET .../data/{idno}/export-xml — SDMX-ML 2.1 Structure message (application/xml); ?include_codelists=0 for Ref-only stubs
 *   GET .../data/{idno}/count
 *   GET .../data/{idno} — d[role] / c[COMPONENT] / legacy; paging: offset (or skip), limit, sort (asc|desc), sort_by (optional API column: sid, period_start, period_end, reporting_year, reporting_freq, or DSD component name); result includes total, found, offset; row JSON strips internal fields and adds period_start / period_end (ISO 8601 UTC), reporting_year / reporting_freq from _ts_year / _ts_freq (see strip_public_observation_fields + append_public_observation_timeseries_fields).
 *   Time filters always use the standardized period (_ts_period_start / _ts_freq), never the raw time column:
 *   from/to select a range (YYYY inclusive, or YYYY-Qn / YYYY-MM bounds); d[time_period], c[TIME_COLUMN] and
 *   ?TIME_COLUMN= select exact periods (comma = OR; "2003" is the annual period only); unrecognized values → 400.
 *   sort_by=TIME_COLUMN sorts chronologically (same as period_start).
 *   GET .../data/{idno}/chart — same filters as data list (from/to, d[…], c[…]); optional limit (capped); returns chart-ready records (time_period, observation_value, series_key, plus series-dimension fields) aggregated server-side from Mongo rows (see Timeseries_mongo_model::build_catalog_chart_records). Metadata includes time_bounds (min/max time_period among returned chart rows).
 *   GET .../data/{idno}/schema — includes time_period_component and observation_value_component (DSD field names) when present.
 *
 *   Indicators with data access `data_na`: data, count, chart, table-export and filter-options return 403
 *   (DATA-NOT-AVAILABLE); schema, export, export-xml and notes stay available.
 *
 * Global data structures (same catalogue as admin, read-only):
 *   GET .../data-structures/by_idno/{idno}     ?with_components=1|0
 *   GET .../data-structures/by_identity/{name} ?agency=&version=&with_components=
 *   GET .../data-structures/versions/{name}    ?agency=
 *   GET .../data-structures/item/{id}         ?with_components=
 *
 * Global codelists (read-only):
 *   GET .../codelists/by_idno/{idno}
 *   GET .../codelists/by_name/{name}           ?agency=&version=
 *   GET .../codelists/item/{id}
 *   GET .../codelists/item/{id}/items — paging like data list: offset (or skip), limit, search; result items, limit, offset, total, found, codelist_id
 *
 * @see application/config/routes.php
 */
class Timeseries_public extends MY_REST_Controller {

	public function __construct()
	{
		parent::__construct();
		$this->load->model('Timeseries_mongo_model');
		$this->load->model('Timeseries_dsd_model');
		$this->load->model('Timeseries_value_count_model');
		$this->load->model('Dataset_model');
		$this->load->model('Data_structure_model');
		$this->load->model('Data_structure_component_model');
		$this->load->model('Codelist_model');
		$this->load->model('Codelist_item_model');
		$this->load->model('Codelist_group_model');
		$this->config->load('indicator_timeseries');
	}

	public function _auth_override_check()
	{
		return true;
	}

	// ---------------------------------------------------------------------
	// Study-scoped
	// ---------------------------------------------------------------------

	public function data_count_get($idno = null)
	{
		try {
			$ctx    = $this->_context_from_idno_public($idno);
			$this->_assert_indicator_data_available($ctx['sid']);
			$filter = $this->Timeseries_mongo_model->build_observation_query_filter(
				(int) $ctx['sid'],
				$ctx['components'],
				(array) $this->input->get()
			);
			$count  = $this->Timeseries_mongo_model->count_observations($ctx['dsd_id'], $filter);
			$this->set_response([
				'status' => 'success',
				'result' => ['count' => $count],
			], REST_Controller::HTTP_OK);
		} catch (Exception $e) {
			$this->_error_response($e);
		}
	}

	public function data_get($idno = null)
	{
		try {
			$ctx    = $this->_context_from_idno_public($idno);
			$this->_assert_indicator_data_available($ctx['sid']);
			$query  = (array) $this->input->get();
			$filter = $this->Timeseries_mongo_model->build_observation_query_filter(
				(int) $ctx['sid'],
				$ctx['components'],
				$query
			);
			$limit  = $this->_query_limit();
			$offset = Timeseries_mongo_model::parse_observation_list_offset($query);
			$dir    = $this->get('sort') === 'desc' ? -1 : 1;
			$sortBy = isset($query['sort_by']) ? trim((string) $query['sort_by']) : '';
			$sort   = $this->Timeseries_mongo_model->build_public_observations_list_sort(
				$sortBy !== '' ? $sortBy : null,
				$dir,
				$ctx['components']
			);
			$findOptions = [
				'limit' => $limit,
				'skip'  => $offset,
				'sort'  => $sort,
			];
			$hint = $this->Timeseries_mongo_model->public_observations_list_hint($ctx['dsd_id'], $filter, $sort, $offset);
			if ($hint !== null) {
				$findOptions['hint'] = $hint;
			}
			$rows = $this->Timeseries_mongo_model->find_observations($ctx['dsd_id'], $filter, $findOptions);
			$list  = $this->_bson_list_to_array($rows);
			$obs   = [];
			foreach ($list as $row) {
				$arr   = is_array($row) ? $row : [];
				$strip = $this->Timeseries_mongo_model->strip_public_observation_fields($arr);
				$obs[] = $this->Timeseries_mongo_model->append_public_observation_timeseries_fields($arr, $strip);
			}
			$total = $this->Timeseries_mongo_model->count_observations($ctx['dsd_id'], $filter);
			$found = count($obs);
			$this->set_response([
				'status' => 'success',
				'result' => [
					'data'         => $obs,
					'limit'        => $limit,
					'offset'       => $offset,
					'total'        => $total,
					'found'        => $found,
				],
			], REST_Controller::HTTP_OK);
		} catch (Exception $e) {
			$this->_error_response($e);
		}
	}

	/**
	 * Chart rows for catalog visualization (Metadata Editor–style records), aggregated on the server.
	 *
	 * GET .../data/{idno}/chart — query params match data list (from, to on reporting year _ts_year, d[…], c[…]); optional limit (capped by indicator_timeseries_chart_max_raw_rows).
	 */
	public function data_chart_get($idno = null)
	{
		try {
			$ctx    = $this->_context_from_idno_public($idno);
			$this->_assert_indicator_data_available($ctx['sid']);
			$query  = (array) $this->input->get();
			$filter = $this->Timeseries_mongo_model->build_observation_query_filter(
				(int) $ctx['sid'],
				$ctx['components'],
				$query
			);
			$maxRaw = $this->_query_chart_raw_limit();
			// One row past the cap tells whether the cap cut the data.
			$rows   = $this->Timeseries_mongo_model->find_observations($ctx['dsd_id'], $filter, [
				'limit' => $maxRaw + 1,
				'skip'  => 0,
				'sort'  => ['_ts_year' => 1, '_ts_period_start' => 1],
			]);
			$list      = $this->_bson_list_to_array($rows);
			$truncated = count($list) > $maxRaw;
			if ($truncated) {
				$list = array_slice($list, 0, $maxRaw);
			}
			$obs  = [];
			foreach ($list as $row) {
				$arr   = is_array($row) ? $row : [];
				$strip = $this->Timeseries_mongo_model->strip_public_observation_fields($arr);
				$obs[] = $this->Timeseries_mongo_model->append_public_observation_timeseries_fields($arr, $strip);
			}
			$this->load->library('Indicator_data_notes');
			$footnote_cols = Indicator_data_notes::footnote_column_names($ctx['components']);
			$study_notes   = $this->indicator_data_notes->get_notes((int) $ctx['sid']);
			// Scoped notes can explain a missing value: keep rows without a value until notes are matched.
			$has_scoped    = Indicator_data_notes::has_scoped($study_notes);
			$built         = $this->Timeseries_mongo_model->build_catalog_chart_records($obs, $ctx['components'], $footnote_cols, array(
				'key_columns'  => Indicator_data_notes::key_column_names($ctx['components']),
				'keep_missing' => $has_scoped,
			));
			$records       = isset($built['records']) && is_array($built['records']) ? $built['records'] : array();
			$scanned       = count($obs);

			$notes_missing = array();
			$view_notes    = array();
			$notes         = $this->indicator_data_notes->attach(
				$records, $study_notes, $ctx['components'], $has_scoped, $notes_missing, $view_notes
			);
			$time_bounds   = $this->_records_time_bounds($records);

			$this->set_response([
				'status' => 'success',
				'result' => [
					'records'     => $records,
					'notes'       => (object) $notes,
					'view_notes'  => $view_notes,
					'table_notes' => $this->indicator_data_notes->dataset_notes($study_notes),
					'metadata'    => [
						'source_rows_scanned' => $scanned,
						'chart_points'        => count($records),
						'raw_row_limit'       => $maxRaw,
						'truncated'           => $truncated,
						'time_bounds'         => $time_bounds,
						'footnote_columns'    => $footnote_cols,
						'notes_missing'       => $notes_missing,
					],
				],
			], REST_Controller::HTTP_OK);
		} catch (Exception $e) {
			$this->_error_response($e);
		}
	}

	/**
	 * Data notes of an indicator study.
	 *
	 * GET .../data/{idno}/notes
	 * Result: footnote_columns[] (data columns holding note IDs, several separated by ';') and notes[] in display
	 * order: { id, kind, note_idno, note, type, type_label, scope, dims, time_from, time_to }.
	 * kind: data (cells whose footnote column holds note_idno; id = note_idno), dataset (all data),
	 * scoped (rows matching dims and the time range); id is '#<n>' for dataset and scoped notes,
	 * the same key the chart endpoint uses.
	 */
	public function data_notes_get($idno = null)
	{
		try {
			$ctx = $this->_context_from_idno_public($idno);
			$this->load->library('Indicator_data_notes');
			$this->set_response([
				'status' => 'success',
				'result' => [
					'footnote_columns' => Indicator_data_notes::footnote_column_names($ctx['components']),
					'notes'            => $this->indicator_data_notes->list_notes(
						$this->indicator_data_notes->get_notes((int) $ctx['sid']),
						$ctx['components']
					),
				],
			], REST_Controller::HTTP_OK);
		} catch (Exception $e) {
			$this->_error_response($e);
		}
	}

	/**
	 * Earliest and latest time_period of chart records.
	 *
	 * @param array $records
	 * @return array{min: ?string, max: ?string}
	 */
	private function _records_time_bounds(array $records)
	{
		$min = null;
		$max = null;
		foreach ($records as $r) {
			$t = isset($r['time_period']) ? (string) $r['time_period'] : '';
			if ($t === '') {
				continue;
			}
			if ($min === null || strcmp($t, $min) < 0) {
				$min = $t;
			}
			if ($max === null || strcmp($t, $max) > 0) {
				$max = $t;
			}
		}
		return array('min' => $min, 'max' => $max);
	}

	/**
	 * Pivot-table HTML export.
	 *
	 * GET .../data/{idno}/table-export?format=html&table_rows=DIM1,DIM2&table_cols=_time_period&table_time_order=asc
	 * Filter params (from, to, d[…], c[…]) are forwarded to build_observation_query_filter unchanged.
	 */
	public function data_table_export_get($idno = null)
	{
		try {
			$ctx = $this->_context_from_idno_public($idno);
			$this->_assert_indicator_data_available($ctx['sid']);

			$dataset_title = '';
			$row = $this->Dataset_model->get_row((int) $ctx['sid']);
			if ($row && !empty($row['title'])) {
				$dataset_title = (string) $row['title'];
			}

			$this->load->library('Indicator_table_export');
			$this->indicator_table_export->export_and_stream(
				(int) $ctx['sid'],
				$ctx,
				(array) $this->input->get(),
				$ctx['idno'],
				$dataset_title
			);
		} catch (Exception $e) {
			$this->_error_response($e);
		}
	}

	public function data_schema_get($idno = null)
	{
		try {
			$ctx = $this->_context_from_idno_public($idno);
			$tpField = $this->Timeseries_mongo_model->get_component_name_for_column_type($ctx['components'], 'time_period');
			$ovField = $this->Timeseries_mongo_model->get_component_name_for_column_type($ctx['components'], 'observation_value');
			$yearBounds = $this->Timeseries_mongo_model->reporting_year_min_max_for_study(
				(int) $ctx['dsd_id'],
				(int) $ctx['sid'],
				$ctx['components']
			);
			// Default view (filters, time period, chart type, table layout): catalog settings, not metadata.
			$this->load->model('Study_presentation_model');
			$presentation = $this->Study_presentation_model->get_settings((int) $ctx['sid']);
			$this->set_response([
				'status' => 'success',
				'result' => [
					'sid'            => (int) $ctx['sid'],
					'idno'           => $ctx['idno'],
					'dsd_id'         => (int) $ctx['dsd_id'],
					'data_structure' => $ctx['structure'],
					'components'     => $ctx['components'],
					'collection'     => $this->Timeseries_mongo_model->get_collection_name((int) $ctx['dsd_id']),
					'time_period_component'     => $tpField,
					'observation_value_component' => $ovField,
					'reporting_year_bounds' => [
						'min' => $yearBounds['min'],
						'max' => $yearBounds['max'],
					],
					'data_presentation' => $presentation,
				],
			], REST_Controller::HTTP_OK);
		} catch (Exception $e) {
			$this->_error_response($e);
		}
	}

	/**
	 * GET .../data/{idno}/export-xml?include_codelists=1
	 *
	 * Returns an SDMX-ML 2.1 Structure message (application/xml download) for the
	 * dataset-linked DSD. include_codelists defaults to 1; pass 0 for Ref-only stubs.
	 */
	public function data_export_xml_get($idno = null)
	{
		try {
			$ctx              = $this->_context_from_idno_public($idno);
			$includeCodelists = $this->get('include_codelists') !== '0';
			$components       = isset($ctx['components']) && is_array($ctx['components']) ? $ctx['components'] : [];

			$this->load->library('Sdmx_structure_xml_export');
			$xml = $this->sdmx_structure_xml_export->build_xml(
				$ctx['structure'],
				$components,
				['include_codelists' => $includeCodelists]
			);

			$filename = preg_replace('/[^A-Za-z0-9._-]/', '_', $ctx['idno']) . '_dsd.xml';
			header('Content-Type: application/xml; charset=UTF-8');
			header('Content-Disposition: attachment; filename="' . $filename . '"');
			header('Cache-Control: no-cache, no-store');
			echo $xml;
			exit;
		} catch (Exception $e) {
			$this->_error_response($e);
		}
	}

	/**
	 * GET .../data/{idno}/export
	 *
	 * Returns a canonical DSD export payload for the dataset-linked structure:
	 * - data_structure: structure metadata
	 * - components: component rows with codelist summary attached (when present)
	 */
	public function data_export_get($idno = null)
	{
		try {
			$ctx = $this->_context_from_idno_public($idno);
			$components = isset($ctx['components']) && is_array($ctx['components']) ? $ctx['components'] : [];
			$exportPayload = $this->Timeseries_dsd_model->build_inline_dsd_export_from_structure_components(
				$ctx['structure'],
				$components
			);
			$this->set_response([
				'status' => 'success',
				'result' => [
					'export' => $exportPayload,
				],
			], REST_Controller::HTTP_OK);
		} catch (Exception $e) {
			$this->_error_response($e);
		}
	}

	/**
	 * GET .../data/{idno}/filter-options
	 *
	 * Returns observed-only code options per codelist-backed component.
	 * Options are ordered by codelist_item.sort_order (missing DB rows last), then label.
	 * Each option includes sort_order (int from codelist_item, or null if the observed code has no codelist row).
	 *
	 * With observation filters (from, to, d[…], c[…], as for GET .../data), the lists narrow to the
	 * selection: each filter gains `contextual`; when true, each option gains `match_count`, the
	 * observations with that code that match every other filter (its own selection is ignored).
	 * result.contextual = {applied, reason}; reason is disabled, too_large or timeout when some or
	 * all lists stayed static. See Timeseries_facet_counts.
	 */
	public function data_filter_options_get($idno = null)
	{
		try {
			$ctx = $this->_context_from_idno_public($idno);
			$this->_assert_indicator_data_available($ctx['sid']);
			$filters = $this->Timeseries_value_count_model->get_filter_options(
				(int) $ctx['sid'],
				(int) $ctx['dsd_id'],
				$ctx['components']
			);

			$result = [
				'sid' => (int) $ctx['sid'],
				'idno' => $ctx['idno'],
				'dsd_id' => (int) $ctx['dsd_id'],
				'filters' => $filters,
			];

			$query = (array) $this->input->get();
			$this->load->library('Timeseries_facet_counts');
			if (Timeseries_facet_counts::query_has_filters($query)) {
				$narrowed = $this->timeseries_facet_counts->apply(
					$filters,
					(int) $ctx['sid'],
					(int) $ctx['dsd_id'],
					$ctx['components'],
					$query
				);
				$result['filters'] = $narrowed['filters'];
				$result['contextual'] = $narrowed['contextual'];
			}

			$this->set_response([
				'status' => 'success',
				'result' => $result,
			], REST_Controller::HTTP_OK);
		} catch (Exception $e) {
			$this->_error_response($e);
		}
	}

	// ---------------------------------------------------------------------
	// Global data structures
	// ---------------------------------------------------------------------

	public function structure_by_idno_get($idno = null)
	{
		try {
			$idno = $idno !== null ? rawurldecode((string) $idno) : '';
			if ($idno === '') {
				$idno = (string) $this->get('idno');
			}
			$with = $this->get('with_components') !== '0' && $this->get('with_components') !== false;
			$row  = $this->Data_structure_model->get_structure_by_idno($idno);
			if (!$row) {
				$this->set_response(['status' => 'error', 'message' => 'Not found'], REST_Controller::HTTP_NOT_FOUND);
				return;
			}
			if ($with) {
				$row['components'] = $this->Data_structure_component_model->get_components_by_structure_id((int) $row['id']);
			}
			$this->set_response([
				'status' => 'success',
				'result' => ['data_structure' => $row],
			], REST_Controller::HTTP_OK);
		} catch (Exception $e) {
			$this->_error_response($e);
		}
	}

	public function structure_by_identity_get($name)
	{
		try {
			$agency  = $this->get('agency');
			$version = $this->get('version');
			$with    = $this->get('with_components') !== '0' && $this->get('with_components') !== false;
			$row     = $this->Data_structure_model->get_structure_by_identity($name, $agency ?: null, $version ?: null);
			if (!$row) {
				$this->set_response(['status' => 'error', 'message' => 'Not found'], REST_Controller::HTTP_NOT_FOUND);
				return;
			}
			if ($with) {
				$row['components'] = $this->Data_structure_component_model->get_components_by_structure_id((int) $row['id']);
			}
			$this->set_response([
				'status' => 'success',
				'result' => ['data_structure' => $row],
			], REST_Controller::HTTP_OK);
		} catch (Exception $e) {
			$this->_error_response($e);
		}
	}

	public function structure_versions_get($name)
	{
		try {
			$agency = $this->get('agency');
			$rows   = $this->Data_structure_model->get_structure_versions($name, $agency ?: null);
			$this->set_response([
				'status' => 'success',
				'result' => ['data_structures' => $rows],
			], REST_Controller::HTTP_OK);
		} catch (Exception $e) {
			$this->_error_response($e);
		}
	}

	public function structure_item_get($id)
	{
		try {
			$with = $this->get('with_components') !== '0' && $this->get('with_components') !== false;
			$row  = $this->Data_structure_model->get_structure_by_id((int) $id, $with);
			if (!$row) {
				$this->set_response(['status' => 'error', 'message' => 'Not found'], REST_Controller::HTTP_NOT_FOUND);
				return;
			}
			$this->set_response([
				'status' => 'success',
				'result' => ['data_structure' => $row],
			], REST_Controller::HTTP_OK);
		} catch (Exception $e) {
			$this->_error_response($e);
		}
	}

	// ---------------------------------------------------------------------
	// Global codelists
	// ---------------------------------------------------------------------

	public function codelist_by_idno_get($idno = null)
	{
		try {
			$idno = $idno !== null ? rawurldecode((string) $idno) : '';
			if ($idno === '') {
				$idno = (string) $this->get('idno');
			}
			$codelist = $this->Codelist_model->get_codelist_by_idno($idno);
			if (!$codelist) {
				$this->set_response(['status' => 'error', 'message' => 'Not found'], REST_Controller::HTTP_NOT_FOUND);
				return;
			}
			$id = (int) $codelist['id'];
			$codelist['items']  = $this->Codelist_item_model->get_items_by_codelist($id, true);
			$codelist['groups'] = $this->Codelist_group_model->get_groups_by_codelist($id, true);
			$this->set_response([
				'status' => 'success',
				'result' => ['codelist' => $codelist],
			], REST_Controller::HTTP_OK);
		} catch (Exception $e) {
			$this->_error_response($e);
		}
	}

	public function codelist_by_name_get($name)
	{
		try {
			$name    = rawurldecode((string) $name);
			$agency  = $this->get('agency');
			$version = $this->get('version');
			$codelist = $this->Codelist_model->get_codelist_by_name($name, $agency ?: null, $version ?: null);
			if (!$codelist) {
				$this->set_response(['status' => 'error', 'message' => 'Not found'], REST_Controller::HTTP_NOT_FOUND);
				return;
			}
			$id = (int) $codelist['id'];
			$codelist['items']  = $this->Codelist_item_model->get_items_by_codelist($id, true);
			$codelist['groups'] = $this->Codelist_group_model->get_groups_by_codelist($id, true);
			$this->set_response([
				'status' => 'success',
				'result' => ['codelist' => $codelist],
			], REST_Controller::HTTP_OK);
		} catch (Exception $e) {
			$this->_error_response($e);
		}
	}

	public function codelist_item_get($id)
	{
		try {
			$id = (int) $id;
			$codelist = $this->Codelist_model->get_codelist_by_id($id);
			if (!$codelist) {
				$this->set_response(['status' => 'error', 'message' => 'Not found'], REST_Controller::HTTP_NOT_FOUND);
				return;
			}
			$codelist['items']  = $this->Codelist_item_model->get_items_by_codelist($id, true);
			$codelist['groups'] = $this->Codelist_group_model->get_groups_by_codelist($id, true);
			$this->set_response([
				'status' => 'success',
				'result' => ['codelist' => $codelist],
			], REST_Controller::HTTP_OK);
		} catch (Exception $e) {
			$this->_error_response($e);
		}
	}

	/**
	 * Paginated items for a single codelist (anonymous-readable).
	 *
	 * Paging matches GET …/data/{idno}: offset (or skip), limit (same caps as indicator_timeseries_* config via _query_limit()).
	 *
	 * Query params:
	 *   offset | skip  int >= 0 (default 0)
	 *   limit           int    (default/max from config, same as data list)
	 *   search          string (optional substring match on code/title)
	 *
	 * Response (same shape as data list for paging fields):
	 *   { status, result: { codelist_id, items, limit, offset, total, found } }
	 */
	public function codelist_item_items_get($id)
	{
		try {
			$id = (int) $id;
			$codelist = $this->Codelist_model->get_codelist_by_id($id);
			if (!$codelist) {
				$this->set_response(['status' => 'error', 'message' => 'Not found'], REST_Controller::HTTP_NOT_FOUND);
				return;
			}
			$query  = (array) $this->input->get();
			$limit  = $this->_query_limit();
			// Keep in sync with Codelist_item_model::get_items_by_codelist_paged per_page cap (500).
			$limit  = min($limit, 500);
			$offset = Timeseries_mongo_model::parse_observation_list_offset($query);
			$search = trim((string) $this->get('search'));

			$page = $limit > 0 ? (int) floor($offset / $limit) + 1 : 1;

			$paged = $this->Codelist_item_model->get_items_by_codelist_paged($id, [
				'page'              => $page,
				'per_page'          => $limit,
				'search'            => $search,
				'with_translations' => false,
			]);

			$rows  = $paged['rows'] ?? [];
			$found = count($rows);

			$effectiveLimit = (int) ($paged['per_page'] ?? $limit);

			$this->set_response([
				'status' => 'success',
				'result' => [
					'codelist_id' => $id,
					'items'       => $rows,
					'limit'       => $effectiveLimit,
					'offset'      => $offset,
					'total'       => (int) ($paged['total'] ?? 0),
					'found'       => $found,
				],
			], REST_Controller::HTTP_OK);
		} catch (Exception $e) {
			$this->_error_response($e);
		}
	}

	// ---------------------------------------------------------------------
	// Internals
	// ---------------------------------------------------------------------

	/**
	 * Published catalogue studies are readable anonymously; unpublished require dataset view ACL.
	 */
	private function _assert_dataset_readable_for_public_api($sid)
	{
		$sid = (int) $sid;
		if ($this->Dataset_model->is_published($sid)) {
			return;
		}
		try {
			$this->has_dataset_access('view', $sid);
		} catch (Exception $e) {
			$m = $e->getMessage();
			if ($m === 'ACCESS-DENIED' || stripos($m, 'access denied') !== false) {
				throw new Exception('ACCESS-DENIED');
			}
			throw $e;
		}
	}

	/**
	 * Indicators with data access `data_na` publish metadata only: observation endpoints are blocked.
	 * Structure endpoints (schema, export, export-xml) and notes stay available.
	 */
	private function _assert_indicator_data_available($sid)
	{
		if ($this->Dataset_model->is_indicator_data_disabled((int) $sid)) {
			throw new Exception('DATA-NOT-AVAILABLE');
		}
	}

	/**
	 * @return array{sid:int,idno:string,dsd_id:int,structure:array,components:array}
	 */
	private function _context_from_idno_public($idno)
	{
		$idno = $idno !== null ? rawurldecode((string) $idno) : '';
		if ($idno === '') {
			throw new Exception('Indicator idno is required');
		}
		$sid = $this->get_sid_from_idno($idno);
		$this->_assert_dataset_readable_for_public_api($sid);
		$ctx = $this->Timeseries_dsd_model->resolve_dsd_for_sid((int) $sid);
		if ($ctx === null) {
			throw new Exception('No data structure linked for this indicator (set metadata.data_structure_reference to the global DSD idno)');
		}
		$row = $this->Dataset_model->get_row((int) $sid);
		$idno_out = $row && !empty($row['idno']) ? (string) $row['idno'] : (string) $idno;
		return [
			'sid'        => (int) $sid,
			'idno'       => $idno_out,
			'dsd_id'     => (int) $ctx['dsd_id'],
			'structure'  => $ctx['structure'],
			'components' => $ctx['components'],
		];
	}

	private function _query_limit()
	{
		$def = (int) $this->config->item('indicator_timeseries_default_page_size');
		$max = (int) $this->config->item('indicator_timeseries_max_page_size');
		if ($def < 1) {
			$def = 100;
		}
		if ($max < 1) {
			$max = 500;
		}
		$lim = $this->input->get('limit');
		if ($lim === null || $lim === '') {
			return $def;
		}
		$lim = (int) $lim;
		if ($lim < 1) {
			return $def;
		}
		return min($lim, $max);
	}

	/**
	 * Max Mongo documents to read for GET …/chart (optional request limit is capped).
	 *
	 * @return int
	 */
	private function _query_chart_raw_limit()
	{
		$max = (int) $this->config->item('indicator_timeseries_chart_max_raw_rows');
		if ($max < 1) {
			$max = 5000;
		}
		$lim = $this->input->get('limit');
		if ($lim === null || $lim === '') {
			return $max;
		}
		$lim = (int) $lim;
		if ($lim < 1) {
			return $max;
		}
		return min($lim, $max);
	}

	private function _bson_list_to_array(array $rows)
	{
		$out = [];
		foreach ($rows as $doc) {
			$out[] = json_decode(json_encode($doc), true);
		}
		return $out;
	}

	private function _error_response(Exception $e)
	{
		// connection/config details stay in the log, not in the public response
		if ($e->getCode() === Timeseries_mongo_model::ERR_NOT_CONFIGURED) {
			log_message('error', 'Timeseries_public MongoDB error: ' . $e->getMessage());
			$e = new Api_exception('The API is not available.', REST_Controller::HTTP_SERVICE_UNAVAILABLE);
		}
		elseif ($e->getMessage() === 'DATA-NOT-AVAILABLE') {
			$e = new Api_exception('Data is not available for this indicator.', REST_Controller::HTTP_FORBIDDEN, 'DATA-NOT-AVAILABLE');
		}

		// shared rules (MY_REST_Controller): MongoDB errors 503, IDNO-NOT-FOUND / "not found" 404, ACCESS-DENIED 403
		$this->api_error_response($e, 'timeseries_public', array(
			'status_word'  => 'error',
			'db_errors'    => 'unavailable',
			'legacy_codes' => true,
		));
	}
}
