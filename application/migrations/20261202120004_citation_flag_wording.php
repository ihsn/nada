<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once(APPPATH . 'core/MY_Migration.php');

/**
 * Migration: citation flag ds_unclear reads "Unclear related study".
 *
 * "Dataset" is the name of a data type (indicator database), so the flag no longer says
 * "Unclear related dataset". Only the title in the citation_flags codelist changes; the
 * code stored in citations.flag stays ds_unclear.
 *
 * The title is changed only while it still has the old default, so a title a site set
 * itself is kept. Safe to run again.
 */
class Migration_Citation_flag_wording extends MY_Migration {

	public function up()
	{
		$this->db->data_cache = array();

		if (!$this->table_exists('codelists') || !$this->table_exists('codelist_item')) {
			$this->emit("  codelist tables do not exist, skipping\n");
			return;
		}

		$codelist = $this->db->where('idno', 'NADA_citation_flags_1.0')->get('codelists')->row_array();
		if (!$codelist) {
			$this->emit("  citation flags codelist not found, skipping\n");
			return;
		}

		$this->db->where('codelist_id', $codelist['id']);
		$this->db->where('code', 'ds_unclear');
		$this->db->where('title', 'Unclear related dataset');
		$this->db->update('codelist_item', array('title' => 'Unclear related study'));
		if ($this->db->affected_rows() > 0) {
			$this->emit("  citation flag ds_unclear: \"Unclear related dataset\" -> \"Unclear related study\"\n");
		}
	}

	public function down()
	{
		throw new Exception('Rollback not supported. Restore from database backup if needed.');
	}
}
