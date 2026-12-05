<?php defined('BASEPATH') OR exit('No direct script access allowed');

if (! class_exists('Search_page_out_of_range_exception', false)) {
	require_once APPPATH . 'libraries/Semantic_search_api_exception.php';
}

/**
 * Seek ("keyset") paging for the database catalog search (Catalog_search_mysql, Catalog_search_sqlsrv).
 *
 * Pages are reached by number (LIMIT/OFFSET) for the first max_offset rows; past them by cursor: the next page is the
 * rows after the last row's sort values (WHERE <after> ORDER BY ... LIMIT n), the previous page the rows before the
 * first row's values (the sort reversed, the rows flipped back). No OFFSET, so a page costs the same at any depth, and
 * no history of earlier pages is needed. The result carries the paging fields of the Solr and nada-ai searches
 * (max_offset, next_cursor, prev_cursor, paging, found_is_lower_bound).
 *
 * The sort is a list of keys, the last one the unique id. Each key is an SQL expression with a direction and a type:
 *   array('expr' => "COALESCE(surveys.title, '')", 'dir' => 'asc', 'type' => 'str')
 * Expressions are never NULL (COALESCE): `col > NULL` is never true, so a NULL would lose rows. The comparison is written
 * out as an OR chain, which both MySQL and SQL Server read, with any mix of directions, behind a plain bound on the first
 * key that an index can seek to:
 *   k1 >= a AND (k1 > a OR (k1 = a AND k2 < b) OR (k1 = a AND k2 = b AND id > c))
 * It compares in SQL, with the column's collation, the same one ORDER BY uses.
 *
 * A cursor is base64url JSON {v, e: "db", k: kind, f: fingerprint, o: offset, d: next|prev, a: anchor values}. Its values
 * are request input: they are type-checked against the sort and escaped. Unsigned, as nada-ai's and Solr's: an edited
 * one can only start a page elsewhere in the same search.
 */
class Catalog_db_paging
{
	const ENGINE = 'db';
	const CURSOR_MAX_LENGTH = 8192;
	const VALUE_MAX_LENGTH = 1000;

	/** @var array<int, array{expr: string, dir: string, type: string}> */
	private $keys;
	private $db;
	private $fingerprint;
	private $max_offset;
	private $limit;
	private $kind;
	private $cursor_allowed;

	/** @var array{mode: string, offset: int, direction: string, anchor: array|null} */
	private $state;

	/**
	 * @param CI_DB_driver $db             for escaping values
	 * @param array        $keys           the sort, last key the unique id
	 * @param string       $kind           studies | variables (a cursor of one is not one of the other)
	 * @param string       $fingerprint    what a cursor must belong to (see fingerprint())
	 * @param int          $max_offset     rows reached by page number; 0 = no limit, no cursors
	 * @param int          $limit          page size
	 * @param bool         $cursor_allowed false for a sort with no stable keys (relevance): pages stop at max_offset
	 */
	public function __construct($db, array $keys, $kind, $fingerprint, $max_offset, $limit, $cursor_allowed = true)
	{
		$this->db = $db;
		$this->keys = array_values($keys);
		$this->kind = (string) $kind;
		$this->fingerprint = (string) $fingerprint;
		$this->max_offset = max(0, (int) $max_offset);
		$this->limit = max(1, (int) $limit);
		$this->cursor_allowed = (bool) $cursor_allowed;
	}

	/**
	 * A fingerprint of a search: its parameters (without the paging ones), its sort and page size.
	 *
	 * @param array $params the driver's search parameters
	 */
	public static function fingerprint(array $params, array $keys, $limit, $kind)
	{
		unset($params['cursor'], $params['facet_request'], $params['search_engine'], $params['ci'], $params['debug'],
			$params['page'], $params['offset'], $params['ps']);
		ksort($params);
		$sort = array();
		foreach ($keys as $key) {
			$sort[] = $key['expr'] . ' ' . $key['dir'];
		}
		return substr(sha1(json_encode(array($kind, $params, $sort, (int) $limit))), 0, 16);
	}

	/**
	 * Whether a cursor token is one of the database search's (and not of Solr's or nada-ai's): a search that fell back
	 * to the database passes its own cursors on, and drops another engine's (it cannot read them).
	 */
	public static function is_cursor($cursor)
	{
		$cursor = trim((string) $cursor);
		if ($cursor === '' || strlen($cursor) > self::CURSOR_MAX_LENGTH || !preg_match('/^[A-Za-z0-9_-]+$/', $cursor)) {
			return false;
		}
		$token = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true, 4);
		return is_array($token) && ($token['e'] ?? null) === self::ENGINE;
	}

	/**
	 * Decide the page: the cursor's, or the numbered page at $offset.
	 *
	 * @return array{mode: string, offset: int, direction: string, anchor: array|null}
	 * @throws Search_cursor_exception a cursor that is unreadable or of another search
	 * @throws Search_page_out_of_range_exception a page number past max_offset
	 */
	public function begin($cursor, $offset)
	{
		$cursor = trim((string) $cursor);
		$offset = max(0, (int) $offset);

		if ($cursor !== '' && $this->max_offset > 0 && $this->cursor_allowed) {
			$token = $this->decode($cursor);
			return $this->state = array(
				'mode'      => 'cursor',
				'offset'    => $token['o'],
				'direction' => $token['d'],
				'anchor'    => $token['a'],
			);
		}
		if ($cursor !== '' && $this->max_offset > 0) {
			// a cursor for a search that pages by number only (relevance): it is not one of this search
			throw $this->invalid();
		}
		if ($this->max_offset > 0 && $offset + $this->limit > $this->max_offset) {
			throw new Search_page_out_of_range_exception($this->max_offset);
		}
		return $this->state = array('mode' => 'offset', 'offset' => $offset, 'direction' => 'next', 'anchor' => null);
	}

	/** Whether this page is read by cursor (WHERE seek_sql(), ORDER BY order_by(), LIMIT fetch_limit(), no offset). */
	public function by_cursor()
	{
		return $this->state['mode'] === 'cursor';
	}

	/** Rows to read: one more than the page on a cursor page, to know whether more follow in that direction. */
	public function fetch_limit()
	{
		return $this->by_cursor() ? $this->limit + 1 : $this->limit;
	}

	/**
	 * The sort keys as select columns (_pk0, _pk1, ...), to read the values a cursor starts from; '' for a search with
	 * no cursors (a key may then be a select alias, such as a relevance score, which a select list cannot name).
	 */
	public function select_sql()
	{
		if (!$this->cursor_allowed || $this->max_offset === 0) {
			return '';
		}
		$out = array();
		foreach ($this->keys as $i => $key) {
			$out[] = $key['expr'] . ' AS _pk' . $i;
		}
		return implode(', ', $out);
	}

	/**
	 * The ORDER BY of this page: the sort, reversed for a previous page read by cursor.
	 *
	 * @return array<int, array{0: string, 1: string}> [expression, ASC|DESC]
	 */
	public function order_by()
	{
		$reverse = $this->by_cursor() && $this->state['direction'] === 'prev';
		$out = array();
		foreach ($this->keys as $key) {
			$asc = ($key['dir'] === 'asc') !== $reverse;
			$out[] = array($key['expr'], $asc ? 'ASC' : 'DESC');
		}
		return $out;
	}

	/** The seek condition of a cursor page (rows after, or before, the anchor), or '' for a numbered page. */
	public function seek_sql()
	{
		if (!$this->by_cursor()) {
			return '';
		}
		$before = $this->state['direction'] === 'prev';
		$values = $this->state['anchor'];
		$ors = array();
		foreach ($this->keys as $i => $key) {
			$ands = array();
			for ($j = 0; $j < $i; $j++) {
				$ands[] = $this->keys[$j]['expr'] . ' = ' . $this->literal($j, $values[$j]);
			}
			// after: greater for an ascending key, less for a descending one; before: the opposite
			$greater = ($key['dir'] === 'asc') !== $before;
			$ands[] = $key['expr'] . ($greater ? ' > ' : ' < ') . $this->literal($i, $values[$i]);
			$ors[] = '(' . implode(' AND ', $ands) . ')';
		}
		// the same rows with a plain bound on the first key, which an index on it can seek to (the OR chain alone
		// makes SQL Server scan from the start, e.g. every study before the page's)
		$first = $this->keys[0];
		$bound = $first['expr'] . ((($first['dir'] === 'asc') !== $before) ? ' >= ' : ' <= ') . $this->literal(0, $values[0]);
		return '(' . $bound . ' AND (' . implode(' OR ', $ors) . '))';
	}

	/**
	 * The page's rows, in sort order and without the _pk columns, and the paging fields of the result.
	 *
	 * @param array    $rows                 the rows read (fetch_limit() of them at most)
	 * @param int|null $found                the search's match count, for a numbered page's next cursor
	 * @param bool     $found_is_lower_bound the count stopped at a cap (catalog_db_count_cap): more rows match
	 * @return array{0: array, 1: array} [rows, paging fields]
	 */
	public function finish(array $rows, $found, $found_is_lower_bound = false)
	{
		$paging = array(
			'max_offset'           => $this->max_offset > 0 ? $this->max_offset : null,
			'next_cursor'          => null,
			'prev_cursor'          => null,
			'paging'               => $this->by_cursor() ? 'cursor' : 'offset',
			'found_is_lower_bound' => (bool) $found_is_lower_bound,
		);
		$offset = $this->state['offset'];

		if ($this->by_cursor()) {
			$more = count($rows) > $this->limit; // more rows in the direction read
			$rows = array_slice($rows, 0, $this->limit);
			if ($this->state['direction'] === 'prev') {
				$rows = array_reverse($rows);
				$has_next = true;            // the page we came back from
				$has_prev = $more && $offset > 0;
			} else {
				$has_next = $more;
				$has_prev = $offset > 0;
			}
			if (!empty($rows)) {
				if ($has_next) {
					$paging['next_cursor'] = $this->encode($offset + $this->limit, 'next', $this->values(end($rows)));
				}
				if ($has_prev) {
					$paging['prev_cursor'] = $this->encode(max(0, $offset - $this->limit), 'prev', $this->values(reset($rows)));
				}
			}
		} elseif ($this->max_offset > 0 && $this->cursor_allowed && !empty($rows)) {
			// the last numbered page: the next one is reached by cursor
			$more = $found !== null && ($found_is_lower_bound || $offset + $this->limit < (int) $found);
			if ($more && $offset + 2 * $this->limit > $this->max_offset) {
				$paging['next_cursor'] = $this->encode($offset + $this->limit, 'next', $this->values(end($rows)));
			}
		}

		return array($this->strip($rows), $paging);
	}

	/** The page's offset (a cursor page's, for its page number). */
	public function offset()
	{
		return $this->state['offset'];
	}

	// -------------------------------------------------------------------------

	private function values(array $row)
	{
		$out = array();
		foreach ($this->keys as $i => $key) {
			$value = $row['_pk' . $i] ?? null;
			$out[] = $key['type'] === 'int' ? (int) $value : (string) $value;
		}
		return $out;
	}

	private function strip(array $rows)
	{
		foreach ($rows as $idx => $row) {
			foreach ($this->keys as $i => $key) {
				unset($rows[$idx]['_pk' . $i]);
			}
		}
		return $rows;
	}

	private function literal($i, $value)
	{
		return $this->keys[$i]['type'] === 'int' ? (string) (int) $value : $this->db->escape((string) $value);
	}

	private function encode($offset, $direction, array $anchor)
	{
		$json = json_encode(array(
			'v' => 1,
			'e' => self::ENGINE,
			'k' => $this->kind,
			'f' => $this->fingerprint,
			'o' => (int) $offset,
			'd' => $direction,
			'a' => $anchor,
		));
		return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
	}

	/** @return array{o: int, d: string, a: array} */
	private function decode($cursor)
	{
		if (strlen($cursor) > self::CURSOR_MAX_LENGTH || !preg_match('/^[A-Za-z0-9_-]+$/', $cursor)) {
			throw $this->invalid();
		}
		$token = json_decode((string) base64_decode(strtr($cursor, '-_', '+/'), true), true, 4);
		if (!is_array($token)
			|| ($token['v'] ?? null) !== 1
			|| ($token['e'] ?? null) !== self::ENGINE
			|| ($token['k'] ?? null) !== $this->kind
			|| ($token['f'] ?? null) !== $this->fingerprint
			|| !is_int($token['o'] ?? null) || $token['o'] < 0
			|| !in_array($token['d'] ?? null, array('next', 'prev'), true)
			|| !is_array($token['a'] ?? null) || count($token['a']) !== count($this->keys)
		) {
			throw $this->invalid();
		}
		$anchor = array();
		foreach ($this->keys as $i => $key) {
			$value = $token['a'][$i] ?? null;
			if ($key['type'] === 'int' ? !is_int($value) : (!is_string($value) || strlen($value) > self::VALUE_MAX_LENGTH)) {
				throw $this->invalid();
			}
			$anchor[] = $value;
		}
		return array('o' => $token['o'], 'd' => $token['d'], 'a' => $anchor);
	}

	private function invalid()
	{
		return new Search_cursor_exception('The cursor does not belong to this search; start again from the first page.');
	}
}

/**
 * The paging of the database search drivers (Catalog_search_mysql, Catalog_search_sqlsrv): a Catalog_db_paging with the
 * driver's parameters and config/catalog_search, its ORDER BY/LIMIT/seek condition on the query builder, and the sort
 * keys of a variable search. Each driver writes its own study_paging() (its sort columns differ).
 * The driver has $ci, $params, $variable_keywords.
 */
trait Catalog_db_paging_driver
{
	/**
	 * A Catalog_db_paging for this search (parameters, sort and page size), with the max_offset of config/catalog_search.
	 *
	 * @param string $kind studies | variables
	 */
	protected function db_paging($kind, array $keys, $limit, $cursor_allowed=true)
	{
		$this->ci->config->load('catalog_search', FALSE, TRUE);
		$item=$kind==='variables' ? 'catalog_db_variables_max_offset' : 'catalog_db_max_offset';
		$max_offset=$this->ci->config->item($item);
		if ($max_offset===NULL || $max_offset===FALSE || $max_offset==='') {
			$max_offset=40000;
		}

		$params=is_array($this->params) ? $this->params : array();
		$fingerprint=Catalog_db_paging::fingerprint($params, $keys, $limit, $kind);

		return new Catalog_db_paging($this->ci->db, $keys, $kind, $fingerprint, (int) $max_offset, $limit, $cursor_allowed);
	}

	/** ORDER BY and LIMIT of a page, and on a cursor page the seek condition (no OFFSET). */
	protected function apply_paging(Catalog_db_paging $paging, $limit, $offset)
	{
		foreach ($paging->order_by() as $order) {
			$this->ci->db->order_by($order[0].' '.$order[1], '', FALSE);
		}
		if ($paging->by_cursor()) {
			$this->ci->db->where($paging->seek_sql(), NULL, FALSE);
			$this->ci->db->limit($paging->fetch_limit());
		} else {
			$this->ci->db->limit($limit, $offset);
		}
	}

	/**
	 * Whether a variable search has a keyword the driver searches on (its _build_variable_query() is not FALSE): the
	 * keyword can come from variable_keywords or study_keywords, and a too short one is ignored.
	 */
	protected function has_variable_keyword()
	{
		return $this->_build_variable_query() !== FALSE;
	}

	/**
	 * The paging of a variable search: its sort as seek keys, the variable's uid last.
	 *
	 * Without a keyword (a browse), config catalog_db_variable_browse_order 'study' orders by study, then variable
	 * (v.sid, v.uid): an index order, so a page is read from the index at any depth instead of sorting every
	 * published variable. The sort chosen in the UI applies to keyword searches (and to a browse with 'sort').
	 *
	 * @param string $sort_by name | labl | title | nation
	 */
	protected function variable_paging($sort_by, $sort_order, $limit)
	{
		$dir=strtolower($sort_order)==='desc' ? 'desc' : 'asc';
		$keyword=$this->has_variable_keyword();
		$browse_by_study=!$keyword && $this->search_config('catalog_db_variable_browse_order', 'study')!=='sort';

		if ($browse_by_study) {
			$keys=array(
				array('expr'=>'v.sid', 'dir'=>'asc', 'type'=>'int'),
			);
		} else {
			$columns=array('name'=>'v.name', 'labl'=>'v.labl', 'title'=>'surveys.title', 'nation'=>'surveys.nation');
			$keys=array(
				array('expr'=>'COALESCE('.$columns[$sort_by].", '')", 'dir'=>$dir, 'type'=>'str'),
			);
		}
		$keys[]=array('expr'=>'v.uid', 'dir'=>'asc', 'type'=>'int');

		return $this->db_paging('variables', $keys, $limit);
	}

	// -------------------------------------------------------------------------
	// Counts: capped, and cached
	// -------------------------------------------------------------------------

	/** An item of config/catalog_search.php, or $default when it is not set. */
	protected function search_config($item, $default)
	{
		$this->ci->config->load('catalog_search', FALSE, TRUE);
		$value = $this->ci->config->item($item);
		return ($value === NULL || $value === FALSE || $value === '') ? $default : $value;
	}

	/**
	 * Count the rows of a query, up to catalog_db_count_cap: a count reads at most cap+1 rows, so its cost does not
	 * grow with the catalog. 0 = exact.
	 *
	 * @param string $select_sql a SELECT of one named column (no ORDER BY, no LIMIT)
	 * @return array{0: int, 1: bool} [count, whether it stopped at the cap (more rows match)]
	 */
	protected function capped_count($select_sql)
	{
		$cap = (int) $this->search_config('catalog_db_count_cap', 100000);
		if ($cap > 0) {
			$select_sql = $this->ci->db->dbdriver === 'sqlsrv'
				? preg_replace('/^\s*SELECT\s/i', 'SELECT TOP ' . ($cap + 1) . ' ', $select_sql, 1)
				: $select_sql . ' LIMIT ' . ($cap + 1);
		}
		$row = $this->ci->db->query('SELECT COUNT(*) AS matched_count FROM (' . $select_sql . ') capped')->row_array();
		$count = (int) ($row['matched_count'] ?? 0);

		return ($cap > 0 && $count > $cap) ? array($cap, true) : array($count, false);
	}

	/**
	 * A count from $compute, kept in the file cache.
	 *   $always = true: a catalog total (no user input in it), cached for catalog_db_totals_cache_seconds.
	 *   $always = false: a count of one search, cached for catalog_db_count_cache_seconds, and only when computing it
	 *     took catalog_db_count_cache_min_ms or more: cheap counts are not worth a file each (crawlers send endless
	 *     keyword variants).
	 * A FALSE result (a failed query) is not cached.
	 *
	 * @param string $name  what is counted (part of the cache key)
	 * @param array  $parts what the count depends on (part of the cache key)
	 */
	protected function cached_count($name, array $parts, callable $compute, $always = false)
	{
		$ttl = (int) $this->search_config($always ? 'catalog_db_totals_cache_seconds' : 'catalog_db_count_cache_seconds', $always ? 600 : 300);
		if ($ttl <= 0) {
			return $compute();
		}
		$this->ci->load->driver('cache', array('adapter' => 'file'));
		$cache = $this->ci->cache->file->is_supported() ? $this->ci->cache->file : null;
		$key = 'catalog_db_' . $name . '_' . substr(sha1(json_encode(array($this->ci->db->database, $parts))), 0, 20);

		if ($cache !== null) {
			$cached = $cache->get($key);
			if ($cached !== false) {
				return $cached;
			}
		}
		$start = microtime(true);
		$value = $compute();
		$ms = (microtime(true) - $start) * 1000;

		if ($cache !== null && $value !== false
			&& ($always || $ms >= (int) $this->search_config('catalog_db_count_cache_min_ms', 100))) {
			$cache->save($key, $value, $ttl);
		}
		return $value;
	}

	/** The search parameters a count depends on (the paging ones left out), for cached_count(). */
	protected function count_parts()
	{
		$params = is_array($this->params) ? $this->params : array();
		unset($params['cursor'], $params['facet_request'], $params['search_engine'], $params['ci'], $params['debug'],
			$params['page'], $params['offset'], $params['ps'], $params['sort_by'], $params['sort_order'],
			$params['search_fallback']);
		ksort($params);
		return $params;
	}
}
