<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once(APPPATH . 'core/MY_Migration.php');

/**
 * Migration: the outcome of a catalog search on its sitelogs row (logtype 'search'), written after the search ran:
 *
 * - found        results found (a lower bound when the count stops at its cap)
 * - engine       the engine asked: database, solr or nada_ai
 * - duration_ms  how long the search took
 * - status       ok | fallback (another engine answered: Solr down, nada-ai unavailable) | paging (a page or cursor
 *                the search could not serve) | failed
 *
 * Nullable columns added at the end: rows written before keep NULL. On SQL Server and MySQL 8 this is a change of
 * the table definition only, without copying the table; MariaDB and older MySQL copy it (sitelogs can be large).
 * Skipped for the columns that already exist, so it can be run again.
 */
class Migration_Sitelogs_search_outcome extends MY_Migration {

	private $columns = array(
		'found'       => array('INT NULL', 'INT NULL'),
		'engine'      => array('VARCHAR(16) NULL', 'VARCHAR(16) NULL'),
		'duration_ms' => array('INT NULL', 'INT NULL'),
		'status'      => array('VARCHAR(16) NULL', 'VARCHAR(16) NULL'),
	);

	public function up()
	{
		$driver = strtolower((string) $this->db->dbdriver);
		if (strpos($driver, 'mysql') === false && $driver !== 'sqlsrv') {
			$this->emit("  database driver '{$driver}' not handled, skipping\n");
			return;
		}
		if (!$this->table_exists('sitelogs')) {
			$this->emit("  sitelogs is missing, skipping\n");
			return;
		}
		$sqlsrv = $driver === 'sqlsrv';
		$table = $this->db->dbprefix('sitelogs');
		foreach ($this->columns as $column => $types) {
			if ($sqlsrv ? $this->sqlsrv_has_column($table, $column) : $this->column_exists('sitelogs', $column)) {
				$this->emit("  sitelogs.{$column} already exists\n");
				continue;
			}
			$sql = $sqlsrv
				? 'ALTER TABLE ' . $table . ' ADD ' . $column . ' ' . $types[1]
				: 'ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $types[0];
			$this->assert_db_query($this->db->query($sql), 'add sitelogs.' . $column);
			$this->emit("  added sitelogs.{$column}\n");
		}
		$this->forget_table_cache();
	}

	public function down()
	{
		throw new Exception('Rollback not supported. Restore from database backup if needed.');
	}
}
