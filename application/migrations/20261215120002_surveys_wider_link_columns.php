<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once(APPPATH . 'core/MY_Migration.php');

/**
 * Migration: wider link columns on surveys
 *
 * Dataset_model::validate_options() accepts 500 characters for link_da and 300 for the other links, but the columns
 * held 255: a longer link passed validation and then failed in the database.
 *
 * Only the length changes: each column keeps its type, collation, nullability and comment. A column that is already
 * as wide is skipped, so the migration can be run again.
 */
class Migration_Surveys_wider_link_columns extends MY_Migration {

	private $widths = array(
		'link_da'            => 500,
		'link_study'         => 300,
		'link_indicator'     => 300,
		'link_technical'     => 300,
		'link_questionnaire' => 300,
	);

	public function up()
	{
		$driver = strtolower((string) $this->db->dbdriver);
		$is_mysql = strpos($driver, 'mysql') !== false;
		if (!$is_mysql && $driver !== 'sqlsrv') {
			$this->emit("  database driver '{$driver}' not handled, skipping\n");
			return;
		}

		$table = $this->db->dbprefix('surveys');
		foreach ($this->widths as $column => $width) {
			$info = $this->column_info($table, $column, $is_mysql);
			if (!$info) {
				$this->emit("  surveys.{$column} does not exist, skipping\n");
				continue;
			}
			$type = strtolower($info['data_type']);
			$current = (int) $info['len'];
			// text and (max) columns, and columns a site has already widened, stay as they are
			if (!in_array($type, array('varchar', 'nvarchar'), true) || $current === -1 || $current >= $width) {
				$this->emit("  surveys.{$column} is already wide enough\n");
				continue;
			}

			$sql = $is_mysql
				? "ALTER TABLE `{$table}` MODIFY COLUMN `{$column}` {$type}({$width}) CHARACTER SET {$info['cs']}"
				: "ALTER TABLE [{$table}] ALTER COLUMN [{$column}] {$type}({$width})";
			$sql .= ' COLLATE ' . $info['coll'] . ($info['nullable'] === 'NO' ? ' NOT NULL' : ' NULL');
			// MODIFY drops the column comment unless it is repeated
			if ($is_mysql && (string) $info['comment'] !== '') {
				$sql .= ' COMMENT ' . $this->db->escape($info['comment']);
			}

			$this->assert_db_query($this->db->query($sql), "widen surveys.{$column}");
			$this->emit("  widened surveys.{$column} to {$type}({$width})\n");
		}
	}

	private function column_info($table, $column, $is_mysql)
	{
		$query = $this->db->query(
			'SELECT DATA_TYPE AS data_type, CHARACTER_MAXIMUM_LENGTH AS len, IS_NULLABLE AS nullable,
				CHARACTER_SET_NAME AS cs, COLLATION_NAME AS coll' . ($is_mysql ? ', COLUMN_COMMENT AS comment' : '') . '
			 FROM INFORMATION_SCHEMA.COLUMNS
			 WHERE TABLE_SCHEMA = ' . ($is_mysql ? 'DATABASE()' : 'SCHEMA_NAME()') . ' AND TABLE_NAME = ? AND COLUMN_NAME = ?',
			array($table, $column)
		);
		$this->assert_db_query($query, "read surveys.{$column}");

		return $query->row_array();
	}

	public function down()
	{
		throw new Exception('Rollback not supported. Restore from database backup if needed.');
	}
}
