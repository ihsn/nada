<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Server-side file cache for the data tables API (/api/tables).
 *
 * Stored under the catalog root (config 'catalog_root'):
 *   {catalog_root}/cache/tables/{db_id}_{table_id}/{type}_{hash}.json
 *   {catalog_root}/cache/tables/{db_id}_{table_id}.gen   (generation marker)
 *
 * Entries do not expire by age. When the table's data or dictionary changes,
 * clear() writes a new generation marker and deletes the table's entries
 * (see Data_table_mongo_model::clear_table_api_cache). The generation is part
 * of every entry's key, and it is read once per request before the first query:
 * a request that read the table before a write and saves after the clear stores
 * its result under the old generation, where no later request looks.
 *
 * Callers build the key from the resolved query (MongoDB filter, known fields,
 * limit, offset), not from the raw request, so unknown parameters do not create
 * new entries. Each table holds at most tables_api_cache_max_entries files;
 * past that the oldest are removed.
 *
 * Settings: admin Site configurations > Data tables only (rows in the
 * `configurations` table, read here directly; config files are not used):
 *   tables_api_cache_enabled      yes/no  default yes
 *   tables_api_cache_min_limit    int     default 1000  (data requests below this limit are not cached)
 *   tables_api_cache_max_entries  int     default 2000  (files per table)
 */
class Table_api_cache
{
	private $ci;
	private $root;
	private $enabled;
	private $min_limit;
	private $max_entries;

	const DEFAULT_MIN_LIMIT = 1000;
	const DEFAULT_MAX_ENTRIES = 2000;

	/** generation per table folder, read once per request */
	private $generations = array();

	public function __construct()
	{
		$this->ci =& get_instance();
		$this->ci->load->helper('file');

		$this->root = null;
		try {
			$this->root = rtrim(unix_path(get_catalog_root()), '/') . '/cache/tables/';
		} catch (Exception $e) {
			log_message('error', 'Table_api_cache: catalog_root is not set, cache disabled');
		}

		$settings = $this->load_settings();

		$this->enabled = $this->root !== null && $this->parse_yes_no(
			isset($settings['tables_api_cache_enabled']) ? $settings['tables_api_cache_enabled'] : null,
			true
		);

		$min_limit = isset($settings['tables_api_cache_min_limit']) ? (int) $settings['tables_api_cache_min_limit'] : 0;
		$this->min_limit = $min_limit > 0 ? $min_limit : self::DEFAULT_MIN_LIMIT;

		$max_entries = isset($settings['tables_api_cache_max_entries']) ? (int) $settings['tables_api_cache_max_entries'] : 0;
		$this->max_entries = $max_entries > 0 ? $max_entries : self::DEFAULT_MAX_ENTRIES;
	}

	/**
	 * Cache settings saved in admin Site configurations (configurations table).
	 * Missing rows or a database error fall back to the defaults.
	 */
	private function load_settings()
	{
		$out = array();
		if (!isset($this->ci->db)) {
			return $out;
		}

		$db = $this->ci->db;
		$db_debug = $db->db_debug;
		$db->db_debug = false;
		$result = $db->select('name,value')
			->where_in('name', array('tables_api_cache_enabled', 'tables_api_cache_min_limit', 'tables_api_cache_max_entries'))
			->get('configurations');
		$db->db_debug = $db_debug;

		if ($result) {
			foreach ($result->result_array() as $row) {
				$out[$row['name']] = $row['value'];
			}
		}
		return $out;
	}

	private function parse_yes_no($value, $default)
	{
		$v = strtolower(trim((string) $value));
		if ($v === '') {
			return $default;
		}
		if (in_array($v, array('no', '0', 'false', 'off', 'n'), true)) {
			return false;
		}
		if (in_array($v, array('yes', '1', 'true', 'on', 'y'), true)) {
			return true;
		}
		return $default;
	}

	public function is_enabled()
	{
		return $this->enabled;
	}

	public function min_limit()
	{
		return $this->min_limit;
	}

	/**
	 * Read the table's generation now, before any query, so later get()/save()
	 * calls in this request use the generation the query results belong to.
	 */
	public function begin($db_id, $table_id)
	{
		if ($this->enabled) {
			$this->generation($this->table_name($db_id, $table_id));
		}
	}

	/**
	 * Current generation of a table (read once per request), for callers that
	 * keep their own files, such as bulk exports, and key them the same way.
	 */
	public function current_generation($db_id, $table_id)
	{
		return $this->generation($this->table_name($db_id, $table_id));
	}

	/**
	 * Same key normalization as the cache entries, for callers' own file names.
	 */
	public function key_hash($db_id, $table_id, $params)
	{
		return md5($this->current_generation($db_id, $table_id) . '|' . json_encode($this->normalize($params)));
	}

	/**
	 * @param string $type   entry type, e.g. data, aggregate, count
	 * @param mixed  $params the resolved query that identifies the entry
	 * @return mixed|null cached value, or null on a miss
	 */
	public function get($db_id, $table_id, $type, $params)
	{
		if (!$this->enabled) {
			return null;
		}

		$file = $this->entry_path($db_id, $table_id, $type, $params);
		if (!is_file($file)) {
			return null;
		}

		$content = @file_get_contents($file);
		if ($content === false || $content === '') {
			return null;
		}

		$value = json_decode($content, true);
		if ($value === null && json_last_error() !== JSON_ERROR_NONE) {
			return null;
		}

		return $value;
	}

	public function save($db_id, $table_id, $type, $params, $value)
	{
		if (!$this->enabled) {
			return false;
		}

		$dir = $this->table_dir($this->table_name($db_id, $table_id));
		if (!$this->ensure_dir($dir)) {
			return false;
		}

		$json = json_encode($value);
		if ($json === false) {
			return false;
		}

		$this->evict($dir);

		$file = $this->entry_path($db_id, $table_id, $type, $params);
		if (!$this->write_atomic($file, $json)) {
			log_message('error', 'Table_api_cache: cannot write ' . $file);
			return false;
		}

		return true;
	}

	/**
	 * Entry counts per type for a table, for the admin Cache tab. Counts come
	 * from one directory listing: no per-file stat calls, so it stays cheap
	 * with thousands of entries.
	 *
	 * @return array{enabled:bool,min_limit:int,max_entries:int,types:array,files:int,last_cleared:?int}
	 */
	public function stats($db_id, $table_id)
	{
		$stats = array(
			'enabled' => $this->enabled,
			'min_limit' => $this->min_limit,
			'max_entries' => $this->max_entries,
			'types' => array(),
			'files' => 0,
			'last_cleared' => null,
		);
		if ($this->root === null) {
			return $stats;
		}

		$name = $this->table_name($db_id, $table_id);

		$gen_file = $this->generation_file($name);
		if (is_file($gen_file)) {
			$stats['last_cleared'] = (int) @filemtime($gen_file);
		}

		foreach (glob($this->table_dir($name) . '*.json') ?: array() as $file) {
			$base = basename($file);
			$pos = strrpos($base, '_');
			$type = $pos === false ? 'other' : substr($base, 0, $pos);

			if (!isset($stats['types'][$type])) {
				$stats['types'][$type] = array('files' => 0);
			}
			$stats['types'][$type]['files']++;
			$stats['files']++;
		}

		return $stats;
	}

	/**
	 * Start a new generation for a table and delete its entries.
	 *
	 * @return int number of files deleted
	 */
	public function clear($db_id, $table_id)
	{
		return $this->clear_name($this->table_name($db_id, $table_id));
	}

	/**
	 * Clear by MongoDB collection name (table_{db_id}_{table_id}), e.g. after a rename.
	 */
	public function clear_collection($collection_name)
	{
		$name = strtolower((string) $collection_name);
		if (strpos($name, 'table_') !== 0) {
			return 0;
		}
		// table_name() joins db_id and table_id with '_', so the rest of the name is the folder
		return $this->clear_name($this->table_name(substr($name, 6), ''));
	}

	private function clear_name($name)
	{
		if ($this->root === null) {
			return 0;
		}

		// new generation first: requests already running save under the old one
		if ($this->ensure_dir($this->root)) {
			$generation = str_replace('.', '', uniqid('', true));
			if ($this->write_atomic($this->generation_file($name), $generation)) {
				$this->generations[$name] = $generation;
			} else {
				log_message('error', 'Table_api_cache: cannot write generation for ' . $name);
				unset($this->generations[$name]);
			}
		}

		$dir = $this->table_dir($name);
		if (!is_dir($dir)) {
			return 0;
		}

		$deleted = 0;
		foreach (glob($dir . '*.json') ?: array() as $file) {
			if (@unlink($file)) {
				$deleted++;
			}
		}
		@rmdir($dir);

		return $deleted;
	}

	/**
	 * Keep at most max_entries files per table: when full, remove the oldest
	 * half, so eviction runs rarely rather than on every save.
	 */
	private function evict($dir)
	{
		$files = glob($dir . '*.json') ?: array();
		if (count($files) < $this->max_entries) {
			return;
		}

		$mtimes = array();
		foreach ($files as $file) {
			$mtimes[$file] = (int) @filemtime($file);
		}
		asort($mtimes);

		$remove = count($files) - (int) floor($this->max_entries / 2);
		foreach (array_keys($mtimes) as $file) {
			if ($remove-- <= 0) {
				break;
			}
			@unlink($file);
		}
	}

	private function generation($name)
	{
		if (!isset($this->generations[$name])) {
			$value = @file_get_contents($this->generation_file($name));
			$value = ($value === false) ? '' : trim($value);
			$this->generations[$name] = ($value === '') ? '0' : $value;
		}
		return $this->generations[$name];
	}

	/**
	 * Write to a temp file in the same folder, then rename over the target,
	 * so readers never see a half-written file.
	 */
	private function write_atomic($file, $content)
	{
		$tmp = $file . '.' . str_replace('.', '', uniqid('', true)) . '.tmp';
		if (@file_put_contents($tmp, $content) === false) {
			return false;
		}
		if (!@rename($tmp, $file)) {
			@unlink($tmp);
			return false;
		}
		return true;
	}

	private function ensure_dir($dir)
	{
		if (is_dir($dir)) {
			return true;
		}
		if (!@mkdir($dir, 0775, true) && !is_dir($dir)) {
			log_message('error', 'Table_api_cache: cannot create ' . $dir);
			return false;
		}
		return true;
	}

	private function table_name($db_id, $table_id)
	{
		$name = strtolower($table_id === '' ? $db_id : $db_id . '_' . $table_id);
		return preg_replace('/[^a-z0-9_-]/', '_', $name);
	}

	private function table_dir($name)
	{
		return $this->root . $name . '/';
	}

	private function generation_file($name)
	{
		return $this->root . $name . '.gen';
	}

	private function entry_path($db_id, $table_id, $type, $params)
	{
		$type = preg_replace('/[^a-z0-9_-]/', '_', strtolower((string) $type));
		return $this->table_dir($this->table_name($db_id, $table_id))
			. $type . '_' . $this->key_hash($db_id, $table_id, $params) . '.json';
	}

	/**
	 * Sort array keys recursively so the same query in a different
	 * parameter order maps to the same entry.
	 */
	private function normalize($value)
	{
		if (is_object($value)) {
			$value = json_decode(json_encode($value), true);
		}
		if (!is_array($value)) {
			return $value;
		}
		$is_list = array_keys($value) === range(0, count($value) - 1);
		if (!$is_list) {
			ksort($value);
		}
		foreach ($value as $k => $v) {
			$value[$k] = $this->normalize($v);
		}
		return $value;
	}
}
