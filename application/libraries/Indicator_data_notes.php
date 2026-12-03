<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once APPPATH . 'libraries/Indicator_notes_service.php';

/**
 * Data notes on indicator charts, tables and the notes API (notes from table indicator_notes, published from
 * the Metadata Editor; see Indicator_notes_service for the three kinds of note).
 *
 * - Cell notes: footnote columns (DSD component metadata.display_role = footnote) hold note IDs, several
 *   separated by ';'. Chart records carry them as notes[COLUMN] = [note_idno…].
 * - Scoped notes matching a record: notes._matched = ['#<id>'…]. A scoped note matching every record of a
 *   view is listed once in view_notes instead.
 * - Notes on all data (dataset notes) are listed under every view (table_notes).
 *
 * The chart response mirrors the editor's (Indicator_dsd_model::attach_chart_notes): dictionary keys are
 * note_idno for cell notes and '#<id>' for scoped notes; entries are { note, type, type_label, scope }.
 */
class Indicator_data_notes {

	const ID_SEPARATOR = ';';

	/** Key of record notes holding the scoped notes that match the record. */
	const MATCHED_KEY = '_matched';

	/** Note type codelist (optional; agency NADA). */
	const TYPE_CODELIST_AGENCY = 'NADA';

	/** @var CI_Controller */
	protected $ci;

	/** @var array|null code => label */
	protected $type_labels = null;

	public function __construct()
	{
		$this->ci =& get_instance();
	}

	/* ------------------------------------------------------------------ */
	/* Footnote columns                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Split a footnote cell into unique, trimmed note IDs (order kept).
	 *
	 * @param mixed $value
	 * @return string[]
	 */
	public static function split_ids($value)
	{
		if ($value === null || is_array($value) || is_object($value)) {
			return array();
		}
		$out = array();
		foreach (explode(self::ID_SEPARATOR, (string) $value) as $part) {
			$id = trim($part);
			if ($id !== '' && !in_array($id, $out, true)) {
				$out[] = $id;
			}
		}
		return $out;
	}

	/**
	 * Names of DSD components marked as footnote columns.
	 *
	 * @param array $components data_structure_components rows (metadata as array or JSON string)
	 * @return string[]
	 */
	public static function footnote_column_names(array $components)
	{
		$names = array();
		foreach ($components as $c) {
			if (!is_array($c) || empty($c['name'])) {
				continue;
			}
			$meta = isset($c['metadata']) ? $c['metadata'] : null;
			if (is_string($meta) && $meta !== '') {
				$meta = json_decode($meta, true);
			}
			$role = is_array($meta) && isset($meta['display_role']) ? strtolower(trim((string) $meta['display_role'])) : '';
			if ($role === 'footnote') {
				$names[] = (string) $c['name'];
			}
		}
		return $names;
	}

	/**
	 * Notes per footnote column for one observation: { column => ids[] } (non-empty columns only).
	 *
	 * @param array    $row
	 * @param string[] $footnote_columns
	 * @return array
	 */
	public static function row_notes(array $row, array $footnote_columns)
	{
		$out = array();
		foreach ($footnote_columns as $col) {
			if (!array_key_exists($col, $row)) {
				continue;
			}
			$ids = self::split_ids($row[$col]);
			if (!empty($ids)) {
				$out[$col] = $ids;
			}
		}
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Notes of a study                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * @param int $sid
	 * @return array rows from indicator_notes (dims decoded)
	 */
	public function get_notes($sid)
	{
		$this->ci->load->model('Indicator_notes_model');
		return $this->ci->Indicator_notes_model->get_all((int) $sid);
	}

	/** True when any note is scoped (rows must then be matched, including rows without a value). */
	public static function has_scoped(array $notes)
	{
		foreach ($notes as $n) {
			if (Indicator_notes_service::kind_of($n) === Indicator_notes_service::KIND_SCOPED) {
				return true;
			}
		}
		return false;
	}

	/** Names of the columns scoped notes can use (for build_catalog_chart_records key_columns). */
	public static function key_column_names(array $components)
	{
		$out = array();
		foreach (Indicator_notes_service::key_columns_from_components($components) as $info) {
			$out[] = $info['name'];
		}
		return $out;
	}

	/**
	 * Attach notes to chart records and return the dictionary of the notes used.
	 *
	 * Records come from Timeseries_mongo_model::build_catalog_chart_records with key_columns set: `notes` holds the
	 * footnote IDs, `_dims` / `_range` are used for matching and removed here.
	 * - Scoped notes matching a record: notes._matched = ['#<id>'…].
	 * - A scoped note that matches every record (and there is more than one) goes to $view_notes instead.
	 * - With $drop_unnoted_missing, records without a value and without any note are removed.
	 *
	 * @param array $records    modified in place (re-indexed)
	 * @param array $notes      get_notes()
	 * @param array $components data_structure_components rows (labels for scope descriptions)
	 * @param bool  $drop_unnoted_missing
	 * @param array $missing    set: note IDs used in the data without a note
	 * @param array $view_notes set: [ { id, note, type, type_label, scope } ]
	 * @return array dictionary key => { note, type, type_label, scope }
	 */
	public function attach(array &$records, array $notes, array $components, $drop_unnoted_missing, &$missing, &$view_notes)
	{
		$missing = array();
		$view_notes = array();

		$by_idno = array();
		$by_id = array();
		foreach ($notes as $n) {
			$by_id[(int) $n['id']] = $n;
			if (Indicator_notes_service::kind_of($n) === Indicator_notes_service::KIND_DATA && $n['note_idno'] !== null) {
				$by_idno[(string) $n['note_idno']] = $n;
			}
		}
		$matcher = Indicator_notes_service::build_matcher($notes);

		$used_idno = array();
		$kept = array();
		$match_count = array();
		foreach ($records as $rec) {
			$dims = isset($rec['_dims']) && is_array($rec['_dims']) ? $rec['_dims'] : array();
			$range = isset($rec['_range']) ? $rec['_range'] : null;
			unset($rec['_dims'], $rec['_range']);

			if (!empty($rec['notes'])) {
				foreach ($rec['notes'] as $ids) {
					foreach ((array) $ids as $id) {
						$used_idno[(string) $id] = true;
					}
				}
			}
			$matched = !empty($matcher) ? Indicator_notes_service::match_row($matcher, $dims, $range) : array();
			$no_value = !isset($rec['observation_value']) || $rec['observation_value'] === null || $rec['observation_value'] === '';
			if ($drop_unnoted_missing && $no_value && empty($rec['notes']) && empty($matched)) {
				continue;
			}
			foreach ($matched as $id) {
				$match_count[$id] = isset($match_count[$id]) ? $match_count[$id] + 1 : 1;
			}
			$rec['_matched_ids'] = $matched;
			$kept[] = $rec;
		}

		// Scoped notes that cover every record are listed once for the view instead of marking every cell.
		$n_records = count($kept);
		$whole_view = array();
		foreach ($match_count as $id => $count) {
			if ($n_records > 1 && $count === $n_records) {
				$whole_view[$id] = true;
			}
		}

		$columns = empty($match_count) ? array() : $this->scope_columns($components, $notes);
		$dictionary = array();
		foreach ($kept as $i => $rec) {
			$keys = array();
			foreach ($rec['_matched_ids'] as $id) {
				if (isset($whole_view[$id])) {
					continue;
				}
				$keys[] = '#' . $id;
				if (!isset($dictionary['#' . $id])) {
					$dictionary['#' . $id] = $this->entry($by_id[$id], $columns);
				}
			}
			unset($kept[$i]['_matched_ids']);
			if (!empty($keys)) {
				if (!isset($kept[$i]['notes'])) {
					$kept[$i]['notes'] = array();
				}
				$kept[$i]['notes'][self::MATCHED_KEY] = $keys;
			}
		}
		foreach ($notes as $n) {
			if (isset($whole_view[(int) $n['id']])) {
				$view_notes[] = array_merge(array('id' => '#' . $n['id']), $this->entry($n, $columns));
			}
		}
		foreach (array_keys($used_idno) as $idno) {
			$idno = (string) $idno;
			if (isset($by_idno[$idno])) {
				$dictionary[$idno] = $this->entry($by_idno[$idno], $columns);
			} else {
				$missing[] = $idno;
			}
		}

		$records = $kept;
		return $dictionary;
	}

	/**
	 * Notes on all data (shown under every chart and table): [ { id, note, type, type_label } ].
	 *
	 * @param array $notes get_notes()
	 * @return array
	 */
	public function dataset_notes(array $notes)
	{
		$out = array();
		foreach ($notes as $n) {
			if (Indicator_notes_service::kind_of($n) !== Indicator_notes_service::KIND_DATASET) {
				continue;
			}
			$type = Indicator_notes_service::normalize_type($n['type']);
			$out[] = array(
				'id' => '#' . $n['id'],
				'note' => (string) $n['note'],
				'type' => $type,
				'type_label' => $this->type_label($type),
			);
		}
		return $out;
	}

	/**
	 * All notes of a study for the public notes API, in display order.
	 *
	 * @param array $notes      get_notes()
	 * @param array $components data_structure_components rows
	 * @return array [ { id, kind, note_idno, note, type, type_label, scope, dims, time_from, time_to } ]
	 */
	public function list_notes(array $notes, array $components)
	{
		$columns = $this->scope_columns($components, $notes);
		$out = array();
		foreach ($notes as $n) {
			$kind = Indicator_notes_service::kind_of($n);
			$out[] = array_merge(
				array(
					'id' => $kind === Indicator_notes_service::KIND_DATA ? (string) $n['note_idno'] : '#' . $n['id'],
					'kind' => $kind,
					'note_idno' => $n['note_idno'],
				),
				$this->entry($n, $columns),
				array(
					'dims' => is_array($n['dims']) ? (object) $n['dims'] : null,
					'time_from' => $n['time_from'],
					'time_to' => $n['time_to'],
				)
			);
		}
		return $out;
	}

	/** Dictionary entry for a note. */
	protected function entry(array $n, array $columns)
	{
		$type = Indicator_notes_service::normalize_type($n['type']);
		return array(
			'note' => (string) $n['note'],
			'type' => $type,
			'type_label' => $this->type_label($type),
			'scope' => Indicator_notes_service::describe_scope($n, $columns),
		);
	}

	/**
	 * Key columns with the labels of the codes that scoped notes use (for scope descriptions).
	 *
	 * @param array $components
	 * @param array $notes
	 * @return array see Indicator_notes_service::key_columns_from_components()
	 */
	protected function scope_columns(array $components, array $notes)
	{
		$columns = Indicator_notes_service::key_columns_from_components($components);
		$codes_by_col = array();
		foreach ($notes as $n) {
			if (Indicator_notes_service::kind_of($n) !== Indicator_notes_service::KIND_SCOPED) {
				continue;
			}
			foreach ($n['dims'] as $col => $codes) {
				foreach ((array) $codes as $code) {
					$codes_by_col[strtoupper($col)][(string) $code] = true;
				}
			}
		}
		if (empty($codes_by_col)) {
			return $columns;
		}
		$codelist_by_col = array();
		foreach ($components as $c) {
			if (is_array($c) && !empty($c['name']) && !empty($c['codelist_id'])) {
				$codelist_by_col[strtoupper((string) $c['name'])] = (int) $c['codelist_id'];
			}
		}
		$this->ci->load->model('Codelist_item_model');
		foreach ($codes_by_col as $col => $codes) {
			if (!isset($columns[$col]) || empty($codelist_by_col[$col])) {
				continue;
			}
			try {
				$items = $this->ci->Codelist_item_model->get_items_map_by_codes($codelist_by_col[$col], array_keys($codes));
			} catch (Throwable $e) {
				log_message('error', 'Indicator_data_notes: code labels for ' . $col . ': ' . $e->getMessage());
				continue;
			}
			foreach ($items as $code => $item) {
				if (isset($item['title']) && trim((string) $item['title']) !== '') {
					$columns[$col]['codes'][$code] = trim((string) $item['title']);
				}
			}
		}
		return $columns;
	}

	/* ------------------------------------------------------------------ */
	/* Note types                                                          */
	/* ------------------------------------------------------------------ */

	/**
	 * Labels from the NADA:CL_NOTE_TYPE codelist (latest version), when it exists. Never throws.
	 *
	 * @return array code => label
	 */
	public function get_type_labels()
	{
		if ($this->type_labels !== null) {
			return $this->type_labels;
		}
		$this->type_labels = array();
		try {
			if (!$this->ci->db->table_exists('codelists')) {
				return $this->type_labels;
			}
			$this->ci->load->model('Codelist_model');
			$this->ci->load->model('Codelist_item_model');
			$codelist = $this->ci->Codelist_model->get_codelist_by_name(Indicator_notes_service::TYPE_CODELIST_NAME, self::TYPE_CODELIST_AGENCY);
			if (!$codelist) {
				return $this->type_labels;
			}
			foreach ($this->ci->Codelist_item_model->get_items_by_codelist((int) $codelist['id'], false) as $item) {
				$code = Indicator_notes_service::normalize_type(isset($item['code']) ? $item['code'] : '');
				if ($code !== null) {
					$title = isset($item['title']) ? trim((string) $item['title']) : '';
					$this->type_labels[$code] = $title !== '' ? $title : $code;
				}
			}
		} catch (Throwable $e) {
			log_message('error', 'Indicator_data_notes: could not read ' . Indicator_notes_service::TYPE_CODELIST_NAME . ': ' . $e->getMessage());
		}
		return $this->type_labels;
	}

	/**
	 * Label of a type code: the codelist label, else the built-in label, else the code. Empty type => GENERAL.
	 *
	 * @param string|null $type
	 * @return string
	 */
	public function type_label($type)
	{
		$type = Indicator_notes_service::normalize_type($type);
		if ($type === null) {
			$type = Indicator_notes_service::TYPE_DEFAULT;
		}
		$labels = $this->get_type_labels();
		if (isset($labels[$type])) {
			return $labels[$type];
		}
		if (isset(Indicator_notes_service::$default_types[$type])) {
			return Indicator_notes_service::$default_types[$type][0];
		}
		return $type;
	}
}
