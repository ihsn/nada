<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Indicator data notes of a study (table indicator_notes), published from the Metadata Editor.
 *
 * Notes are only ever replaced as a whole per study (publish) or deleted. See Indicator_notes_service
 * for what the columns mean.
 */
class Indicator_notes_model extends CI_Model {

	private $table = 'indicator_notes';

	/** Columns written on publish. */
	private $write_fields = array(
		'note_idno', 'type', 'note', 'dims', 'time_from', 'time_to', 'time_start', 'time_end', 'source', 'sort_order',
	);

	public function table_ready()
	{
		return $this->db->table_exists($this->table);
	}

	/**
	 * All notes of a study in display order, dims decoded (null = attached through the data, array otherwise).
	 *
	 * @param int $sid
	 * @return array
	 */
	public function get_all($sid)
	{
		if (!$this->table_ready()) {
			return array();
		}
		$rows = $this->db->where('sid', (int) $sid)
			->order_by('sort_order', 'ASC')
			->order_by('id', 'ASC')
			->get($this->table)->result_array();
		return array_map(array($this, 'decode'), $rows);
	}

	/**
	 * @param int $sid
	 * @return int
	 */
	public function count($sid)
	{
		if (!$this->table_ready()) {
			return 0;
		}
		return (int) $this->db->where('sid', (int) $sid)->count_all_results($this->table);
	}

	/**
	 * Replace all notes of a study in one transaction. Rows must be validated first
	 * (Indicator_notes_service::validate_publish).
	 *
	 * @param int      $sid
	 * @param array    $rows
	 * @param int|null $user_id
	 * @return int notes saved
	 */
	public function replace_all($sid, array $rows, $user_id = null)
	{
		if (!$this->table_ready()) {
			throw new Exception('The indicator_notes table is missing; run the database migrations.');
		}
		$sid = (int) $sid;
		$now = time();
		$user_id = $user_id ? (int) $user_id : null;

		$this->db->trans_start();
		$this->db->where('sid', $sid)->delete($this->table);
		foreach ($rows as $row) {
			$data = $this->encode($row);
			$data['sid'] = $sid;
			$data['created'] = $data['changed'] = $now;
			$data['created_by'] = $data['changed_by'] = $user_id;
			$this->db->insert($this->table, $data);
		}
		$this->db->trans_complete();

		if ($this->db->trans_status() === false) {
			$err = $this->db->error();
			throw new Exception('Notes could not be saved; nothing was changed. ' . (isset($err['message']) ? $err['message'] : ''));
		}
		return count($rows);
	}

	/**
	 * @param int $sid
	 * @return int notes deleted
	 */
	public function delete_all($sid)
	{
		if (!$this->table_ready()) {
			return 0;
		}
		$this->db->where('sid', (int) $sid)->delete($this->table);
		return (int) $this->db->affected_rows();
	}

	/** Decode a row: dims JSON => array|null; numeric fields as ints. */
	public function decode(array $row)
	{
		if ($row['dims'] === null) {
			$row['dims'] = null;
		} else {
			$d = json_decode((string) $row['dims'], true);
			$row['dims'] = is_array($d) ? $d : array();
		}
		foreach (array('id', 'sid', 'sort_order') as $k) {
			if (isset($row[$k])) {
				$row[$k] = (int) $row[$k];
			}
		}
		return $row;
	}

	/** Writable fields; dims as JSON ('{}' for a note on all data, NULL when attached through the data). */
	private function encode(array $fields)
	{
		$row = array();
		foreach ($this->write_fields as $f) {
			if (array_key_exists($f, $fields)) {
				$row[$f] = $fields[$f];
			}
		}
		if (array_key_exists('dims', $row)) {
			$row['dims'] = $row['dims'] === null ? null : json_encode((object) $row['dims'], JSON_UNESCAPED_UNICODE);
		}
		return $row;
	}
}
