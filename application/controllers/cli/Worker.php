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
 *   php index.php cli/worker reindex all|studies|citations
 *                                          queue a full Solr reindex in the search index queue (as Admin > Solr)
 *   php index.php cli/worker queue_changes queue what the index tracking says is missing or stale
 *   php index.php cli/worker cancel_reindex remove the queued reindex rows not processed yet (edits stay)
 *   php index.php cli/worker cancel TYPE   cancel the waiting and running jobs of a type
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
		$sync = (int) $status['queue']['sync_pending'];
		echo '  queue: ' . $status['queue']['pending'] . ' pending (' . ($status['queue']['pending'] - $sync) . ' edits, '
			. $sync . ' reindex), ' . $status['queue']['failed'] . " failed\n";

		if ($this->db->table_exists('worker_jobs')) {
			$this->load->library('worker_jobs');
			$c = $this->worker_jobs->counts();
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

	public function reindex($what = '')
	{
		$types = array('all' => 'all', 'studies' => 'survey', 'citations' => 'citation');
		if (!isset($types[$what])) {
			echo "Usage: php index.php cli/worker reindex all|studies|citations\n";
			exit(2);
		}
		$this->load->library('search_index_manager');
		try {
			$counts = $this->search_index_manager->queue_reindex($types[$what]);
		} catch (Exception $e) {
			echo $e->getMessage() . "\n";
			exit(2);
		}
		foreach ($counts as $type => $c) {
			echo $type . ': ' . $c['upsert_full'] . ' queued, ' . $c['upgraded'] . ' queued edits made full, ' . $c['delete'] . " deletes\n";
		}
		echo "The worker processes them (edits first); progress: php index.php cli/worker status\n";
	}

	public function queue_changes()
	{
		$this->load->library('search_index_manager');
		try {
			$counts = $this->search_index_manager->sync('all');
		} catch (Exception $e) {
			echo $e->getMessage() . "\n";
			exit(2);
		}
		foreach ($counts as $type => $c) {
			echo $type . ': ' . $c['upsert_full'] . ' missing queued, ' . $c['delete'] . " deletes\n";
		}
	}

	public function cancel_reindex()
	{
		$this->load->library('search_index_manager');
		echo $this->search_index_manager->cancel_reindex() . " queued reindex rows removed.\n";
	}

	public function cancel($type = '')
	{
		if (!preg_match('/^[a-z0-9_]{1,64}$/', (string) $type)) {
			echo "Usage: php index.php cli/worker cancel JOB_TYPE\n";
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
			. "  php index.php cli/worker reindex all|studies|citations\n"
			. "  php index.php cli/worker queue_changes\n"
			. "  php index.php cli/worker cancel_reindex\n"
			. "  php index.php cli/worker cancel JOB_TYPE\n";
	}
}
