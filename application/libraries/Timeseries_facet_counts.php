<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Filter lists that narrow to the current selection, for GET .../data/{idno}/filter-options.
 *
 * For each filterable component, counts the observations per code that match every other
 * selected filter (the component's own selection is left out, so its other codes stay
 * choosable). The counts come from MongoDB, so three guards keep this light:
 *
 *   - indicators above indicator_timeseries_contextual_filters_max_rows keep the static lists;
 *   - every query has a time limit; once the request's time budget is spent, the remaining
 *     lists stay static (the client then shows them as it always did);
 *   - results are cached per indicator + selection, until the indicator's data changes
 *     ({@see invalidate()}, called whenever value counts are rebuilt).
 *
 * Output: each filter gains `contextual` (bool); when true, each option gains `match_count`.
 */
class Timeseries_facet_counts {

	const CACHE_PREFIX = 'ts_facets_';

	/** Column types that can be narrowed (indexed filter columns). */
	private static $contextual_column_types = ['geography', 'periodicity', 'dimension', 'indicator_id'];

	/** d[role] names that select a component by column type (role name = column type). */
	private static $d_roles_by_column_type = [
		'geography'   => 'geography',
		'periodicity' => 'periodicity',
	];

	/** @var CI_Controller */
	private $ci;

	public function __construct()
	{
		$this->ci =& get_instance();
		$this->ci->config->load('indicator_timeseries', false, true);
		$this->ci->load->model('Timeseries_mongo_model');
	}

	/**
	 * True when the query carries any observation filter (from, to, d[…], c[…]).
	 *
	 * @param array $query
	 * @return bool
	 */
	public static function query_has_filters(array $query)
	{
		foreach (['from', 'to'] as $k) {
			if (isset($query[$k]) && trim((string) $query[$k]) !== '') {
				return true;
			}
		}
		foreach (['d', 'c'] as $k) {
			if (!isset($query[$k]) || !is_array($query[$k])) {
				continue;
			}
			foreach ($query[$k] as $v) {
				if (trim(is_array($v) ? implode(',', $v) : (string) $v) !== '') {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Add counts for the current selection to static filter options.
	 *
	 * @param array $filters    from Timeseries_value_count_model::get_filter_options()
	 * @param int   $sid
	 * @param int   $dsd_id
	 * @param array $components DSD components
	 * @param array $query      request query (from, to, d[…], c[…]; other keys ignored)
	 * @return array{filters: array, contextual: array{applied: bool, reason: string|null}}
	 */
	public function apply(array $filters, $sid, $dsd_id, array $components, array $query)
	{
		$sid    = (int) $sid;
		$dsd_id = (int) $dsd_id;

		if (!$this->_enabled()) {
			return $this->_static_result($filters, 'disabled');
		}
		$maxRows = (int) $this->_setting('indicator_timeseries_contextual_filters_max_rows', 1000000);
		if ($maxRows > 0 && $this->_total_observations($filters) > $maxRows) {
			return $this->_static_result($filters, 'too_large');
		}

		$query    = $this->_normalize_query($query);
		$cache    = $this->_cache();
		$cacheKey = null;
		$computed = null;
		if ($cache !== null) {
			$cacheKey = self::CACHE_PREFIX . $sid . '_' . $dsd_id . '_' . $this->_version($cache, $sid)
				. '_' . md5(json_encode($query));
			$hit = $cache->get($cacheKey);
			if (is_array($hit) && isset($hit['counts']) && is_array($hit['counts'])) {
				$computed = $hit;
			}
		}
		if ($computed === null) {
			$computed = $this->_compute_counts($filters, $sid, $dsd_id, $components, $query);
			if ($cache !== null) {
				// A timed-out selection is cached briefly too, so repeats do not rerun the slow queries.
				$ttl = $computed['timed_out']
					? 300
					: max(60, (int) $this->_setting('indicator_timeseries_contextual_filters_cache_ttl', 3600));
				$cache->save($cacheKey, $computed, $ttl);
			}
		}

		// Merge counts into the current lists (labels and order are never cached).
		$applied = false;
		foreach ($filters as $i => $facet) {
			$name = isset($facet['component_name']) ? (string) $facet['component_name'] : '';
			$counts = $name !== '' && isset($computed['counts'][$name]) ? $computed['counts'][$name] : null;
			$filters[$i]['contextual'] = is_array($counts);
			if (!is_array($counts)) {
				continue;
			}
			foreach (isset($facet['options']) && is_array($facet['options']) ? $facet['options'] : [] as $j => $opt) {
				$code = isset($opt['code']) ? (string) $opt['code'] : '';
				$filters[$i]['options'][$j]['match_count'] = isset($counts[$code]) ? (int) $counts[$code] : 0;
			}
			$applied = true;
		}

		return [
			'filters'    => $filters,
			'contextual' => [
				'applied' => $applied,
				'reason'  => $computed['timed_out'] ? 'timeout' : null,
			],
		];
	}

	/**
	 * Counts per code for each filter that can narrow, within the request's time budget.
	 *
	 * @return array{counts: array<string, array<string,int>>, timed_out: bool}
	 */
	private function _compute_counts(array $filters, $sid, $dsd_id, array $components, array $query)
	{
		$budgetMs = max(100, (int) $this->_setting('indicator_timeseries_contextual_filters_max_time_ms', 1500));
		$deadline = microtime(true) + $budgetMs / 1000;
		$out      = [];

		foreach ($filters as $facet) {
			$name = isset($facet['component_name']) ? (string) $facet['component_name'] : '';
			$type = isset($facet['column_type']) ? (string) $facet['column_type'] : '';
			$options = isset($facet['options']) && is_array($facet['options']) ? $facet['options'] : [];
			// A single code needs no narrowing: the client hides that filter.
			if ($name === '' || count($options) < 2 || !in_array($type, self::$contextual_column_types, true)) {
				continue;
			}

			$otherQuery  = $this->_query_without_component($query, $name, $type, $components);
			$mongoFilter = $this->ci->Timeseries_mongo_model->build_observation_query_filter($sid, $components, $otherQuery);

			if (array_keys($mongoFilter) === ['sid']) {
				// Nothing else is selected: the static counts are the answer.
				$counts = [];
				foreach ($options as $opt) {
					$counts[(string) $opt['code']] = isset($opt['count']) ? (int) $opt['count'] : 0;
				}
				$out[$name] = $counts;
				continue;
			}

			$remainingMs = (int) floor(($deadline - microtime(true)) * 1000);
			if ($remainingMs < 20) {
				return ['counts' => $out, 'timed_out' => true];
			}
			try {
				$out[$name] = $this->ci->Timeseries_mongo_model->count_codes_for_component(
					$dsd_id,
					$mongoFilter,
					$name,
					$remainingMs
				);
			} catch (\MongoDB\Driver\Exception\ExecutionTimeoutException $e) {
				log_message('info', "Contextual filter counts for sid {$sid} ({$name}) passed the {$budgetMs} ms limit; the rest stay static");
				return ['counts' => $out, 'timed_out' => true];
			}
		}

		return ['counts' => $out, 'timed_out' => false];
	}

	/**
	 * Drop cached results for an indicator (its data changed).
	 *
	 * @param int $sid
	 */
	public function invalidate($sid)
	{
		$cache = $this->_cache();
		if ($cache === null) {
			return;
		}
		// Old entries expire on their own; a new version makes them unreachable now.
		$cache->save(self::CACHE_PREFIX . 'ver_' . (int) $sid, uniqid('', true), 0);
	}

	private function _enabled()
	{
		return (bool) $this->_setting('indicator_timeseries_contextual_filters', true);
	}

	/** Config value, or $default when an older config file does not set it. */
	private function _setting($key, $default)
	{
		$v = $this->ci->config->item($key);
		return $v === null ? $default : $v;
	}

	/**
	 * @param array       $filters
	 * @param string|null $reason
	 */
	private function _static_result(array $filters, $reason)
	{
		foreach ($filters as $i => $facet) {
			$filters[$i]['contextual'] = false;
		}
		return [
			'filters'    => $filters,
			'contextual' => ['applied' => false, 'reason' => $reason],
		];
	}

	/**
	 * Observations in the indicator: the largest per-component total of the static counts
	 * (a key component has a code on every row), so no extra query is needed.
	 */
	private function _total_observations(array $filters)
	{
		$max = 0;
		foreach ($filters as $facet) {
			$sum = 0;
			foreach (isset($facet['options']) && is_array($facet['options']) ? $facet['options'] : [] as $opt) {
				$sum += isset($opt['count']) ? (int) $opt['count'] : 0;
			}
			$max = max($max, $sum);
		}
		return $max;
	}

	/**
	 * Keep only observation filters, in a stable order (cache key) and with `c` always set,
	 * so legacy ?COLUMN= parameters are never read.
	 */
	private function _normalize_query(array $query)
	{
		$out = ['c' => [], 'd' => []];
		foreach (['from', 'to'] as $k) {
			if (isset($query[$k]) && trim((string) $query[$k]) !== '') {
				$out[$k] = trim((string) $query[$k]);
			}
		}
		foreach (['d', 'c'] as $k) {
			if (!isset($query[$k]) || !is_array($query[$k])) {
				continue;
			}
			foreach ($query[$k] as $key => $val) {
				$parts = is_array($val) ? $val : explode(',', (string) $val);
				$parts = array_values(array_unique(array_filter(array_map(function ($p) {
					return trim((string) $p);
				}, $parts), function ($p) {
					return $p !== '';
				})));
				if ($parts === []) {
					continue;
				}
				sort($parts, SORT_STRING);
				$out[$k][(string) $key] = implode(',', $parts);
			}
			ksort($out[$k], SORT_STRING);
		}
		ksort($out, SORT_STRING);
		return $out;
	}

	/**
	 * The query without the component's own selection (d[role] or c[COLUMN]).
	 */
	private function _query_without_component(array $query, $name, $column_type, array $components)
	{
		if (isset(self::$d_roles_by_column_type[$column_type])) {
			unset($query['d'][self::$d_roles_by_column_type[$column_type]]);
		}
		foreach (array_keys($query['c']) as $key) {
			if ($this->ci->Timeseries_mongo_model->resolve_dsd_component_name((string) $key, $components) === $name) {
				unset($query['c'][$key]);
			}
		}
		return $query;
	}

	/**
	 * @return object|null CI file cache adapter
	 */
	private function _cache()
	{
		$this->ci->load->driver('cache', ['adapter' => 'file']);
		return $this->ci->cache->file->is_supported() ? $this->ci->cache->file : null;
	}

	private function _version($cache, $sid)
	{
		$key = self::CACHE_PREFIX . 'ver_' . (int) $sid;
		$ver = $cache->get($key);
		if (!is_string($ver) || $ver === '') {
			$ver = uniqid('', true);
			$cache->save($key, $ver, 0);
		}
		return md5($ver);
	}
}
