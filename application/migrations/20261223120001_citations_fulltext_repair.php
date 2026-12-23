<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once(APPPATH . 'core/MY_Migration.php');

/**
 * Recreate the citations full-text index(es) when they are missing.
 *
 * Migrations 20261111120001 (citations_csl) and 20261112120001 (citations_drop_legacy) drop the citations
 * full-text index on SQL Server and recreate it in a later step. A run that stopped between the two left
 * upgraded databases without it, and every keyword search then failed with "Cannot use a CONTAINS or
 * FREETEXT predicate on table ... because it is not full-text indexed". Safe to run on any database:
 * it only creates what is missing.
 *
 * SQL Server: one full-text index on (title, container_title, authors_text, search_text, notes), as in
 * install/schema.sqlsrv.sql. MySQL: ft_cit_core and ft_cit_search, as in install/schema.mysql.sql.
 */
class Migration_Citations_fulltext_repair extends MY_Migration {

	/** Columns the SQL Server searches name (Citation_search_sqlsrv, Citation_model::search_duplicates) */
	private $sqlsrv_columns = array('title', 'container_title', 'authors_text', 'search_text', 'notes');

	public function up()
	{
		if (!$this->table_exists('citations')) {
			$this->emit("citations table not found; nothing to do\n");
			return;
		}
		foreach (array('title', 'container_title', 'authors_text', 'search_text') as $column) {
			if (!$this->sqlsrv_has_column('citations', $column)) {
				$this->emit("citations.{$column} not found (CSL migration not applied); skipping\n");
				return;
			}
		}

		$driver = $this->db->dbdriver;
		if (in_array($driver, array('mysql', 'mysqli'), TRUE)) {
			$this->repair_mysql();
		} elseif ($driver === 'sqlsrv') {
			$this->repair_sqlsrv();
		} else {
			$this->emit("unsupported driver {$driver}; skipping\n");
		}
	}

	public function down()
	{
		// nothing to undo: the index belongs to the schema
	}

	private function repair_mysql()
	{
		$fulltext = array(
			'ft_cit_core'   => '`title`, `container_title`, `authors_text`',
			'ft_cit_search' => '`search_text`',
		);
		foreach ($fulltext as $name => $columns) {
			if ($this->index_exists('citations', $name)) {
				$this->emit("   = {$name} present\n");
				continue;
			}
			$this->assert_db_query(
				$this->db->query('ALTER TABLE `citations` ADD FULLTEXT INDEX `' . $name . '` (' . $columns . ')'),
				$name
			);
			$this->emit("   + {$name}\n");
		}
	}

	private function repair_sqlsrv()
	{
		$row = $this->db->query("SELECT FULLTEXTSERVICEPROPERTY('IsFullTextInstalled') AS installed")->row_array();
		if (empty($row['installed'])) {
			$this->emit("   skipped: Full-Text Search is not installed on this SQL Server; citation keyword search will fail until it is\n");
			return;
		}

		$indexed = $this->sqlsrv_fulltext_columns();
		if ($indexed !== NULL) {
			$missing = array_diff($this->sqlsrv_columns, $indexed);
			if (empty($missing)) {
				$this->emit("   = citations full-text index present\n");
				return;
			}
			// an index from before the CSL layout: rebuild it on the current columns
			$this->assert_db_query($this->db->query('DROP FULLTEXT INDEX ON citations'), 'drop citations full-text index');
			$this->emit('   - citations full-text index (missing ' . implode(', ', $missing) . ")\n");
		}

		$catalogs = $this->db->query('SELECT 1 AS present FROM sys.fulltext_catalogs');
		if (!$catalogs || $catalogs->num_rows() === 0) {
			$this->assert_db_query($this->db->query('CREATE FULLTEXT CATALOG ft AS DEFAULT'), 'CREATE FULLTEXT CATALOG ft');
			$this->emit("   + full-text catalog ft\n");
		}
		if (!$this->index_exists('citations', 'pk_idx_citations')) {
			$this->assert_db_query($this->db->query('CREATE UNIQUE INDEX pk_idx_citations ON dbo.citations(id)'), 'pk_idx_citations');
			$this->emit("   + pk_idx_citations\n");
		}

		$this->assert_db_query(
			$this->db->query('CREATE FULLTEXT INDEX ON citations (' . implode(', ', $this->sqlsrv_columns) . ') KEY INDEX pk_idx_citations'),
			'citations full-text index'
		);
		$this->emit("   + citations full-text index (populates in the background)\n");
	}

	/**
	 * Columns of the citations full-text index, or NULL when the table has none.
	 *
	 * @return string[]|null
	 */
	private function sqlsrv_fulltext_columns()
	{
		$present = $this->db->query("SELECT 1 AS present FROM sys.fulltext_indexes WHERE object_id = OBJECT_ID('citations')");
		if (!$present || $present->num_rows() === 0) {
			return NULL;
		}
		$rows = $this->db->query(
			"SELECT c.name FROM sys.fulltext_index_columns fic
			 JOIN sys.columns c ON c.object_id = fic.object_id AND c.column_id = fic.column_id
			 WHERE fic.object_id = OBJECT_ID('citations')"
		);
		return $rows ? array_column($rows->result_array(), 'name') : array();
	}
}
