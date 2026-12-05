<?php defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * A task of the NADA worker (config/worker.php worker_tasks): work it looks for every round.
 */
interface Worker_task
{
	/**
	 * Do a bounded amount of the work there is (at most $ctx->batch_size() items, stopping early when
	 * $ctx->should_stop()), and return how many items were done. 0 = nothing to do now.
	 *
	 * @return int
	 */
	public function run(Worker_context $ctx);
}

/**
 * A handler of one-off jobs (config/worker.php worker_job_handlers).
 */
interface Worker_job_handler
{
	/**
	 * Run one job. Throw to fail it (it is tried again later, up to its max_attempts).
	 *
	 * Long work is done in slices: return a Worker_job_continuation, and the next slice is queued as a new job of the
	 * same type (unless this one was cancelled meanwhile). Each slice is short, so a restart or a cancel loses little.
	 *
	 * @param array $payload the job's payload
	 * @return array|Worker_job_continuation|null a result kept with the job, or the next slice
	 */
	public function handle(array $payload, Worker_context $ctx);
}

/**
 * What a job handler returns to have its work continued by a new job: the next slice's payload, and this slice's
 * result (kept with this job).
 */
final class Worker_job_continuation
{
	public $payload;
	public $result;

	public function __construct(array $payload, $result = null)
	{
		$this->payload = $payload;
		$this->result = $result;
	}
}

/**
 * What a task sees of the worker: whether to stop, the lease to keep, where to log.
 */
class Worker_context
{
	/** @var Worker_runner */
	private $runner;
	/** @var callable|null set by Worker_jobs while a job runs */
	private $progress;

	public function __construct(Worker_runner $runner)
	{
		$this->runner = $runner;
	}

	/** Whether the task should stop now: a signal, a stop request, or a time, job or memory limit. */
	public function should_stop()
	{
		return $this->runner->should_stop();
	}

	/** Keep the worker's slot during a long item (cheap: writes at most every few seconds). */
	public function heartbeat($current_task = null)
	{
		$this->runner->heartbeat($current_task);
	}

	public function batch_size()
	{
		return $this->runner->batch_size();
	}

	public function worker_id()
	{
		return $this->runner->worker_id();
	}

	public function log($message)
	{
		$this->runner->log($message);
	}

	/**
	 * A job's progress so far (kept as its result while it runs, for status pages). Cheap: written at most every
	 * 2 seconds. Outside a job: nothing.
	 */
	public function progress(array $data)
	{
		if ($this->progress) {
			call_user_func($this->progress, $data);
		}
	}

	/** @internal Worker_jobs: where progress() goes while a job runs (null after it). */
	public function set_progress_handler(?callable $handler = null)
	{
		$this->progress = $handler;
	}
}

/**
 * The NADA worker's loop: one process for background work (config/worker.php), run by cli/worker.
 *
 * One worker per site at a time: it holds the 'main' slot of worker_state with a lease it renews (a conditional
 * UPDATE, so the same on MySQL and SQL Server). A second worker started meanwhile exits; one started after the lease
 * ran out (the first was killed) takes over.
 *
 * Each round runs every task once. A round with nothing done waits worker_idle_seconds. The worker exits on SIGTERM /
 * SIGINT / Ctrl+C (Windows), on a stop request (cli/worker stop), after worker_max_seconds / worker_max_jobs, past
 * worker_max_memory, or with --once when a round found nothing to do; a service manager then starts it again.
 */
class Worker_runner
{
	const SLOT = 'main';

	/** @var CI_Controller */
	private $ci;
	private $worker_id;
	private $options;
	private $started;
	private $done = 0;
	private $stop = false;
	private $stop_reason = '';
	private $last_beat = 0;
	private $last_stop_check = 0;
	private $tasks = array();
	private $context;
	private $output;

	/**
	 * @param array $options once (bool), max_seconds, max_jobs, max_memory, idle_seconds, batch_size, tasks (names)
	 * @param callable|null $output where log lines go (default: STDOUT)
	 */
	public function __construct(array $options = array(), $output = null)
	{
		$this->ci =& get_instance();
		$this->ci->config->load('worker', TRUE);
		$config = $this->ci->config->item('worker');
		$defaults = array(
			'once'          => false,
			'max_seconds'   => (int) ($config['worker_max_seconds'] ?? 3600),
			'max_jobs'      => (int) ($config['worker_max_jobs'] ?? 5000),
			'max_memory'    => (int) ($config['worker_max_memory'] ?? 0),
			'idle_seconds'  => (float) ($config['worker_idle_seconds'] ?? 3),
			'batch_size'    => (int) ($config['worker_batch_size'] ?? 50),
			'lease_seconds' => (int) ($config['worker_lease_seconds'] ?? 300),
			'tasks'         => null,
		);
		$this->options = array_merge($defaults, array_filter($options, function ($v) { return $v !== null; }));
		$this->worker_id = substr(gethostname() ?: 'host', 0, 40) . ':' . getmypid() . ':' . bin2hex(random_bytes(4));
		$this->output = $output;
		$this->context = new Worker_context($this);

		$registry = (array) ($config['worker_tasks'] ?? array());
		$names = $this->options['tasks'] !== null ? (array) $this->options['tasks'] : array_keys($registry);
		foreach ($names as $name) {
			if (!isset($registry[$name])) {
				throw new InvalidArgumentException("Unknown worker task: $name");
			}
			$this->tasks[$name] = $registry[$name];
		}
	}

	/**
	 * Run until a stop condition.
	 *
	 * @return array{reason: string, done: int, seconds: int}
	 */
	public function run()
	{
		$this->ci->db->save_queries = false; // a long process: CodeIgniter would keep every query in memory
		$this->started = time();
		$this->install_signal_handlers();

		if (!$this->acquire()) {
			$state = $this->state();
			$this->log('Another worker holds the slot (' . ($state['worker_id'] ?? '?') . ', lease until '
				. date('H:i:s', (int) ($state['lease_until'] ?? 0)) . '); exiting.');
			return array('reason' => 'busy', 'done' => 0, 'seconds' => 0);
		}
		$this->log('Worker ' . $this->worker_id . ' started: ' . implode(', ', array_keys($this->tasks)) . ($this->options['once'] ? ' (once)' : ''));

		try {
			while (!$this->should_stop()) {
				$round = 0;
				foreach ($this->tasks as $name => $library) {
					if ($this->should_stop()) {
						break;
					}
					$round += $this->run_task($name, $library);
				}
				$this->done += $round;
				$this->heartbeat(null, true);
				if ($round === 0) {
					if ($this->options['once']) {
						$this->stop_with('nothing left to do');
						break;
					}
					$this->idle($this->options['idle_seconds']);
				}
			}
		} finally {
			$this->release();
		}
		$this->log('Worker stopping: ' . $this->stop_reason . " ({$this->done} items, " . (time() - $this->started) . ' s)');
		return array('reason' => $this->stop_reason, 'done' => $this->done, 'seconds' => time() - $this->started);
	}

	private function run_task($name, $library)
	{
		try {
			$this->heartbeat($name);
			$task = $this->task($library);
			return (int) $task->run($this->context);
		} catch (Throwable $e) {
			$this->log("Task $name failed: " . get_class($e) . ': ' . $e->getMessage());
			log_message('error', "Worker task $name: " . $e->getMessage());
			$this->record_error($name . ': ' . $e->getMessage());
			$this->reconnect();
			return 0;
		}
	}

	private function task($library)
	{
		$property = strtolower($library);
		if (!isset($this->ci->$property)) {
			$this->ci->load->library($library);
		}
		$task = $this->ci->$property;
		if (!$task instanceof Worker_task) {
			throw new RuntimeException("$library is not a Worker_task");
		}
		return $task;
	}

	// -------------------------------------------------------------------------
	// Stop conditions
	// -------------------------------------------------------------------------

	public function should_stop()
	{
		if ($this->stop) {
			return true;
		}
		$o = $this->options;
		if ($o['max_seconds'] > 0 && time() - $this->started >= $o['max_seconds']) {
			return $this->stop_with('ran ' . $o['max_seconds'] . ' s');
		}
		if ($o['max_jobs'] > 0 && $this->done >= $o['max_jobs']) {
			return $this->stop_with('did ' . $o['max_jobs'] . ' items');
		}
		if ($o['max_memory'] > 0 && memory_get_usage(true) >= $o['max_memory']) {
			return $this->stop_with('memory ' . round(memory_get_usage(true) / 1048576) . ' MB');
		}
		// a stop request (cli/worker stop), or the slot lost: read at most every 5 s
		if (time() - $this->last_stop_check >= 5) {
			$this->last_stop_check = time();
			$state = $this->state();
			if (!$state || $state['worker_id'] !== $this->worker_id) {
				return $this->stop_with('the slot was taken by another worker');
			}
			if ((int) $state['stop_requested'] === 1) {
				return $this->stop_with('stop requested');
			}
		}
		return false;
	}

	private function stop_with($reason)
	{
		if (!$this->stop) {
			$this->stop = true;
			$this->stop_reason = $reason;
		}
		return true;
	}

	private function install_signal_handlers()
	{
		if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
			pcntl_async_signals(true);
			$handler = function ($signal) {
				$this->stop_with('signal ' . $signal);
			};
			pcntl_signal(SIGTERM, $handler);
			pcntl_signal(SIGINT, $handler);
		}
		if (function_exists('sapi_windows_set_ctrl_handler')) {
			// NSSM stops a service with Ctrl+C first (AppStopMethodConsole)
			sapi_windows_set_ctrl_handler(function ($event) {
				$this->stop_with('Ctrl+C');
			});
		}
	}

	/** Wait, in short steps, so a signal or stop request ends the wait. */
	private function idle($seconds)
	{
		$until = microtime(true) + max(0.1, (float) $seconds);
		while (microtime(true) < $until && !$this->stop) {
			usleep(200000);
		}
	}

	// -------------------------------------------------------------------------
	// The slot and its lease (worker_state)
	// -------------------------------------------------------------------------

	/** Take the slot: free, its lease ran out, or already this worker's. */
	private function acquire()
	{
		$now = time();
		if (!$this->state()) {
			$this->ci->db->db_debug = false;
			$this->ci->db->insert('worker_state', array('name' => self::SLOT, 'status' => 'stopped', 'jobs_done' => 0, 'stop_requested' => 0));
			$this->ci->db->db_debug = true;
		}
		$this->ci->db->where('name', self::SLOT);
		$this->ci->db->group_start()
			->where('lease_until IS NULL', null, false)
			->or_where('lease_until <', $now)
			->or_where('worker_id', $this->worker_id)
			->group_end();
		$this->ci->db->update('worker_state', array(
			'worker_id'      => $this->worker_id,
			'host'           => substr(gethostname() ?: '', 0, 255),
			'pid'            => getmypid(),
			'status'         => 'running',
			'started'        => $now,
			'heartbeat'      => $now,
			'lease_until'    => $now + $this->options['lease_seconds'],
			'current_task'   => null,
			'jobs_done'      => 0,
			'stop_requested' => 0,
			'last_error'     => null,
		));
		if ($this->ci->db->affected_rows() !== 1) {
			return false;
		}
		$this->last_beat = $now;
		$this->last_stop_check = $now;
		$this->recover_jobs();
		return true;
	}

	/** Jobs left 'running' by a worker that died: back to pending (this worker now holds the only slot). */
	private function recover_jobs()
	{
		if ($this->ci->db->table_exists('worker_jobs')) {
			$this->ci->db->where('status', 'running');
			$this->ci->db->update('worker_jobs', array('status' => 'pending', 'last_error' => 'the worker stopped while it ran'));
		}
	}

	/** Renew the lease and the heartbeat: at most every 5 s unless $force. */
	public function heartbeat($current_task = null, $force = false)
	{
		$now = time();
		if (!$force && $now - $this->last_beat < 5) {
			return;
		}
		$this->last_beat = $now;
		$this->ci->db->where('name', self::SLOT)->where('worker_id', $this->worker_id);
		$this->ci->db->update('worker_state', array(
			'heartbeat'    => $now,
			'lease_until'  => $now + $this->options['lease_seconds'],
			'current_task' => $current_task,
			'jobs_done'    => $this->done,
		));
		if ($this->ci->db->affected_rows() === 0 && $this->state()['worker_id'] !== $this->worker_id) {
			$this->stop_with('the slot was taken by another worker');
		}
	}

	private function release()
	{
		try {
			$this->ci->db->where('name', self::SLOT)->where('worker_id', $this->worker_id);
			$this->ci->db->update('worker_state', array(
				'status'         => 'stopped',
				'lease_until'    => null,
				'heartbeat'      => time(),
				'current_task'   => null,
				'jobs_done'      => $this->done,
				'stop_requested' => 0,
			));
		} catch (Throwable $e) {
			// the lease runs out by itself
		}
	}

	private function record_error($message)
	{
		try {
			$this->ci->db->where('name', self::SLOT)->where('worker_id', $this->worker_id);
			$this->ci->db->update('worker_state', array('last_error' => mb_substr($message, 0, 500)));
		} catch (Throwable $e) {
		}
	}

	/** The slot's row, or null. */
	public function state()
	{
		return $this->ci->db->where('name', self::SLOT)->get('worker_state')->row_array() ?: null;
	}

	/** After a task failed: a dropped database connection is opened again. */
	private function reconnect()
	{
		try {
			$this->ci->db->close();
		} catch (Throwable $e) {
		}
		$this->ci->db->conn_id = false;
		$this->ci->db->initialize();
	}

	// -------------------------------------------------------------------------

	public function batch_size()
	{
		return max(1, (int) $this->options['batch_size']);
	}

	public function worker_id()
	{
		return $this->worker_id;
	}

	public function log($message)
	{
		$line = '[' . date('Y-m-d H:i:s') . '] ' . $message;
		if ($this->output !== null) {
			call_user_func($this->output, $line);
		} else {
			fwrite(STDOUT, $line . "\n");
		}
	}

	/** Ask the running worker to exit (it reads the request within a few seconds). */
	public static function request_stop()
	{
		$ci =& get_instance();
		$ci->db->where('name', self::SLOT);
		$ci->db->update('worker_state', array('stop_requested' => 1));
		return $ci->db->affected_rows() > 0;
	}
}
