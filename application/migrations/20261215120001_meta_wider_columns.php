<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once(APPPATH . 'core/MY_Migration.php');

/**
 * Migration: wider profile columns on meta
 *
 * On SQL Server a varchar length is in bytes, so in a database with a UTF-8 collation an accented name could pass the
 * registration form (which counts characters) and still not fit; the insert into meta then failed. The new widths hold
 * the longest values the forms accept at 4 bytes per character.
 *
 * Only the length changes: each column keeps its type, collation and nullability. A column that is already as wide is
 * skipped, so the migration can be run again.
 */
class Migration_Meta_wider_columns extends MY_Migration {

	private $widths = array(
		'first_name' => 255,
		'last_name'  => 255,
		'company'    => 500,
		'phone'      => 100,
		'country'    => 500,
	);

	public function up()
	{
		$driver = strtolower((string) $this->db->dbdriver);
		$is_mysql = strpos($driver, 'mysql') !== false;
		if (!$is_mysql && $driver !== 'sqlsrv') {
			$this->emit("  database driver '{$driver}' not handled, skipping\n");
			return;
		}

		$table = $this->db->dbprefix('meta');
		foreach ($this->widths as $column => $width) {
			$info = $this->column_info($table, $column, $is_mysql);
			if (!$info) {
				$this->emit("  meta.{$column} does not exist, skipping\n");
				continue;
			}
			$type = strtolower($info['data_type']);
			$current = (int) $info['len'];
			// text and (max) columns, and columns a site has already widened, stay as they are
			if (!in_array($type, array('varchar', 'nvarchar'), true) || $current === -1 || $current >= $width) {
				$this->emit("  meta.{$column} is already wide enough\n");
				continue;
			}

			$sql = $is_mysql
				? "ALTER TABLE `{$table}` MODIFY COLUMN `{$column}` {$type}({$width}) CHARACTER SET {$info['cs']}"
				: "ALTER TABLE [{$table}] ALTER COLUMN [{$column}] {$type}({$width})";
			$sql .= ' COLLATE ' . $info['coll'] . ($info['nullable'] === 'NO' ? ' NOT NULL' : ' NULL');

			$this->assert_db_query($this->db->query($sql), "widen meta.{$column}");
			$this->emit("  widened meta.{$column} to {$type}({$width})\n");
		}
	}

	private function column_info($table, $column, $is_mysql)
	{
		$query = $this->db->query(
			'SELECT DATA_TYPE AS data_type, CHARACTER_MAXIMUM_LENGTH AS len, IS_NULLABLE AS nullable,
				CHARACTER_SET_NAME AS cs, COLLATION_NAME AS coll
			 FROM INFORMATION_SCHEMA.COLUMNS
			 WHERE TABLE_SCHEMA = ' . ($is_mysql ? 'DATABASE()' : 'SCHEMA_NAME()') . ' AND TABLE_NAME = ? AND COLUMN_NAME = ?',
			array($table, $column)
		);
		$this->assert_db_query($query, "read meta.{$column}");

		return $query->row_array();
	}

	public function down()
	{
		throw new Exception('Rollback not supported. Restore from database backup if needed.');
	}
}
