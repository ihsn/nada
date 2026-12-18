<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once(APPPATH . 'core/MY_Migration.php');

/**
 * API keys: finish the move to hashed keys.
 *
 * - Hashes every remaining plaintext key (api_key set, key_hash empty) in place, so old
 *   keys keep working without the on-first-use fallback. Converted keys expire one year
 *   after the upgrade unless they already have an expiry. Keys shorter than 20 characters
 *   are revoked instead.
 * - Removes keys whose user no longer exists.
 * - Makes key_prefix unique (lookups take the first row with the prefix, so a duplicate
 *   could lock a user out). Of duplicates, the oldest key is kept and the rest revoked.
 */
class Migration_Api_keys_hash_legacy extends MY_Migration {

	const UNIQUE_INDEX = 'UQ_api_keys_key_prefix';

	public function up()
	{
		$driver = $this->db->dbdriver;
		if (in_array($driver, array('mysql', 'mysqli'), TRUE)) {
			$flavor = 'mysql';
		} elseif ($driver === 'sqlsrv') {
			$flavor = 'sqlsrv';
		} else {
			log_message('info', 'Migration_Api_keys_hash_legacy: unsupported driver ' . $driver . ', skipping');
			return;
		}

		if (!$this->table_exists('api_keys') || !$this->column_exists('api_keys', 'key_prefix')) {
			throw new Exception('Migration_Api_keys_hash_legacy: api_keys table or key_prefix column missing');
		}

		$this->load->library('api_key_manager');

		$this->delete_orphan_keys();
		$this->hash_plaintext_keys();
		$this->revoke_duplicate_prefixes();
		$this->add_unique_prefix_index($flavor);

		log_message('info', 'Migration_Api_keys_hash_legacy: completed');
	}

	public function down()
	{
		throw new Exception('Rollback not supported. Restore from database backup if needed.');
	}

	/**
	 * Keys with no user, or whose user was deleted.
	 */
	private function delete_orphan_keys()
	{
		$this->assert_db_query(
			$this->db->query('DELETE FROM api_keys WHERE user_id IS NULL OR user_id NOT IN (SELECT id FROM users)'),
			'delete API keys of deleted users'
		);
		$deleted = $this->db->affected_rows();
		if ($deleted > 0) {
			$this->emit("API keys: removed {$deleted} key(s) of deleted users\n");
		}
	}

	private function hash_plaintext_keys()
	{
		$rows = $this->db
			->select('id, api_key, expires_at')
			->where('key_hash IS NULL', NULL, FALSE)
			->where('api_key IS NOT NULL', NULL, FALSE)
			->order_by('id', 'ASC')
			->get('api_keys')
			->result_array();

		if (empty($rows)) {
			return;
		}

		$used = array();
		$existing = $this->db->select('key_prefix')->where('key_prefix IS NOT NULL', NULL, FALSE)->get('api_keys')->result_array();
		foreach ($existing as $row) {
			$used[$row['key_prefix']] = true;
		}

		$now = time();
		$hashed = 0;
		$revoked = 0;

		foreach ($rows as $row) {
			$key = trim((string) $row['api_key']);

			if (strlen($key) < 20) {
				// Too short to look up safely by prefix
				$this->db->where('id', (int) $row['id'])->update('api_keys', array(
					'api_key' => NULL,
					'revoked_at' => $now,
				));
				$revoked++;
				continue;
			}

			$prefix = $this->api_key_manager->extract_prefix($key);
			$update = array(
				'api_key' => NULL,
				'key_hash' => $this->api_key_manager->hash_key($key),
				'key_prefix' => $prefix,
			);
			if ($row['expires_at'] === NULL || $row['expires_at'] === '') {
				$update['expires_at'] = $now + (365 * 24 * 60 * 60);
			}

			if (isset($used[$prefix])) {
				$update['key_prefix'] = NULL;
				$update['revoked_at'] = $now;
				$revoked++;
			} else {
				$used[$prefix] = true;
				$hashed++;
			}

			$this->db->where('id', (int) $row['id'])->update('api_keys', $update);
		}

		$this->emit("API keys: hashed {$hashed} old key(s), revoked {$revoked}\n");
	}

	/**
	 * Keys already hashed that share a prefix (only possible with user-supplied keys).
	 */
	private function revoke_duplicate_prefixes()
	{
		$dupes = $this->db->query(
			'SELECT key_prefix FROM api_keys WHERE key_prefix IS NOT NULL GROUP BY key_prefix HAVING COUNT(*) > 1'
		)->result_array();

		if (empty($dupes)) {
			return;
		}

		$now = time();
		$revoked = 0;
		foreach ($dupes as $dupe) {
			$rows = $this->db->select('id, revoked_at')
				->where('key_prefix', $dupe['key_prefix'])
				->order_by('id', 'ASC')
				->get('api_keys')
				->result_array();

			array_shift($rows); // keep the oldest
			foreach ($rows as $row) {
				$update = array('key_prefix' => NULL);
				if ($row['revoked_at'] === NULL || $row['revoked_at'] === '') {
					$update['revoked_at'] = $now;
					$revoked++;
				}
				$this->db->where('id', (int) $row['id'])->update('api_keys', $update);
			}
		}

		$this->emit("API keys: revoked {$revoked} key(s) with a duplicate prefix\n");
	}

	private function add_unique_prefix_index($flavor)
	{
		if ($this->index_exists('api_keys', self::UNIQUE_INDEX)) {
			return;
		}

		if ($flavor === 'mysql') {
			$this->assert_db_query(
				$this->db->query('ALTER TABLE `api_keys` ADD UNIQUE KEY `' . self::UNIQUE_INDEX . '` (`key_prefix`)'),
				'add unique index on api_keys.key_prefix'
			);
			if ($this->index_exists('api_keys', 'idx_key_prefix')) {
				$this->db->query('ALTER TABLE `api_keys` DROP INDEX `idx_key_prefix`');
			}
			return;
		}

		// SQL Server unique indexes treat NULLs as equal: filter them out
		$this->assert_db_query(
			$this->db->query(
				'CREATE UNIQUE NONCLUSTERED INDEX [' . self::UNIQUE_INDEX . '] ON [api_keys]([key_prefix] ASC)
				WHERE [key_prefix] IS NOT NULL'
			),
			'add unique index on api_keys.key_prefix'
		);
		foreach (array('idx_key_prefix', 'IX_api_keys_key_prefix') as $old_index) {
			if ($this->index_exists('api_keys', $old_index)) {
				$this->db->query('DROP INDEX [' . $old_index . '] ON [api_keys]');
			}
		}
	}
}
