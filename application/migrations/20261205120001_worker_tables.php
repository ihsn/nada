<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once(APPPATH . 'core/MY_Migration.php');

/**
 * Migration: tables of the NADA worker (cli/worker), the one background process for heavy work.
 *
 * - worker_state: one row per worker slot ('main'). The worker holding the slot keeps a lease on it (lease_until) and
 *   writes a heartbeat; the admin pages read it to show whether the worker runs. stop_requested asks it to exit.
 * - worker_jobs: one-off jobs (job_type + JSON payload) for the handlers listed in config/worker.php, with retries
 *   (attempts, max_attempts, run_after) and an optional dedupe_key (one pending job per key).
 *
 * Skipped when the tables already exist, so it can be run again.
 */
class Migration_Worker_tables extends MY_Migration {

	public function up()
	{
		$this->db->data_cache = array();
		$driver = strtolower((string) $this->db->dbdriver);
		if (strpos($driver, 'mysql') === false && $driver !== 'sqlsrv') {
			$this->emit("  database driver '{$driver}' not handled, skipping\n");
			return;
		}
		$sqlsrv = $driver === 'sqlsrv';

		if ($this->table_exists('worker_state')) {
			$this->emit("  worker_state already exists\n");
		} else {
			$this->assert_db_query($this->db->query($sqlsrv ? $this->sqlsrv_state() : $this->mysql_state()), 'create worker_state');
			$this->emit("  created worker_state\n");
		}

		if ($this->table_exists('worker_jobs')) {
			$this->emit("  worker_jobs already exists\n");
		} else {
			$this->assert_db_query($this->db->query($sqlsrv ? $this->sqlsrv_jobs() : $this->mysql_jobs()), 'create worker_jobs');
			$this->emit("  created worker_jobs\n");
		}

		if ($sqlsrv) {
			$table = $this->db->dbprefix('worker_jobs');
			if (!$this->index_exists($table, 'idx_worker_jobs_due')) {
				$this->assert_db_query($this->db->query('CREATE INDEX idx_worker_jobs_due ON ' . $table . ' (status, run_after, priority)'), 'create idx_worker_jobs_due');
			}
			if (!$this->index_exists($table, 'idx_worker_jobs_dedupe')) {
				$this->assert_db_query($this->db->query('CREATE INDEX idx_worker_jobs_dedupe ON ' . $table . ' (dedupe_key, status)'), 'create idx_worker_jobs_dedupe');
			}
		}
	}

	public function down()
	{
		throw new Exception('Rollback not supported. Restore from database backup if needed.');
	}

	private function mysql_state()
	{
		return 'CREATE TABLE `' . $this->db->dbprefix('worker_state') . '` (
			`name` varchar(64) NOT NULL,
			`worker_id` varchar(64) DEFAULT NULL,
			`host` varchar(255) DEFAULT NULL,
			`pid` int(11) DEFAULT NULL,
			`status` varchar(16) NOT NULL DEFAULT \'stopped\',
			`started` int(11) DEFAULT NULL,
			`heartbeat` int(11) DEFAULT NULL,
			`lease_until` int(11) DEFAULT NULL,
			`current_task` varchar(100) DEFAULT NULL,
			`jobs_done` int(11) NOT NULL DEFAULT 0,
			`stop_requested` tinyint(1) NOT NULL DEFAULT 0,
			`last_error` varchar(500) DEFAULT NULL,
			PRIMARY KEY (`name`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
	}

	private function mysql_jobs()
	{
		return 'CREATE TABLE `' . $this->db->dbprefix('worker_jobs') . '` (
			`id` int(11) NOT NULL AUTO_INCREMENT,
			`job_type` varchar(64) NOT NULL,
			`payload` mediumtext DEFAULT NULL,
			`dedupe_key` varchar(200) DEFAULT NULL,
			`status` varchar(16) NOT NULL DEFAULT \'pending\',
			`priority` smallint(6) NOT NULL DEFAULT 0,
			`attempts` int(11) NOT NULL DEFAULT 0,
			`max_attempts` int(11) NOT NULL DEFAULT 5,
			`run_after` int(11) NOT NULL DEFAULT 0,
			`last_error` varchar(500) DEFAULT NULL,
			`result` mediumtext DEFAULT NULL,
			`created` int(11) NOT NULL,
			`started` int(11) DEFAULT NULL,
			`finished` int(11) DEFAULT NULL,
			PRIMARY KEY (`id`),
			KEY `idx_worker_jobs_due` (`status`, `run_after`, `priority`),
			KEY `idx_worker_jobs_dedupe` (`dedupe_key`, `status`)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
	}

	private function sqlsrv_state()
	{
		return 'CREATE TABLE ' . $this->db->dbprefix('worker_state') . ' (
			name NVARCHAR(64) NOT NULL,
			worker_id NVARCHAR(64) NULL,
			host NVARCHAR(255) NULL,
			pid INT NULL,
			status NVARCHAR(16) NOT NULL CONSTRAINT df_worker_state_status DEFAULT \'stopped\',
			started INT NULL,
			heartbeat INT NULL,
			lease_until INT NULL,
			current_task NVARCHAR(100) NULL,
			jobs_done INT NOT NULL CONSTRAINT df_worker_state_jobs_done DEFAULT 0,
			stop_requested SMALLINT NOT NULL CONSTRAINT df_worker_state_stop DEFAULT 0,
			last_error NVARCHAR(500) NULL,
			CONSTRAINT PK_worker_state PRIMARY KEY (name)
		)';
	}

	private function sqlsrv_jobs()
	{
		return 'CREATE TABLE ' . $this->db->dbprefix('worker_jobs') . ' (
			id INT NOT NULL IDENTITY(1,1),
			job_type NVARCHAR(64) NOT NULL,
			payload NVARCHAR(MAX) NULL,
			dedupe_key NVARCHAR(200) NULL,
			status NVARCHAR(16) NOT NULL CONSTRAINT df_worker_jobs_status DEFAULT \'pending\',
			priority SMALLINT NOT NULL CONSTRAINT df_worker_jobs_priority DEFAULT 0,
			attempts INT NOT NULL CONSTRAINT df_worker_jobs_attempts DEFAULT 0,
			max_attempts INT NOT NULL CONSTRAINT df_worker_jobs_max_attempts DEFAULT 5,
			run_after INT NOT NULL CONSTRAINT df_worker_jobs_run_after DEFAULT 0,
			last_error NVARCHAR(500) NULL,
			result NVARCHAR(MAX) NULL,
			created INT NOT NULL,
			started INT NULL,
			finished INT NULL,
			CONSTRAINT PK_worker_jobs PRIMARY KEY (id)
		)';
	}
}
