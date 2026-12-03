<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once(APPPATH . 'core/MY_Migration.php');

/**
 * Migration: survey_types titles use the public catalog names.
 *
 * survey "Survey" -> "Microdata", timeseries "Time series" -> "Indicator",
 * timeseriesdb "Datasets" -> "Dataset", image "Photo" -> "Image".
 *
 * A title is changed only while it still has the old default, so a title a site
 * set itself is kept. Safe to run again.
 */
class Migration_Data_type_titles extends MY_Migration {

	public function up()
	{
		$this->db->data_cache = array();

		if (!$this->table_exists('survey_types')) {
			$this->emit("  survey_types does not exist, skipping\n");
			return;
		}

		$titles = array(
			// code => array(old default, new title)
			'survey'       => array('Survey', 'Microdata'),
			'timeseries'   => array('Time series', 'Indicator'),
			'timeseriesdb' => array('Datasets', 'Dataset'),
			'image'        => array('Photo', 'Image'),
		);

		foreach ($titles as $code => $change) {
			$this->db->where('code', $code);
			$this->db->where('title', $change[0]);
			$this->db->update('survey_types', array('title' => $change[1]));
			if ($this->db->affected_rows() > 0) {
				$this->emit("  survey_types.{$code}: \"{$change[0]}\" -> \"{$change[1]}\"\n");
			}
		}
	}

	public function down()
	{
		throw new Exception('Rollback not supported. Restore from database backup if needed.');
	}
}
