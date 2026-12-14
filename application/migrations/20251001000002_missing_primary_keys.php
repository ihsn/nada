<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once(APPPATH . 'core/MY_Migration.php');

/**
 * Migration: primary keys on the tables that were created without one (MySQL only).
 *
 * A Galera cluster needs a primary key on every table. These had none:
 *   migrations      created by the CodeIgniter migration library
 *   schema_version  left over from older NADA versions, no longer used
 *
 * The date is older than the other migrations on purpose: a site that has already run any of
 * them skips this one. Tables that do not exist or already have a primary key are skipped.
 */
class Migration_Missing_primary_keys extends MY_Migration {

	private $keys = array(
		'migrations'     => 'version',
		'schema_version' => 'version',
	);

	public function up()
	{
		if (!in_array($this->db->dbdriver, array('mysql', 'mysqli'), TRUE)) {
			$this->emit("  MySQL only, skipping\n");
			return;
		}

		$this->db->data_cache = array();

		foreach ($this->keys as $table => $column) {
			if (!$this->table_exists($table)) {
				$this->emit("  {$table} does not exist, skipping\n");
				continue;
			}
			if ($this->index_exists($table, 'PRIMARY')) {
				$this->emit("  {$table} already has a primary key\n");
				continue;
			}
			$this->add_primary_key($table, $column);
		}
	}

	private function add_primary_key($table, $column)
	{
		// COUNT(DISTINCT) leaves out NULLs, so this finds both empty and repeated values
		$row = $this->db->query("SELECT COUNT(*) - COUNT(DISTINCT `{$column}`) AS bad FROM `{$table}`")->row();

		if ((int) $row->bad > 0) {
			$this->emit("  NOT added on {$table}: {$column} has empty or repeated values. Add a primary key by hand.\n");
			return;
		}

		// MySQL makes the column NOT NULL itself
		$this->assert_db_query(
			$this->db->query("ALTER TABLE `{$table}` ADD PRIMARY KEY (`{$column}`)"),
			"primary key on {$table}"
		);
		$this->emit("  added the primary key on {$table}\n");
	}

	public function down()
	{
		throw new Exception('Rollback not supported. Restore from database backup if needed.');
	}
}
