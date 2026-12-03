<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once(APPPATH . 'core/MY_Migration.php');

/**
 * Migration: facet settings for the Datasets (timeseriesdb) catalog tab, and the
 * ts_database facet renamed to database.
 *
 * 1. Fresh installs seeded the Dataset core facet as ts_database, but the catalog reads
 *    it as database (the archived timeseries migration also added a database row, so
 *    those sites have both). The ts_database row is renamed to database, or removed when
 *    database already exists, and ts_database is replaced by database in every
 *    facets_<type> setting.
 * 2. facets_timeseriesdb is added with the value of facets_all. The Datasets tab already
 *    falls back to facets_all, so the catalog shows the same filters as before.
 *
 * Every step skips work already done, so it can be run again.
 */
class Migration_Facets_timeseriesdb extends MY_Migration {

	public function up()
	{
		$this->db->data_cache = array();

		if ($this->table_exists('facets')) {
			$this->rename_ts_database_facet();
		}
		if ($this->table_exists('configurations')) {
			$this->rename_ts_database_in_settings();
			$this->add_timeseriesdb_setting();
		}
	}

	private function rename_ts_database_facet()
	{
		$old = $this->db->where('name', 'ts_database')->get('facets')->row_array();
		if (!$old) {
			$this->emit("  facets: no ts_database row\n");
			return;
		}

		$new = $this->db->where('name', 'database')->get('facets')->row_array();
		if (!$new) {
			$this->db->where('id', $old['id'])->update('facets', array('name' => 'database'));
			$this->emit("  facets: ts_database renamed to database\n");
			return;
		}

		// Both rows exist. ts_database is a core facet, so it has no indexed terms; drop any
		// that are there so nothing points at the deleted row.
		if ($this->table_exists('survey_facets')) {
			$this->db->where('facet_id', $old['id'])->delete('survey_facets');
		}
		if ($this->table_exists('facet_terms')) {
			$this->db->where('facet_id', $old['id'])->delete('facet_terms');
		}
		$this->db->where('id', $old['id'])->delete('facets');
		$this->emit("  facets: ts_database removed (database already exists)\n");
	}

	private function rename_ts_database_in_settings()
	{
		$rows = $this->db->like('name', 'facets_', 'after')->get('configurations')->result_array();
		foreach ($rows as $row) {
			$list = json_decode((string) $row['value'], true);
			if (!is_array($list) || !in_array('ts_database', $list, true)) {
				continue;
			}
			$out = array();
			foreach ($list as $name) {
				$name = $name === 'ts_database' ? 'database' : $name;
				if (!in_array($name, $out, true)) {
					$out[] = $name;
				}
			}
			$this->db->where('name', $row['name'])->update('configurations', array('value' => json_encode($out)));
			$this->emit("  configurations.{$row['name']}: ts_database replaced by database\n");
		}
	}

	private function add_timeseriesdb_setting()
	{
		$all = $this->db->where('name', 'facets_all')->get('configurations')->row_array();
		$value = $all && trim((string) $all['value']) !== '' ? $all['value'] : '["year","country"]';
		$this->insert_configuration_if_missing('facets_timeseriesdb', array(
			'value'      => $value,
			'label'      => null,
			'helptext'   => null,
			'item_group' => null,
		));
	}

	public function down()
	{
		throw new Exception('Rollback not supported. Restore from database backup if needed.');
	}
}
