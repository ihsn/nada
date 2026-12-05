<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once APPPATH . 'libraries/Worker_runner.php';

/**
 * The NADA worker: one background process for heavy work (config/worker.php). Run it as a service, or from cron /
 * Task Scheduler with --once; see install/WORKER_SERVICE.md.
 *
 *   php index.php cli/worker run [--once] [--max-time=SECONDS] [--max-jobs=N] [--tasks=search_index,jobs]
 *       Work until stopped. --once: until nothing is left, then exit. A second worker exits at once while the first
 *       holds the slot. Exit code 0; 3 when another worker holds the slot.
 *   php index.php cli/worker status        the worker's slot, the search index queue and the jobs
 *   php index.php cli/worker stop          ask the running worker to exit (within a few seconds)
 *   php index.php cli/worker retry_failed  failed jobs back to pending
 *   php index.php cli/worker solr_index all|studies|variables|citations|survey [SID]
 *                                          queue a Solr reindex for the worker (as Admin > Solr, "Run in the background")
 *   php index.php cli/worker cancel TYPE   cancel the waiting and running jobs of a type (solr_index)
 */
class Worker extends CI_Controller
{
	public function __construct()
	{
		if (php_sapi_name() !== 'cli') {
			die("This controller can only be accessed from the command line.\n");
		}
		parent::__construct();
		// the template library expects a web request (as the other CLI controllers)
		set_time_limit(0);
	}

	public function index()
	{
		$this->usage();
	}

	public function run(...$args)
	{
		if (!$this->db->table_exists('worker_state')) {
			echo "The worker tables are missing: run the migrations (php index.php cli/migrate latest).\n";
			exit(2);
		}
		$options = array();
		foreach ($args as $arg) {
			if ($arg === '--once') {
				$options['once'] = true;
			} elseif (preg_match('/^--max-time=(\d+)$/', $arg, $m)) {
				$options['max_seconds'] = (int) $m[1];
			} elseif (preg_match('/^--max-jobs=(\d+)$/', $arg, $m)) {
				$options['max_jobs'] = (int) $m[1];
			} elseif (preg_match('/^--tasks=([a-z_,]+)$/', $arg, $m)) {
				$options['tasks'] = array_filter(explode(',', $m[1]));
			} else {
				echo "Unknown option: $arg\n";
				$this->usage();
				exit(2);
			}
		}
		$runner = new Worker_runner($options);
		$result = $runner->run();
		exit($result['reason'] === 'busy' ? 3 : 0);
	}

	public function status()
	{
		$this->load->library('search_index_manager');
		$worker = $this->search_index_manager->worker_status();
		echo "Worker\n";
		if ($worker === null) {
			echo "  the worker tables are missing: run the migrations\n";
		} else {
			echo '  ' . ($worker['running'] ? 'running' : 'not running');
			if ($worker['heartbeat_at']) {
				echo ', last heartbeat ' . date('Y-m-d H:i:s', $worker['heartbeat_at']) . ' (' . (time() - $worker['heartbeat_at']) . ' s ago)';
			}
			echo "\n";
			if (!empty($worker['host'])) {
				echo '  host ' . $worker['host'] . ', started ' . ($worker['started_at'] ? date('Y-m-d H:i:s', $worker['started_at']) : '-')
					. ', items done ' . $worker['jobs_done'] . ($worker['current_task'] ? ', now: ' . $worker['current_task'] : '') . "\n";
			}
			if (!empty($worker['last_error'])) {
				echo '  last error: ' . $worker['last_error'] . "\n";
			}
		}

		$status = $this->search_index_manager->status();
		echo "Search index (" . $status['index_engine'] . ", processing " . $status['processing'] . ")\n";
		echo '  queue: ' . $status['queue']['pending'] . ' pending, ' . $status['queue']['failed'] . " failed\n";

		if ($this->db->table_exists('worker_jobs')) {
			$this->load->library('worker_jobs');
			$c = $this->worker_jobs->counts();
			$this->load->library('solr_index_job');
			$run = $this->solr_index_job->latest();
			if ($run) {
				echo "Solr reindex (job solr_index)\n  " . $run['status'] . ': ' . implode(', ', array_map(function ($part) use ($run) {
					return $part . ' ' . number_format((int) ($run['done'][$part] ?? 0)) . (isset($run['totals'][$part]) ? '/' . number_format((int) $run['totals'][$part]) : '');
				}, $run['parts'])) . ', started ' . date('Y-m-d H:i:s', $run['started_at'])
					. ($run['last_error'] ? "\n  last error: " . $run['last_error'] : '') . "\n";
			}
			echo "Jobs\n  {$c['pending']} pending ({$c['due']} due), {$c['running']} running, {$c['done']} done, {$c['failed']} failed, {$c['cancelled']} cancelled\n";
		}
	}

	public function stop()
	{
		echo Worker_runner::request_stop() ? "Stop requested: the worker exits within a few seconds.\n" : "No worker slot yet.\n";
	}

	public function retry_failed()
	{
		$this->load->library('worker_jobs');
		echo $this->worker_jobs->retry_failed() . " failed jobs back to pending.\n";
	}

	public function solr_index($what = '', $sid = null)
	{
		$this->load->library('solr_index_job');
		try {
			$id = $this->solr_index_job->queue((string) $what, $sid);
		} catch (Exception $e) {
			echo $e->getMessage() . "\n";
			exit(2);
		}
		$run = $this->solr_index_job->latest();
		echo "Queued as job $id: " . implode(', ', array_map(function ($part) use ($run) {
			return $part . ' ' . number_format((int) $run['totals'][$part]);
		}, $run['parts'])) . ".\nThe worker runs it; progress: php index.php cli/worker status\n";
	}

	public function cancel($type = '')
	{
		if (!preg_match('/^[a-z0-9_]{1,64}$/', (string) $type)) {
			echo "Usage: php index.php cli/worker cancel JOB_TYPE (e.g. solr_index)\n";
			exit(2);
		}
		$this->load->library('worker_jobs');
		echo $this->worker_jobs->cancel($type) . " jobs cancelled (a running one finishes its slice first).\n";
	}

	private function usage()
	{
		echo "Usage:\n"
			. "  php index.php cli/worker run [--once] [--max-time=SECONDS] [--max-jobs=N] [--tasks=search_index,jobs]\n"
			. "  php index.php cli/worker status\n"
			. "  php index.php cli/worker stop\n"
			. "  php index.php cli/worker retry_failed\n"
			. "  php index.php cli/worker solr_index all|studies|variables|citations|survey [SID]\n"
			. "  php index.php cli/worker cancel JOB_TYPE\n";
	}
}
