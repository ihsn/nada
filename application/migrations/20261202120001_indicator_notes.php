<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once(APPPATH . 'core/MY_Migration.php');

/**
 * Migration: table indicator_notes for indicator (timeseries) data notes published from the Metadata Editor.
 *
 * One row per note, same columns as the editor's indicator_notes:
 * - dims NULL: the note is attached through a footnote column in the data, which holds note_idno.
 * - dims '{}' and no time range: a note on all of the indicator's data.
 * - otherwise: the note applies to the rows matching dims ({column: [codes]}) and the time range.
 *
 * note_idno is unique per study when set (SQL Server: filtered unique index, so many notes can have none).
 * sid references surveys.id with ON DELETE CASCADE; on MySQL the key is added only when surveys is InnoDB.
 *
 * Skipped when the table already exists, so it can be run again.
 */
class Migration_Indicator_notes extends MY_Migration {

	public function up()
	{
		$this->db->data_cache = array();

		if ($this->table_exists('indicator_notes')) {
			$this->emit("  indicator_notes already exists\n");
		} else {
			$this->create_table();
		}
		if (strtolower((string) $this->db->dbdriver) === 'sqlsrv' && $this->table_exists('indicator_notes')) {
			$this->sqlsrv_create_indexes();
		}
	}

	public function down()
	{
		throw new Exception('Rollback not supported. Restore from database backup if needed.');
	}

	private function create_table()
	{
		$driver = strtolower((string) $this->db->dbdriver);
		$table = $this->db->dbprefix('indicator_notes');
		$surveys = $this->db->dbprefix('surveys');

		if (strpos($driver, 'mysql') !== false) {
			$fk = '';
			if ($this->mysql_engine($surveys) === 'innodb') {
				$fk = ',
				CONSTRAINT `fk_indicator_notes_sid` FOREIGN KEY (`sid`) REFERENCES `' . $surveys . '` (`id`) ON DELETE CASCADE';
			} else {
				$this->emit("  surveys is not InnoDB: created without the foreign key (notes are deleted with the study in code)\n");
			}
			$sql = 'CREATE TABLE `' . $table . '` (
				`id` int(11) NOT NULL AUTO_INCREMENT,
				`sid` int(11) NOT NULL,
				`note_idno` varchar(50) DEFAULT NULL,
				`type` varchar(50) DEFAULT NULL,
				`note` text NOT NULL,
				`dims` text DEFAULT NULL,
				`time_from` varchar(30) DEFAULT NULL,
				`time_to` varchar(30) DEFAULT NULL,
				`time_start` date DEFAULT NULL,
				`time_end` date DEFAULT NULL,
				`source` varchar(20) NOT NULL DEFAULT \'manual\',
				`sort_order` int(11) NOT NULL DEFAULT 0,
				`created` int(11) DEFAULT NULL,
				`changed` int(11) DEFAULT NULL,
				`created_by` int(11) DEFAULT NULL,
				`changed_by` int(11) DEFAULT NULL,
				PRIMARY KEY (`id`),
				UNIQUE KEY `unq_indicator_notes_idno` (`sid`,`note_idno`),
				KEY `idx_indicator_notes_sid` (`sid`,`sort_order`)' . $fk . '
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
			$this->assert_db_query($this->db->query($sql), 'create indicator_notes');
		} elseif ($driver === 'sqlsrv') {
			$sql = 'CREATE TABLE ' . $table . ' (
				id INT NOT NULL IDENTITY(1,1),
				sid INT NOT NULL,
				note_idno NVARCHAR(50) NULL,
				type NVARCHAR(50) NULL,
				note NVARCHAR(MAX) NOT NULL,
				dims NVARCHAR(MAX) NULL,
				time_from NVARCHAR(30) NULL,
				time_to NVARCHAR(30) NULL,
				time_start DATE NULL,
				time_end DATE NULL,
				source NVARCHAR(20) NOT NULL CONSTRAINT df_indicator_notes_source DEFAULT \'manual\',
				sort_order INT NOT NULL CONSTRAINT df_indicator_notes_sort_order DEFAULT 0,
				created INT NULL,
				changed INT NULL,
				created_by INT NULL,
				changed_by INT NULL,
				CONSTRAINT PK_indicator_notes PRIMARY KEY (id),
				CONSTRAINT ck_indicator_notes_dims_isjson CHECK (dims IS NULL OR ISJSON(dims) = 1),
				CONSTRAINT fk_indicator_notes_sid FOREIGN KEY (sid) REFERENCES ' . $surveys . ' (id) ON DELETE CASCADE
			)';
			$this->assert_db_query($this->db->query($sql), 'create indicator_notes');
		} else {
			$this->emit("  database driver '{$driver}' not handled, skipping\n");
			return;
		}

		$this->emit("  created indicator_notes\n");
	}

	/** SQL Server indexes (separate statements; created when missing, so a failed run can be repeated). */
	private function sqlsrv_create_indexes()
	{
		$table = $this->db->dbprefix('indicator_notes');
		if (!$this->index_exists($table, 'unq_indicator_notes_idno')) {
			$this->assert_db_query($this->db->query(
				'CREATE UNIQUE INDEX unq_indicator_notes_idno ON ' . $table . ' (sid, note_idno) WHERE note_idno IS NOT NULL'
			), 'create unq_indicator_notes_idno');
		}
		if (!$this->index_exists($table, 'idx_indicator_notes_sid')) {
			$this->assert_db_query($this->db->query(
				'CREATE INDEX idx_indicator_notes_sid ON ' . $table . ' (sid, sort_order)'
			), 'create idx_indicator_notes_sid');
		}
	}

	/**
	 * Storage engine of a MySQL table, lower case ('' when unknown).
	 *
	 * @param string $table
	 * @return string
	 */
	private function mysql_engine($table)
	{
		$row = $this->db->query(
			'SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ' . $this->db->escape($table)
		)->row_array();
		return $row && isset($row['engine']) ? strtolower((string) $row['engine']) : '';
	}
}
