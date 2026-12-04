<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once(APPPATH . 'core/MY_Migration.php');

/**
 * Migration: every system facet has a row in the facets table, and the facets_<type>
 * settings only name facets that exist.
 *
 * 1. The facets table is the one list of system facets (facet_type core). Region was never
 *    seeded, so it could not be chosen in Admin > Facets although the catalog supports it.
 *    Any system facet missing from the table is added, enabled. A facet only shows on the
 *    catalog tabs whose facets_<type> list names it.
 * 2. Names in the facets_<type> settings with no facets row (a deleted custom facet, an old
 *    name) are removed. Run after step 1, so no system facet is lost.
 *
 * Every step skips work already done, so it can be run again.
 */
class Migration_Facets_core_rows extends MY_Migration {

	/** name => [title, enabled] */
	private $core = array(
		'year'       => array('Years', 1),
		'data_class' => array('Data classifications', 1),
		'dtype'      => array('License', 1),
		'country'    => array('Countries', 1),
		'region'     => array('Regions', 1),
		'collection' => array('Collections', 1),
		'type'       => array('Data types', 1),
		'tag'        => array('Tags', 1),
		'database'   => array('Dataset', 1),
	);

	public function up()
	{
		$this->db->data_cache = array();

		if (!$this->table_exists('facets')) {
			$this->emit("  facets table does not exist, skipping\n");
			return;
		}

		$this->add_missing_core_rows();

		if ($this->table_exists('configurations')) {
			$this->remove_unknown_names_from_settings();
		}
	}

	private function add_missing_core_rows()
	{
		foreach ($this->core as $name => $row) {
			$existing = $this->db->where('name', $name)->get('facets')->row_array();
			if ($existing) {
				continue;
			}
			$this->db->insert('facets', array(
				'name'       => $name,
				'title'      => $row[0],
				'facet_type' => 'core',
				'enabled'    => $row[1],
			));
			$this->emit("  facets: {$name} added\n");
		}
	}

	private function remove_unknown_names_from_settings()
	{
		$known = array();
		foreach ($this->db->select('name')->get('facets')->result_array() as $row) {
			$known[] = $row['name'];
		}

		$rows = $this->db->like('name', 'facets_', 'after')->get('configurations')->result_array();
		foreach ($rows as $row) {
			$list = json_decode((string) $row['value'], true);
			if (!is_array($list)) {
				continue;
			}
			$out = array();
			foreach ($list as $name) {
				if (is_string($name) && in_array($name, $known, true) && !in_array($name, $out, true)) {
					$out[] = $name;
				}
			}
			if ($out === array_values($list)) {
				continue;
			}
			$this->db->where('name', $row['name'])->update('configurations', array('value' => json_encode($out)));
			$this->emit("  configurations.{$row['name']}: removed " . implode(', ', array_diff($list, $out)) . "\n");
		}
	}

	public function down()
	{
		throw new Exception('Rollback not supported. Restore from database backup if needed.');
	}
}
