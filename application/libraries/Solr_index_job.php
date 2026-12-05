<?php defined('BASEPATH') OR exit('No direct script access allowed');

require_once APPPATH . 'libraries/Worker_runner.php';

/**
 * Solr indexing in the NADA worker (job type solr_index, config/worker.php): a full reindex of studies, variables
 * and/or citations, or one study, started from Admin > Solr or with queue().
 *
 * The work runs in slices of about solr_worker_slice_seconds (30): each slice indexes batches by id from where the
 * last one stopped, then returns the next slice (Worker_job_continuation). A restart of the worker repeats at most
 * one slice (indexing overwrites documents, so that is harmless), and cancelling ends the chain after the slice that
 * runs. Each part is committed when it is finished. The progress is in the newest job's payload (latest()).
 *
 * Payload: run (an id for the whole run), parts (studies, variables, citations or survey, in order), part (the
 * current one), after (the last id done in it), sid (for survey), done (counts per part), totals (rows in the
 * database per part, when queued), started (time), starts (when each part started).
 *
 * Tracking (Search_index_manager::record_indexed()): each batch of studies or citations, the one study, and the end
 * of the variables part are recorded in search_index_state, and the queued changes they covered are removed.
 */
class Solr_index_job implements Worker_job_handler
{
	const JOB_TYPE = 'solr_index';
	const PARTS = array('studies', 'variables', 'citations');

	/** @var CI_Controller */
	private $ci;

	public function __construct()
	{
		$this->ci =& get_instance();
	}

	/**
	 * Queue a run. $what: all, studies, variables, citations, or survey (with $sid).
	 *
	 * @return int the job id
	 * @throws InvalidArgumentException a bad $what or $sid; RuntimeException when a run is already queued or running
	 */
	public function queue($what, $sid = null)
	{
		$this->ci->load->library('worker_jobs');
		if ($what === 'all') {
			$parts = self::PARTS;
		} elseif (in_array($what, self::PARTS, true)) {
			$parts = array($what);
		} elseif ($what === 'survey') {
			$sid = (int) $sid;
			if ($sid <= 0 || !$this->ci->db->where('id', $sid)->count_all_results('surveys')) {
				throw new InvalidArgumentException('No study with this id.');
			}
			$parts = array('survey');
		} else {
			throw new InvalidArgumentException('Index what: all, studies, variables, citations or survey.');
		}
		if ($this->ci->worker_jobs->active(self::JOB_TYPE)) {
			throw new RuntimeException('A background indexing run is already queued or running.');
		}

		$totals = array();
		foreach ($parts as $part) {
			$totals[$part] = $this->database_total($part, $sid);
		}
		return $this->ci->worker_jobs->push(self::JOB_TYPE, array(
			'run'     => bin2hex(random_bytes(6)),
			'what'    => $what,
			'parts'   => $parts,
			'part'    => $parts[0],
			'after'   => 0,
			'sid'     => $what === 'survey' ? $sid : null,
			'done'    => array_fill_keys($parts, 0),
			'totals'  => $totals,
			'started' => time(),
		), array('dedupe_key' => self::JOB_TYPE, 'max_attempts' => 5));
	}

	/**
	 * Whether indexing from the browser (and Clear index) must wait: a run is queued or running AND a worker is
	 * running, so it is being worked on or about to be. A run queued while no worker runs blocks nothing: the
	 * browser can still index (and the run starts with the worker, unless cancelled).
	 */
	public function blocking()
	{
		if (!$this->ci->db->table_exists('worker_jobs')) {
			return false;
		}
		$this->ci->load->library('worker_jobs');
		if (!$this->ci->worker_jobs->active(self::JOB_TYPE)) {
			return false;
		}
		$this->ci->load->library('search_index_manager');
		$worker = $this->ci->search_index_manager->worker_status();
		return !empty($worker['running']);
	}

	/**
	 * The newest run, for the admin page: what, status, part, counts, error, times. null when none was queued.
	 */
	public function latest()
	{
		$this->ci->load->library('worker_jobs');
		$job = $this->ci->worker_jobs->latest(self::JOB_TYPE);
		if (!$job) {
			return null;
		}
		$p = is_array($job['payload']) ? $job['payload'] : array();
		$status = $job['status'];
		$finished = $status === 'done' && $job['result'] !== null && !empty($job['result']['finished']);
		// the newest counts: a finished slice's result, or the progress a running one reports
		$done = (array) ($p['done'] ?? array());
		$part = $p['part'] ?? null;
		$after = (int) ($p['after'] ?? 0);
		if (in_array($status, array('done', 'running'), true) && is_array($job['result']) && isset($job['result']['done'])) {
			$done = (array) $job['result']['done'];
			$part = $job['result']['part'] ?? $part;
			$after = (int) ($job['result']['after'] ?? $after);
		}
		return array(
			'job_id'      => (int) $job['id'],
			'run'         => $p['run'] ?? null,
			'what'        => $p['what'] ?? null,
			'sid'         => $p['sid'] ?? null,
			'parts'       => $p['parts'] ?? array(),
			'part'        => $part,
			'after'       => $after,
			'done'        => $done,
			'totals'      => $p['totals'] ?? array(),
			// pending | running | waiting (to be tried again) | finished | failed | cancelled
			'status'      => $finished ? 'finished'
				: ($status === 'done' ? 'running'   // a slice finished, the next one is being queued
				: ($status === 'pending' && (int) $job['attempts'] > 0 ? 'waiting' : $status)),
			'attempts'    => (int) $job['attempts'],
			'last_error'  => $status === 'cancelled' ? null : $job['last_error'],
			'started_at'  => isset($p['started']) ? (int) $p['started'] : (int) $job['created'],
			'updated_at'  => (int) ($job['finished'] ?: ($job['started'] ?: $job['created'])),
			'run_after'   => (int) $job['run_after'],
		);
	}

	public function handle(array $payload, Worker_context $ctx)
	{
		$this->ci->load->library('solr_manager');
		if (!$this->ci->solr_manager->ping()) {
			throw new RuntimeException('Solr does not answer.');
		}
		$parts = array_values(array_intersect((array) ($payload['parts'] ?? array()), array_merge(self::PARTS, array('survey'))));
		$part = $payload['part'] ?? null;
		if (!$parts || !in_array($part, $parts, true)) {
			throw new InvalidArgumentException('Bad solr_index payload.');
		}
		$after = max(0, (int) ($payload['after'] ?? 0));
		$done = (array) ($payload['done'] ?? array());
		$starts = (array) ($payload['starts'] ?? array());
		if (!isset($starts[$part])) {
			$starts[$part] = time();
		}
		$this->ci->load->library('search_index_manager');
		$slice = $this->ci->config->item('solr_worker_slice_seconds');
		$slice = $slice === null || $slice === '' ? 30 : max(0, (int) $slice); // 0: one batch per slice
		$until = microtime(true) + $slice;

		while (true) {
			$from = $after;
			$since = time();
			$more = $this->batch($part, $after, $payload, $rows);
			$this->track($part, $from, $after, $since, $rows, $more, $parts, $starts, $payload);
			$done[$part] = (int) ($done[$part] ?? 0) + $rows;
			$ctx->heartbeat('solr_index ' . $part . ($after ? ' after ' . $after : ''));
			$ctx->progress(array('part' => $part, 'after' => $after, 'done' => $done));

			if (!$more) {
				$this->ci->solr_manager->commit_index_changes();
				$ctx->log('solr_index: ' . $part . ' done (' . $done[$part] . ')');
				$i = array_search($part, $parts, true);
				if (!isset($parts[$i + 1])) {
					return array('finished' => true, 'done' => $done);
				}
				$part = $parts[$i + 1];
				$after = 0;
				$starts[$part] = time();
			}
			if (microtime(true) >= $until || $ctx->should_stop()) {
				break;
			}
		}
		return new Worker_job_continuation(
			array('part' => $part, 'after' => $after, 'done' => $done, 'starts' => $starts) + $payload,
			array('part' => $part, 'after' => $after, 'done' => $done)
		);
	}

	/**
	 * Record a batch in the search index tracking: the ids ($from, $through] of studies or citations, the one study,
	 * or - when the variables part has just finished - every study's variables (and the full refreshes, when this
	 * run did the studies before them).
	 */
	private function track($part, $from, $through, $since, $rows, $more, array $parts, array $starts, array $payload)
	{
		$m = $this->ci->search_index_manager;
		switch ($part) {
			case 'studies':
				if ($rows > 0) {
					$m->record_indexed('survey', $from, $through, $since, array(Search_index_manager::CLASS_PARTIAL));
				}
				return;
			case 'citations':
				if ($rows > 0) {
					$m->record_indexed('citation', $from, $through, $since,
						array(Search_index_manager::CLASS_PARTIAL, Search_index_manager::CLASS_FULL));
				}
				return;
			case 'survey':
				$sid = (int) $payload['sid'];
				$m->record_indexed('survey', $sid - 1, $sid, $since, array(Search_index_manager::CLASS_PARTIAL,
					Search_index_manager::CLASS_FULL, Search_index_manager::CLASS_VARIABLES));
				return;
			case 'variables':
				if ($more) {
					return;
				}
				// the whole pass: every study's variables were read after the part started
				$m->record_indexed('survey', null, null, (int) $starts['variables'], array(Search_index_manager::CLASS_VARIABLES));
				if (in_array('studies', $parts, true) && isset($starts['studies'])) {
					// studies then variables: a full refresh changed before the studies part is covered by both
					$m->record_indexed('survey', null, null, min((int) $starts['studies'], (int) $starts['variables']),
						array(Search_index_manager::CLASS_FULL));
				}
				return;
		}
	}

	/**
	 * Index one batch of a part after $after (by id), moving $after on. Returns whether the part has more.
	 */
	private function batch($part, &$after, array $payload, &$rows)
	{
		$rows = 0;
		$solr = $this->ci->solr_manager;
		switch ($part) {
			case 'studies':
				$r = $solr->import_surveys_batch($after, 50, false);
				break;
			case 'variables':
				$r = $solr->import_variables_batch($after, 1000, false);
				break;
			case 'citations':
				$r = $solr->import_citations_batch($after, 1000, false);
				break;
			case 'survey':
				// one study and its variables (stale variable documents deleted by id)
				$solr->import_single_survey((int) $payload['sid']);
				$rows = (int) $this->ci->db->where('sid', (int) $payload['sid'])->count_all_results('variables') + 1;
				return false;
			default:
				return false;
		}
		if (!$r || empty($r['rows_processed']) || empty($r['last_row_id'])) {
			return false;
		}
		$rows = (int) $r['rows_processed'];
		$after = (int) $r['last_row_id'];
		return true;
	}

	private function database_total($part, $sid)
	{
		switch ($part) {
			case 'studies':   return (int) $this->ci->db->count_all('surveys');
			case 'variables': return (int) $this->ci->db->count_all('variables');
			case 'citations': return (int) $this->ci->db->count_all('citations');
			case 'survey':    return (int) $this->ci->db->where('sid', (int) $sid)->count_all_results('variables') + 1;
		}
		return 0;
	}
}
