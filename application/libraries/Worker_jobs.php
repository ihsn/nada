<?php defined('BASEPATH') OR exit('No direct script access allowed');

require_once APPPATH . 'libraries/Worker_runner.php';

/**
 * One-off jobs for the NADA worker (worker_jobs): add one with push(), and the worker runs it with the handler that
 * config/worker.php names for its type.
 *
 *   $this->load->library('worker_jobs');
 *   $this->worker_jobs->push('example_type', array('sid' => 12), array('dedupe_key' => 'example:12'));
 *
 * A job that throws is tried again after a wait that grows with each try (1, 4, 9 ... minutes, at most an hour), up to
 * its max_attempts; then it stays 'failed' with its last error. Finished jobs are deleted after worker_jobs_keep_days.
 *
 * Long work runs in slices: the handler returns a Worker_job_continuation and the next slice is queued as a new job
 * (same type, priority, max_attempts and dedupe_key). cancel() stops a chain: its pending job is cancelled, and a
 * running slice ends as cancelled and queues no next one.
 *
 * Statuses: pending (waiting, or waiting to be tried again: run_after), running, done, failed, cancelled.
 */
class Worker_jobs implements Worker_task
{
	const PENDING = 'pending';
	const RUNNING = 'running';
	const DONE    = 'done';
	const FAILED  = 'failed';
	const CANCELLED = 'cancelled';

	/** @var CI_Controller */
	private $ci;
	private $last_cleanup = 0;

	public function __construct()
	{
		$this->ci =& get_instance();
		$this->ci->config->load('worker', TRUE);
	}

	private function config($item, $default)
	{
		$config = $this->ci->config->item('worker');
		return isset($config[$item]) ? $config[$item] : $default;
	}

	/**
	 * Add a job.
	 *
	 * @param string $type    a job_type of worker_job_handlers
	 * @param array  $payload what the handler gets (stored as JSON)
	 * @param array  $options priority (lower first, default 0), delay (seconds), max_attempts, dedupe_key (when a
	 *                        pending job has the same key, that job is returned and none is added)
	 * @return int the job id
	 */
	public function push($type, array $payload = array(), array $options = array())
	{
		$type = (string) $type;
		if ($type === '' || strlen($type) > 64) {
			throw new InvalidArgumentException('A job type is 1 to 64 characters.');
		}
		$key = isset($options['dedupe_key']) ? mb_substr((string) $options['dedupe_key'], 0, 200) : null;
		if ($key !== null) {
			$existing = $this->ci->db->select('id')->where('dedupe_key', $key)->where('status', self::PENDING)
				->limit(1)->get('worker_jobs')->row_array();
			if ($existing) {
				return (int) $existing['id'];
			}
		}
		$now = time();
		$this->ci->db->insert('worker_jobs', array(
			'job_type'     => $type,
			'payload'      => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
			'dedupe_key'   => $key,
			'status'       => self::PENDING,
			'priority'     => (int) ($options['priority'] ?? 0),
			'attempts'     => 0,
			'max_attempts' => max(1, (int) ($options['max_attempts'] ?? $this->config('worker_job_max_attempts', 5))),
			'run_after'    => $now + max(0, (int) ($options['delay'] ?? 0)),
			'created'      => $now,
		));
		return (int) $this->ci->db->insert_id();
	}

	/** A job's row, payload and result decoded, or null. */
	public function get($id)
	{
		$row = $this->ci->db->where('id', (int) $id)->get('worker_jobs')->row_array();
		if (!$row) {
			return null;
		}
		$row['payload'] = json_decode((string) $row['payload'], true);
		$row['result'] = $row['result'] !== null ? json_decode((string) $row['result'], true) : null;
		return $row;
	}

	/** Counts by status. */
	public function counts()
	{
		$out = array(self::PENDING => 0, self::RUNNING => 0, self::DONE => 0, self::FAILED => 0, self::CANCELLED => 0, 'due' => 0);
		foreach ($this->ci->db->select('status, COUNT(*) AS n', false)->group_by('status')->get('worker_jobs')->result_array() as $row) {
			$out[$row['status']] = (int) $row['n'];
		}
		$out['due'] = (int) $this->ci->db->where('status', self::PENDING)->where('run_after <=', time())->count_all_results('worker_jobs');
		return $out;
	}

	/** The newest job of a type (by id), payload and result decoded, or null. */
	public function latest($type)
	{
		$row = $this->ci->db->select('id')->where('job_type', (string) $type)->order_by('id', 'DESC')->limit(1)
			->get('worker_jobs')->row_array();
		return $row ? $this->get($row['id']) : null;
	}

	/** Whether a job of this type is waiting or running. */
	public function active($type)
	{
		return $this->ci->db->where('job_type', (string) $type)->where_in('status', array(self::PENDING, self::RUNNING))
			->count_all_results('worker_jobs') > 0;
	}

	/**
	 * Cancel the waiting and running jobs of a type. A running job is not interrupted: it finishes its slice, stays
	 * cancelled, and queues no next slice.
	 *
	 * @return int jobs cancelled
	 */
	public function cancel($type)
	{
		$this->ci->db->where('job_type', (string) $type)->where_in('status', array(self::PENDING, self::RUNNING));
		$this->ci->db->update('worker_jobs', array('status' => self::CANCELLED, 'finished' => time(), 'last_error' => 'cancelled'));
		return $this->ci->db->affected_rows();
	}

	/** Failed jobs back to pending, with their attempts reset. */
	public function retry_failed($type = null)
	{
		$this->ci->db->where('status', self::FAILED);
		if ($type !== null) {
			$this->ci->db->where('job_type', $type);
		}
		$this->ci->db->update('worker_jobs', array('status' => self::PENDING, 'attempts' => 0, 'run_after' => time()));
		return $this->ci->db->affected_rows();
	}

	// -------------------------------------------------------------------------
	// Worker_task: run the due jobs
	// -------------------------------------------------------------------------

	public function run(Worker_context $ctx)
	{
		if (!$this->ci->db->table_exists('worker_jobs')) {
			return 0;
		}
		$this->cleanup();
		$done = 0;
		while ($done < $ctx->batch_size() && !$ctx->should_stop()) {
			$job = $this->claim();
			if ($job === null) {
				break;
			}
			$ctx->heartbeat('job ' . $job['id'] . ' ' . $job['job_type']);
			$this->execute($job, $ctx);
			$done++;
		}
		return $done;
	}

	/** The next due job, marked running (single worker: the conditional update guards a second one all the same). */
	private function claim()
	{
		$now = time();
		$row = $this->ci->db->where('status', self::PENDING)->where('run_after <=', $now)
			->order_by('priority', 'ASC')->order_by('id', 'ASC')->limit(1)->get('worker_jobs')->row_array();
		if (!$row) {
			return null;
		}
		$this->ci->db->where('id', (int) $row['id'])->where('status', self::PENDING);
		$this->ci->db->set('attempts', 'attempts + 1', false);
		$this->ci->db->update('worker_jobs', array('status' => self::RUNNING, 'started' => $now));
		if ($this->ci->db->affected_rows() !== 1) {
			return null;
		}
		$row['attempts'] = (int) $row['attempts'] + 1;
		return $row;
	}

	private function execute(array $job, Worker_context $ctx)
	{
		$handlers = (array) $this->config('worker_job_handlers', array());
		try {
			if (!isset($handlers[$job['job_type']])) {
				throw new RuntimeException('No handler for job type ' . $job['job_type'] . ' (config/worker.php worker_job_handlers)');
			}
			$handler = $this->handler($handlers[$job['job_type']]);
			$payload = json_decode((string) $job['payload'], true);
			$last = 0;
			$ctx->set_progress_handler(function (array $data) use ($job, &$last) {
				if (microtime(true) - $last < 2) {
					return;
				}
				$last = microtime(true);
				$this->ci->db->where('id', (int) $job['id'])->where('status', self::RUNNING);
				$this->ci->db->update('worker_jobs', array('result' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
			});
			try {
				$result = $handler->handle(is_array($payload) ? $payload : array(), $ctx);
			} finally {
				$ctx->set_progress_handler(null);
			}
			$next = $result instanceof Worker_job_continuation ? $result : null;
			if ($next) {
				$result = $next->result;
			}
			// only while still running: a job cancelled meanwhile stays cancelled, and its chain ends
			$this->ci->db->where('id', (int) $job['id'])->where('status', self::RUNNING);
			$this->ci->db->update('worker_jobs', array(
				'status'     => self::DONE,
				'finished'   => time(),
				'last_error' => null,
				'result'     => $result !== null ? json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
			));
			if ($this->ci->db->affected_rows() !== 1) {
				$ctx->log('Job ' . $job['id'] . ' ' . $job['job_type'] . ': cancelled');
				return;
			}
			if ($next) {
				$id = $this->push($job['job_type'], $next->payload, array(
					'priority'     => (int) $job['priority'],
					'max_attempts' => (int) $job['max_attempts'],
					'dedupe_key'   => $job['dedupe_key'],
				));
				$ctx->log('Job ' . $job['id'] . ' ' . $job['job_type'] . ': slice done, continued by job ' . $id);
				return;
			}
			$ctx->log('Job ' . $job['id'] . ' ' . $job['job_type'] . ': done');
		} catch (Throwable $e) {
			$final = (int) $job['attempts'] >= (int) $job['max_attempts'];
			$wait = min(3600, 60 * (int) $job['attempts'] * (int) $job['attempts']);
			$this->ci->db->where('id', (int) $job['id'])->where('status', self::RUNNING);
			$this->ci->db->update('worker_jobs', array(
				'status'     => $final ? self::FAILED : self::PENDING,
				'run_after'  => time() + $wait,
				'finished'   => $final ? time() : null,
				'last_error' => mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, 500),
			));
			$ctx->log('Job ' . $job['id'] . ' ' . $job['job_type'] . ' failed (try ' . $job['attempts'] . ' of ' . $job['max_attempts'] . '): '
				. $e->getMessage() . ($final ? '' : "; again in {$wait} s"));
		}
	}

	private function handler($library)
	{
		$property = strtolower($library);
		if (!isset($this->ci->$property)) {
			$this->ci->load->library($library);
		}
		$handler = $this->ci->$property;
		if (!$handler instanceof Worker_job_handler) {
			throw new RuntimeException("$library is not a Worker_job_handler");
		}
		return $handler;
	}

	/** Delete finished jobs older than worker_jobs_keep_days: at most once an hour. */
	private function cleanup()
	{
		if (time() - $this->last_cleanup < 3600) {
			return;
		}
		$this->last_cleanup = time();
		$days = (int) $this->config('worker_jobs_keep_days', 7);
		if ($days <= 0) {
			return;
		}
		$this->ci->db->where_in('status', array(self::DONE, self::FAILED, self::CANCELLED))->where('finished <', time() - $days * 86400);
		$this->ci->db->delete('worker_jobs');
	}
}
