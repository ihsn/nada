<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once(APPPATH . 'core/MY_Migration.php');

/**
 * variable_groups: add concepts (JSON list of concept, vocab, uri) and widen the text columns, so that
 * long text and groups with many variables are not cut or rejected.
 *
 * MySQL  : VARCHAR -> TEXT (variables: MEDIUMTEXT)
 * SQLSRV : VARCHAR -> NVARCHAR(MAX), and vgid and group_type to NVARCHAR(45), so non-Latin text is kept
 *
 * Text that was already cut is not restored; publish or import those studies again.
 */
class Migration_Variable_groups_text_columns extends MY_Migration {

	private $text_columns = array('variables', 'variable_groups', 'label', 'universe', 'notes', 'txt', 'definition');

	public function up()
	{
		if (!$this->db->table_exists('variable_groups')) {
			$this->emit('variable_groups does not exist, skipping' . PHP_EOL);
			return;
		}

		$driver = $this->db->dbdriver;
		if (in_array($driver, array('mysql', 'mysqli'))) {
			$this->up_mysql();
		} elseif ($driver === 'sqlsrv') {
			$this->up_sqlsrv();
		} else {
			$this->emit('variable_groups: unsupported driver ' . $driver . ', skipping' . PHP_EOL);
			return;
		}

		$this->forget_table_cache();
	}

	private function up_mysql()
	{
		$result = $this->db->query('SHOW FULL COLUMNS FROM `variable_groups`');
		$this->assert_db_query($result, 'read variable_groups columns');
		$columns = array_column($result->result_array(), NULL, 'Field');

		$sizes = array('text' => 1, 'mediumtext' => 2, 'longtext' => 3);
		$changes = array();

		foreach ($this->text_columns as $name) {
			$target = $name === 'variables' ? 'mediumtext' : 'text';
			if (!isset($columns[$name])) {
				$changes[] = "ADD COLUMN `{$name}` {$target} NULL";
				continue;
			}
			$type = strtolower($columns[$name]['Type']);
			if (isset($sizes[$type]) && $sizes[$type] >= $sizes[$target]) {
				continue;
			}
			$collation = $columns[$name]['Collation'];
			$changes[] = "MODIFY COLUMN `{$name}` {$target}" . ($collation ? " COLLATE {$collation}" : '') . ' NULL';
		}

		if (!isset($columns['concepts'])) {
			$changes[] = 'ADD COLUMN `concepts` text NULL';
		}

		if (empty($changes)) {
			$this->emit('variable_groups is already up to date, skipping' . PHP_EOL);
			return;
		}

		$this->assert_db_query(
			$this->db->query('ALTER TABLE `variable_groups` ' . implode(', ', $changes)),
			'update variable_groups columns'
		);
		$this->emit('Updated variable_groups: ' . implode(', ', $changes) . PHP_EOL);
	}

	private function up_sqlsrv()
	{
		$result = $this->db->query("
			SELECT c.name AS column_name, ty.name AS type_name, c.max_length AS max_length, dc.name AS default_name
			FROM   sys.columns c
			JOIN   sys.tables  t  ON c.object_id = t.object_id
			JOIN   sys.types   ty ON c.user_type_id = ty.user_type_id
			LEFT JOIN sys.default_constraints dc
				ON dc.parent_object_id = c.object_id AND dc.parent_column_id = c.column_id
			WHERE  t.name = 'variable_groups'
		");
		$this->assert_db_query($result, 'read variable_groups columns');
		$columns = array_column($result->result_array(), NULL, 'column_name');

		$targets = array('vgid' => 'NVARCHAR(45)', 'group_type' => 'NVARCHAR(45)');
		foreach (array_merge($this->text_columns, array('concepts')) as $name) {
			$targets[$name] = 'NVARCHAR(MAX)';
		}

		foreach ($targets as $name => $target) {
			if (!isset($columns[$name])) {
				$this->run_sqlsrv("ALTER TABLE variable_groups ADD [{$name}] {$target} NULL", "add variable_groups.{$name}");
				continue;
			}

			$column = $columns[$name];
			if (strtolower($column['type_name']) === 'nvarchar'
				&& ($target === 'NVARCHAR(45)' || (int) $column['max_length'] === -1)) {
				continue;
			}

			// a default blocks ALTER COLUMN; the install files only set DEFAULT NULL, so it is not needed again
			if (!empty($column['default_name'])) {
				$default_name = str_replace(']', ']]', $column['default_name']);
				$this->run_sqlsrv("ALTER TABLE variable_groups DROP CONSTRAINT [{$default_name}]", "drop the default of variable_groups.{$name}");
			}
			$this->run_sqlsrv("ALTER TABLE variable_groups ALTER COLUMN [{$name}] {$target} NULL", "change variable_groups.{$name} to {$target}");
		}
	}

	private function run_sqlsrv($sql, $description)
	{
		$this->assert_db_query($this->db->query($sql), $description);
		$this->emit(ucfirst($description) . PHP_EOL);
	}

	public function down()
	{
		throw new Exception('Rollback not supported. Restore from database backup if needed.');
	}
}
