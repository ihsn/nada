<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Indicator data notes (table indicator_notes), published from the Metadata Editor.
 *
 * A note is attached in one of three ways:
 * - data:    dims = null. Cells reference the note by note_idno in a footnote column of the data.
 * - dataset: dims = {} and no time range. Applies to all data.
 * - scoped:  dims = { COLUMN: [codes] } and/or a time range. Applies to every row that matches:
 *            all listed columns match (any listed code), a column that is not listed matches all
 *            values, and the row's period overlaps the time range (either end may be open).
 *
 * Several notes can match a row; all of them apply.
 *
 * The static methods (normalization, periods, matching, scope descriptions) are copied from the
 * Metadata Editor's Indicator_notes_service; keep the two in sync.
 */
class Indicator_notes_service {

	const KIND_DATA = 'data';
	const KIND_DATASET = 'dataset';
	const KIND_SCOPED = 'scoped';

	const SOURCE_MANUAL = 'manual';
	const SOURCE_DATA_IMPORT = 'data_import';

	/** Codelist with note type codes and labels (optional). */
	const TYPE_CODELIST_NAME = 'CL_NOTE_TYPE';
	const TYPE_DEFAULT = 'GENERAL';

	const MAX_TYPE_LENGTH = 50;
	const MAX_IDNO_LENGTH = 50;
	const MAX_NOTE_LENGTH = 5000;
	const MAX_PERIOD_LENGTH = 30;

	/** Separates several codes in one notes-CSV cell. */
	const CODE_SEPARATOR = ';';

	/** Cap on code combinations per note (product of the list sizes), to keep matching cheap. */
	const MAX_COMBINATIONS = 5000;

	/** DSD column types a note may be scoped by (observation key, without time). */
	public static $key_column_types = array('geography', 'dimension', 'measure', 'periodicity');

	/** Seed for CL_NOTE_TYPE: code => [label, description]. */
	public static $default_types = array(
		'GENERAL' => array('General', 'General explanation'),
		'ANOMALY' => array('Anomaly', 'Unusual value, outlier or unexpected change'),
		'METHODOLOGY' => array('Methodology', 'Calculation or estimation method'),
		'METHODOLOGY_CHANGE' => array('Methodology change', 'Change in statistical methods'),
		'BREAK_IN_SERIES' => array('Break in series', 'Discontinuity affecting comparisons over time'),
		'DEFINITION' => array('Definition', 'Clarification of the statistical concept'),
		'COVERAGE' => array('Coverage', 'Geographic, population or sectoral coverage'),
		'LIMITATION' => array('Limitation', 'Known limitation of the data'),
		'QUALITY' => array('Quality', 'Reliability or accuracy concern'),
		'COMPARABILITY' => array('Comparability', 'Comparability across periods or countries'),
		'REVISION' => array('Revision', 'Change to previously published values'),
		'SOURCE' => array('Source', 'Information about the data source'),
		'MISSING_DATA' => array('Missing data', 'Explanation for unavailable data'),
		'CONFIDENTIALITY' => array('Confidentiality', 'Explanation of suppressed values'),
		'OTHER' => array('Other', 'Other explanation'),
	);

	/* ------------------------------------------------------------------ */
	/* Normalization                                                       */
	/* ------------------------------------------------------------------ */

	/**
	 * Type code: trimmed, upper case, spaces and hyphens as '_', only A-Z 0-9 _. Empty => null.
	 *
	 * @param mixed $value
	 * @return string|null
	 */
	public static function normalize_type($value)
	{
		if ($value === null) {
			return null;
		}
		$t = strtoupper(trim((string) $value));
		$t = preg_replace('/[\s\-]+/', '_', $t);
		$t = preg_replace('/[^A-Z0-9_]/', '', $t);
		$t = trim(preg_replace('/_+/', '_', $t), '_');
		if ($t === '') {
			return null;
		}
		return substr($t, 0, self::MAX_TYPE_LENGTH);
	}

	/**
	 * Dims from an array, object or JSON string. Values become lists of unique trimmed codes; columns
	 * with no codes are dropped. null stays null (note attached through the data).
	 *
	 * @param mixed $value
	 * @param array $errors appended
	 * @return array|null column => string[]
	 */
	public static function normalize_dims($value, array &$errors = array())
	{
		if ($value === null) {
			return null;
		}
		if (is_string($value)) {
			$value = trim($value);
			if ($value === '') {
				return array();
			}
			$decoded = json_decode($value, true);
			if (!is_array($decoded)) {
				$errors[] = 'Scope must be a JSON object of column => codes.';
				return array();
			}
			$value = $decoded;
		}
		if (is_object($value)) {
			$value = json_decode(json_encode($value), true);
		}
		if (!is_array($value)) {
			$errors[] = 'Scope must be an object of column => codes.';
			return array();
		}

		$out = array();
		foreach ($value as $col => $codes) {
			$col = trim((string) $col);
			if ($col === '' || is_int($col)) {
				$errors[] = 'Scope has a value without a column name.';
				continue;
			}
			if (!is_array($codes)) {
				$codes = explode(self::CODE_SEPARATOR, (string) $codes);
			}
			$list = array();
			foreach ($codes as $code) {
				if (is_array($code)) {
					continue;
				}
				$code = trim((string) $code);
				if ($code !== '' && !in_array($code, $list, true)) {
					$list[] = $code;
				}
			}
			if (!empty($list)) {
				$out[$col] = $list;
			}
		}
		return $out;
	}

	/**
	 * First and last day of a period: YYYY, YYYY-S1, YYYY-Q1, YYYY-MM, YYYY-W01, YYYY-MM-DD, a date-time
	 * (date part used) or a year range (YYYY/YYYY). Anything else is not a period (null).
	 *
	 * @param mixed $period
	 * @return array|null { start: 'Y-m-d', end: 'Y-m-d' }
	 */
	public static function parse_period($period)
	{
		$p = strtoupper(trim((string) $period));
		if ($p === '') {
			return null;
		}
		$m = array();
		if (preg_match('/^(\d{4})$/', $p, $m)) {
			return self::period_range((int) $m[1], 1, (int) $m[1], 12);
		}
		if (preg_match('/^(\d{4})-?S([12])$/', $p, $m)) {
			$first = ((int) $m[2] - 1) * 6 + 1;
			return self::period_range((int) $m[1], $first, (int) $m[1], $first + 5);
		}
		if (preg_match('/^(\d{4})-?Q([1-4])$/', $p, $m)) {
			$first = ((int) $m[2] - 1) * 3 + 1;
			return self::period_range((int) $m[1], $first, (int) $m[1], $first + 2);
		}
		if (preg_match('/^(\d{4})-?W(\d{1,2})$/', $p, $m)) {
			$week = (int) $m[2];
			if ($week < 1 || $week > 53) {
				return null;
			}
			$d = new DateTime();
			$d->setISODate((int) $m[1], $week, 1);
			if ((int) $d->format('o') !== (int) $m[1] || (int) $d->format('W') !== $week) {
				return null; // e.g. week 53 in a year with 52 ISO weeks
			}
			$start = $d->format('Y-m-d');
			$d->modify('+6 days');
			return array('start' => $start, 'end' => $d->format('Y-m-d'));
		}
		if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $p, $m)) {
			if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
				return null;
			}
			$day = $m[1] . '-' . $m[2] . '-' . $m[3];
			return array('start' => $day, 'end' => $day);
		}
		if (preg_match('/^(\d{4})-?M?(\d{2})$/', $p, $m)) {
			$month = (int) $m[2];
			if ($month < 1 || $month > 12) {
				return null;
			}
			return self::period_range((int) $m[1], $month, (int) $m[1], $month);
		}
		if (preg_match('/^(\d{4})\s*[\/-]\s*(\d{4})$/', $p, $m) && (int) $m[1] <= (int) $m[2]) {
			return self::period_range((int) $m[1], 1, (int) $m[2], 12); // year range, e.g. 2019/2020
		}
		return null;
	}

	protected static function period_range($y1, $m1, $y2, $m2)
	{
		$last = (int) date('t', mktime(0, 0, 0, $m2, 1, $y2));
		return array(
			'start' => sprintf('%04d-%02d-01', $y1, $m1),
			'end' => sprintf('%04d-%02d-%02d', $y2, $m2, $last),
		);
	}

	/**
	 * Kind of a note row: data (dims null), dataset (no dims, no time), scoped.
	 *
	 * @param array $note row with decoded dims
	 * @return string
	 */
	public static function kind_of(array $note)
	{
		if (!array_key_exists('dims', $note) || $note['dims'] === null) {
			return self::KIND_DATA;
		}
		$has_time = (isset($note['time_from']) && trim((string) $note['time_from']) !== '')
			|| (isset($note['time_to']) && trim((string) $note['time_to']) !== '');
		if (empty($note['dims']) && !$has_time) {
			return self::KIND_DATASET;
		}
		return self::KIND_SCOPED;
	}

	/**
	 * Validate and normalize a note for saving.
	 *
	 * @param array $input { note, type?, note_idno?, dims? (null = attached through the data), time_from?, time_to?, sort_order? }
	 * @param array $columns key columns: upper name => [ name, label, codes: code => label ] (from key_columns())
	 * @param array $errors   appended (note is not valid when not empty)
	 * @param array $warnings appended
	 * @return array row fields: note, type, note_idno, dims (array|null), time_from, time_to, time_start, time_end
	 */
	public static function normalize_note(array $input, array $columns, array &$errors, array &$warnings)
	{
		$row = array();

		$row['note'] = isset($input['note']) ? trim((string) $input['note']) : '';
		if ($row['note'] === '') {
			$errors[] = 'Note text is required.';
		} elseif (mb_strlen($row['note']) > self::MAX_NOTE_LENGTH) {
			$errors[] = 'Note text is longer than ' . self::MAX_NOTE_LENGTH . ' characters.';
		}

		$row['type'] = self::normalize_type(isset($input['type']) ? $input['type'] : null);

		$dims = array_key_exists('dims', $input) ? self::normalize_dims($input['dims'], $errors) : array();
		$idno = isset($input['note_idno']) ? trim((string) $input['note_idno']) : '';

		if ($dims === null) {
			if ($idno === '') {
				$errors[] = 'A note attached through the data needs a note ID (the value used in the footnote column).';
			} elseif (strlen($idno) > self::MAX_IDNO_LENGTH) {
				$errors[] = 'Note ID is longer than ' . self::MAX_IDNO_LENGTH . ' characters.';
			} elseif (strpos($idno, ';') !== false) {
				$errors[] = "Note ID '{$idno}' must not contain ';'.";
			}
			$row['note_idno'] = $idno !== '' ? $idno : null;
			$row['dims'] = null;
			$row['time_from'] = null;
			$row['time_to'] = null;
			$row['time_start'] = null;
			$row['time_end'] = null;
			return $row;
		}

		// Scoped and dataset notes are matched, not referenced from the data: no note ID.
		$row['note_idno'] = null;

		$clean = array();
		$combinations = 1;
		foreach ($dims as $col => $codes) {
			$key = strtoupper($col);
			if (!isset($columns[$key])) {
				$errors[] = "'{$col}' is not a dimension of this indicator's data structure.";
				continue;
			}
			$info = $columns[$key];
			if (!empty($info['codes'])) {
				$unknown = array();
				foreach ($codes as $code) {
					if (!isset($info['codes'][$code])) {
						$unknown[] = $code;
					}
				}
				if (!empty($unknown)) {
					$warnings[] = "Code(s) not in the codelist of {$info['name']}: " . implode(', ', $unknown) . '.';
				}
			}
			$clean[$info['name']] = $codes;
			$combinations *= count($codes);
		}
		if ($combinations > self::MAX_COMBINATIONS) {
			$errors[] = 'The scope has ' . $combinations . ' code combinations (maximum ' . self::MAX_COMBINATIONS
				. '). Leave out a dimension the note applies to entirely.';
		}
		$row['dims'] = $clean;

		foreach (array('time_from', 'time_to') as $f) {
			$v = isset($input[$f]) ? trim((string) $input[$f]) : '';
			if (strlen($v) > self::MAX_PERIOD_LENGTH) {
				$errors[] = "Period '{$v}' is too long.";
				$v = '';
			}
			$row[$f] = $v !== '' ? $v : null;
		}
		$row['time_start'] = null;
		$row['time_end'] = null;
		if ($row['time_from'] !== null) {
			$r = self::parse_period($row['time_from']);
			if ($r === null) {
				$errors[] = "'{$row['time_from']}' is not a recognized period (e.g. 2020, 2020-Q3, 2020-05).";
			} else {
				$row['time_start'] = $r['start'];
			}
		}
		if ($row['time_to'] !== null) {
			$r = self::parse_period($row['time_to']);
			if ($r === null) {
				$errors[] = "'{$row['time_to']}' is not a recognized period (e.g. 2020, 2020-Q3, 2020-05).";
			} else {
				$row['time_end'] = $r['end'];
			}
		}
		if ($row['time_start'] !== null && $row['time_end'] !== null && $row['time_start'] > $row['time_end']) {
			$errors[] = 'The time range ends before it starts.';
		}

		return $row;
	}

	/* ------------------------------------------------------------------ */
	/* Matching                                                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Index scoped notes by the set of columns they use, then by code combination.
	 *
	 * @param array $notes rows (decoded dims); data and dataset notes are skipped
	 * @return array matcher
	 */
	public static function build_matcher(array $notes)
	{
		$groups = array();
		foreach ($notes as $n) {
			if (self::kind_of($n) !== self::KIND_SCOPED) {
				continue;
			}
			$dims = array();
			foreach ($n['dims'] as $col => $codes) {
				$dims[strtoupper($col)] = array_values($codes);
			}
			ksort($dims);
			$cols = array_keys($dims);
			$sig = implode("\x1f", $cols);
			if (!isset($groups[$sig])) {
				$groups[$sig] = array('columns' => $cols, 'keys' => array());
			}
			$entry = array(
				'id' => (int) $n['id'],
				'start' => isset($n['time_start']) && $n['time_start'] !== '' ? (string) $n['time_start'] : null,
				'end' => isset($n['time_end']) && $n['time_end'] !== '' ? (string) $n['time_end'] : null,
			);
			foreach (self::combinations(array_values($dims)) as $combo) {
				$groups[$sig]['keys'][json_encode($combo)][] = $entry;
			}
		}
		return array_values($groups);
	}

	/** Cartesian product of code lists: [[a,b],[c]] => [[a,c],[b,c]]. */
	protected static function combinations(array $lists)
	{
		$out = array(array());
		foreach ($lists as $list) {
			$next = array();
			foreach ($out as $prefix) {
				foreach ($list as $code) {
					$next[] = array_merge($prefix, array((string) $code));
				}
			}
			$out = $next;
		}
		return $out;
	}

	/**
	 * Scoped note IDs matching one row.
	 *
	 * @param array       $matcher build_matcher()
	 * @param array       $dims    upper column name => code
	 * @param array|null  $range   parse_period() of the row's period
	 * @return int[]
	 */
	public static function match_row(array $matcher, array $dims, $range)
	{
		$ids = array();
		foreach ($matcher as $group) {
			$combo = array();
			foreach ($group['columns'] as $col) {
				if (!isset($dims[$col]) || $dims[$col] === '') {
					continue 2;
				}
				$combo[] = (string) $dims[$col];
			}
			$key = json_encode($combo);
			if (!isset($group['keys'][$key])) {
				continue;
			}
			foreach ($group['keys'][$key] as $entry) {
				if ($entry['start'] !== null || $entry['end'] !== null) {
					if ($range === null) {
						continue;
					}
					if ($entry['end'] !== null && $range['start'] > $entry['end']) {
						continue;
					}
					if ($entry['start'] !== null && $range['end'] < $entry['start']) {
						continue;
					}
				}
				if (!in_array($entry['id'], $ids, true)) {
					$ids[] = $entry['id'];
				}
			}
		}
		sort($ids);
		return $ids;
	}

	/* ------------------------------------------------------------------ */
	/* Display                                                             */
	/* ------------------------------------------------------------------ */

	/**
	 * Readable scope, e.g. "Country: India, Pakistan; 2015–2020".
	 *
	 * @param array $note
	 * @param array $columns key_columns() (labels of columns and codes); optional
	 * @return string
	 */
	public static function describe_scope(array $note, array $columns = array())
	{
		$kind = self::kind_of($note);
		if ($kind === self::KIND_DATA) {
			return 'Cells with note ID ' . (isset($note['note_idno']) ? $note['note_idno'] : '');
		}
		if ($kind === self::KIND_DATASET) {
			return 'All data';
		}
		$parts = array();
		foreach ($note['dims'] as $col => $codes) {
			$info = isset($columns[strtoupper($col)]) ? $columns[strtoupper($col)] : null;
			$label = $info && !empty($info['label']) ? $info['label'] : $col;
			$names = array();
			foreach ($codes as $code) {
				$names[] = $info && !empty($info['codes'][$code]) && $info['codes'][$code] !== $code
					? $info['codes'][$code] . ' (' . $code . ')'
					: $code;
			}
			$parts[] = $label . ': ' . implode(', ', $names);
		}
		$from = isset($note['time_from']) ? trim((string) $note['time_from']) : '';
		$to = isset($note['time_to']) ? trim((string) $note['time_to']) : '';
		if ($from !== '' && $to !== '') {
			$parts[] = $from === $to ? $from : $from . '–' . $to;
		} elseif ($from !== '') {
			$parts[] = 'from ' . $from;
		} elseif ($to !== '') {
			$parts[] = 'up to ' . $to;
		}
		return implode('; ', $parts);
	}

	/* ------------------------------------------------------------------ */
	/* NADA: key columns and publishing                                    */
	/* ------------------------------------------------------------------ */

	/** Most notes accepted in one publish request. */
	const MAX_NOTES_PER_STUDY = 20000;

	/**
	 * Columns a note can be scoped by, from the study's data structure components.
	 *
	 * @param array $components data_structure_components rows
	 * @return array upper name => { name, label, column_type, codes: code => label } (codes empty: not checked)
	 */
	public static function key_columns_from_components(array $components)
	{
		$out = array();
		foreach ($components as $c) {
			if (!is_array($c) || empty($c['name'])) {
				continue;
			}
			$type = isset($c['column_type']) ? (string) $c['column_type'] : '';
			if (!in_array($type, self::$key_column_types, true)) {
				continue;
			}
			$out[strtoupper((string) $c['name'])] = array(
				'name' => (string) $c['name'],
				'label' => !empty($c['label']) ? (string) $c['label'] : (string) $c['name'],
				'column_type' => $type,
				'codes' => array(),
			);
		}
		return $out;
	}

	/**
	 * Validate the notes of a publish request (the editor's indicator_notes JSON block).
	 * Items: { note, type?, note_idno?, dims? ({} all data, null attached through the data), time_from?, time_to?,
	 * source?, sort_order? }. Every error is collected; the notes are valid only when errors is empty.
	 *
	 * @param mixed $notes
	 * @param array $columns key_columns_from_components()
	 * @return array { rows: [ row fields ready for Indicator_notes_model::replace_all ], errors[], warnings[] }
	 */
	public static function validate_publish($notes, array $columns)
	{
		$out = array('rows' => array(), 'errors' => array(), 'warnings' => array());
		if (!is_array($notes)) {
			$out['errors'][] = 'notes must be an array.';
			return $out;
		}
		if (count($notes) > self::MAX_NOTES_PER_STUDY) {
			$out['errors'][] = 'Too many notes (' . count($notes) . '); the maximum is ' . self::MAX_NOTES_PER_STUDY . '.';
			return $out;
		}

		$seen_idno = array();
		foreach (array_values($notes) as $i => $n) {
			$label = 'Note ' . ($i + 1);
			if (!is_array($n)) {
				$out['errors'][] = $label . ': must be an object.';
				continue;
			}
			$input = array(
				'note' => isset($n['note']) ? $n['note'] : '',
				'type' => isset($n['type']) ? $n['type'] : null,
				'dims' => array_key_exists('dims', $n) ? $n['dims'] : array(),
				'note_idno' => isset($n['note_idno']) ? $n['note_idno'] : null,
				'time_from' => isset($n['time_from']) ? $n['time_from'] : null,
				'time_to' => isset($n['time_to']) ? $n['time_to'] : null,
			);
			$errors = array();
			$warnings = array();
			$row = self::normalize_note($input, $columns, $errors, $warnings);
			foreach ($warnings as $w) {
				$out['warnings'][] = $label . ': ' . $w;
			}
			if ($row['note_idno'] !== null) {
				if (isset($seen_idno[$row['note_idno']])) {
					$errors[] = "note ID '{$row['note_idno']}' is used by more than one note.";
				}
				$seen_idno[$row['note_idno']] = true;
			}
			if (!empty($errors)) {
				foreach ($errors as $e) {
					$out['errors'][] = $label . ': ' . $e;
				}
				continue;
			}
			$row['source'] = isset($n['source']) && in_array($n['source'], array(self::SOURCE_MANUAL, self::SOURCE_DATA_IMPORT), true)
				? $n['source']
				: self::SOURCE_MANUAL;
			$row['sort_order'] = isset($n['sort_order']) && is_numeric($n['sort_order']) ? (int) $n['sort_order'] : $i + 1;
			$out['rows'][] = $row;
		}
		return $out;
	}
}
