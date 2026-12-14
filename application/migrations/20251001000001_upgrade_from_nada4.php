<?php
defined('BASEPATH') OR exit('No direct script access allowed');

require_once(APPPATH . 'core/MY_Migration.php');

/**
 * Bring a NADA 4.2 - 4.4 database (MySQL) to the 5.5 level, so the migrations after this
 * one can take it to the current release.
 *
 * A NADA 4 database is recognised by the column surveys.surveyid, which NADA 5 renamed to
 * idno. On any other database this does nothing. That column is renamed in the last step,
 * together with every other change to surveys, so a run that stops part way can be repeated.
 *
 * The date is older than every other migration on purpose: this runs first, and a site that
 * has already run any migration skips it.
 *
 * Study metadata is not in a NADA 4 database. It is read from the DDI files afterwards, with
 * the DDI refresh in the admin catalog (admin/catalog/batch-refresh).
 */
class Migration_Upgrade_from_nada4 extends MY_Migration {

	public function up()
	{
		$this->forget_schema_cache();

		if (!$this->table_exists('surveys') || !$this->column_exists('surveys', 'surveyid')) {
			$this->emit('Not a NADA 4 database, skipping' . PHP_EOL);
			return;
		}

		// Nothing is changed until these pass
		$this->check_supported();
		$this->check_study_ids();

		$this->replace_old_tables();
		$this->execute_install_sql('nada42-upgrade');
		$this->add_default_rows();
		$this->copy_administrators();

		$this->convert_users();
		$this->convert_citations();
		$this->convert_resources();
		$this->convert_other_tables();
		$this->convert_variables();
		$this->convert_surveys();

		$this->emit('NADA 4 database upgraded to the 5.5 level' . PHP_EOL);
		$this->emit('Refresh the DDI of every study after the upgrade to load the study metadata' . PHP_EOL);
	}

	private function check_supported()
	{
		if (!in_array($this->db->dbdriver, array('mysql', 'mysqli'), TRUE)) {
			$this->fail('Upgrading a NADA 4 database is only supported on MySQL.');
		}

		$missing = array();

		foreach (array('users_groups', 'groups', 'survey_repos', 'survey_lic_requests', 'featured_surveys') as $table) {
			if (!$this->table_exists($table)) {
				$missing[] = $table;
			}
		}

		foreach (array('published', 'total_views', 'total_downloads') as $column) {
			if (!$this->column_exists('surveys', $column)) {
				$missing[] = 'surveys.' . $column;
			}
		}

		if ($missing) {
			$this->fail(
				'This database is older than NADA 4.2, which is the oldest version that can be upgraded. Missing: '
				. implode(', ', $missing)
			);
		}
	}

	/**
	 * NADA 4 allowed the same study ID in two collections. NADA 5 does not.
	 */
	private function check_study_ids()
	{
		$empty = $this->run("SELECT id FROM surveys WHERE surveyid IS NULL OR TRIM(surveyid) = ''")->result_array();

		if ($empty) {
			$this->fail('Studies without a study ID (surveys.surveyid). Set one for surveys.id: '
				. implode(', ', array_column($empty, 'id')));
		}

		$duplicates = $this->run('SELECT surveyid FROM surveys GROUP BY surveyid HAVING COUNT(*) > 1')->result_array();

		if ($duplicates) {
			$this->fail('Study IDs used by more than one study. Rename or remove the duplicates in surveys.surveyid: '
				. implode(', ', array_column($duplicates, 'surveyid')));
		}
	}

	/**
	 * Tables whose NADA 5 version has the same name but another structure. They hold only
	 * sessions, cached pages and an unused lookup list.
	 */
	private function replace_old_tables()
	{
		if ($this->table_exists('ci_sessions') && $this->column_exists('ci_sessions', 'session_id')) {
			$this->run('DROP TABLE `ci_sessions`');
		}

		if ($this->table_exists('survey_types') && !$this->column_exists('survey_types', 'code')) {
			$this->run('DROP TABLE `survey_types`');
		}

		$this->run('DROP TABLE IF EXISTS `cache`');
		$this->forget_schema_cache();
	}

	private function add_default_rows()
	{
		$this->run("INSERT IGNORE INTO `survey_types` (`id`, `code`, `title`, `weight`) VALUES
			(1, 'survey', 'Survey', 100),
			(2, 'geospatial', 'Geospatial', 90),
			(3, 'timeseries', 'Time series', 80),
			(4, 'document', 'Document', 50),
			(5, 'table', 'Table', 70),
			(6, 'image', 'Photo', 40),
			(7, 'script', 'Script', 30),
			(8, 'visualization', 'Visualization', 60),
			(9, 'video', 'Video', 40)");

		$this->run("INSERT IGNORE INTO `data_classifications` (`id`, `code`, `title`) VALUES
			(1, 'public', 'Public use'),
			(2, 'official', 'Official use'),
			(3, 'confidential', 'Confidential')");

		$this->run("INSERT IGNORE INTO `facets` (`name`, `title`, `facet_type`, `enabled`) VALUES
			('year', 'Years', 'core', 1),
			('data_class', 'Data classifications', 'core', 1),
			('dtype', 'License', 'core', 1),
			('country', 'Countries', 'core', 1),
			('collection', 'Collections', 'core', 1),
			('type', 'Data types', 'core', 1),
			('tag', 'Tags', 'core', 1)");

		$this->run("INSERT IGNORE INTO `roles` (`id`, `name`, `description`, `weight`, `is_admin`, `is_locked`) VALUES
			(1, 'admin', 'It is the site administrator and has access to all site content', 0, 1, 1)");
	}

	/**
	 * Full administrators keep their access. Other staff groups have no equivalent role in
	 * NADA 5, so they are only reported.
	 */
	private function copy_administrators()
	{
		$this->run("INSERT INTO `user_roles` (`user_id`, `role_id`)
			SELECT DISTINCT u.id, 1
			FROM `users_groups` ug
			INNER JOIN `groups` g ON g.id = ug.group_id
			INNER JOIN `users` u ON u.id = ug.user_id
			LEFT JOIN `user_roles` ur ON ur.user_id = u.id AND ur.role_id = 1
			WHERE g.group_type = 'admin' AND g.access_type = 'unlimited' AND ur.id IS NULL");
		$this->emit('Administrators copied: ' . $this->db->affected_rows() . PHP_EOL);

		$staff = $this->run("SELECT g.name, COUNT(*) AS total
			FROM `users_groups` ug
			INNER JOIN `groups` g ON g.id = ug.group_id
			INNER JOIN `users` u ON u.id = ug.user_id
			WHERE g.group_type = 'admin' AND COALESCE(g.access_type, '') <> 'unlimited'
			GROUP BY g.id, g.name")->result_array();

		foreach ($staff as $row) {
			$this->emit("NOT copied, assign a role by hand: {$row['total']} user(s) in group '{$row['name']}'" . PHP_EOL);
		}
	}

	private function convert_users()
	{
		$this->add_columns('users', array(
			'authtype'              => 'VARCHAR(40) DEFAULT NULL',
			'otp_code'              => 'VARCHAR(45) DEFAULT NULL',
			'otp_expiry'            => 'INT DEFAULT NULL',
			'forgotten_code_expiry' => 'INT DEFAULT NULL',
			'forgot_request_ts'     => 'INT DEFAULT NULL',
			'forgot_request_count'  => 'INT DEFAULT 0',
		));
		$this->run('ALTER TABLE `users` MODIFY `forgotten_password_code` VARCHAR(100) DEFAULT NULL');
	}

	private function convert_citations()
	{
		$this->add_columns('citations', array(
			'url_status' => 'VARCHAR(50) DEFAULT NULL',
			'created_by' => 'INT DEFAULT NULL',
			'changed_by' => 'INT DEFAULT NULL',
			'attachment' => 'VARCHAR(300) DEFAULT NULL',
			'lang'       => 'VARCHAR(45) DEFAULT NULL',
		));

		if ($this->column_exists('citations', 'ihsn_id')) {
			$this->run("UPDATE `citations` SET `ihsn_id` = `id` WHERE `ihsn_id` IS NULL OR `ihsn_id` = ''");
			$this->run('ALTER TABLE `citations`
				CHANGE `ihsn_id` `uuid` VARCHAR(50) NOT NULL,
				ADD UNIQUE KEY `uid_UNIQUE` (`uuid`)');
			$this->forget_schema_cache();
		}
	}

	private function convert_resources()
	{
		$this->add_columns('resources', array(
			'filesize'   => 'BIGINT DEFAULT NULL',
			'changed_by' => 'INT DEFAULT NULL',
		));
		$this->drop_columns('resources', array('id_number'));
	}

	private function convert_other_tables()
	{
		// Galera clusters do not replicate MyISAM. The other MyISAM tables are converted with their own changes.
		$this->ensure_innodb(array('forms', 'tokens', 'sitelogs'));
		$this->add_columns('public_requests', array('title' => 'VARCHAR(500) DEFAULT NULL'));
		$this->run('ALTER TABLE `configurations` MODIFY `value` VARCHAR(5000) NOT NULL');
		$this->run('ALTER TABLE `survey_notes` MODIFY `type` VARCHAR(50) NOT NULL, MODIFY `sid` INT NOT NULL');
		$this->run('ALTER TABLE `survey_aliases` MODIFY `sid` INT NOT NULL');
		$this->run('ALTER TABLE `survey_repos` MODIFY `sid` INT NOT NULL');
	}

	/**
	 * Rows are kept. The DDI refresh replaces them with complete ones.
	 */
	private function convert_variables()
	{
		if ($this->column_exists('variables', 'metadata')) {
			return;
		}

		$this->emit('Converting variables (may take a while on large tables)' . PHP_EOL);
		$this->emit_flush();

		$changes = $this->drop_index_clauses('variables', array(
			'idx_qstn', 'idx_labl', 'idxCatgry', 'idx_nm', 'idx_nm_lbl_qstn', 'idx_nm_lbl_cat_qstn',
		));

		// 4.4 already uses the NADA 5 names
		if ($this->column_exists('variables', 'surveyid_FK')) {
			$changes[] = 'CHANGE `surveyid_FK` `sid` INT NOT NULL';
			$changes[] = "CHANGE `varID` `vid` VARCHAR(45) DEFAULT ''";
			$changes[] = 'ADD `fid` VARCHAR(45) DEFAULT NULL';
		}

		$changes[] = "MODIFY `name` VARCHAR(100) DEFAULT ''";
		$changes[] = "MODIFY `labl` VARCHAR(255) DEFAULT ''";
		$changes[] = 'ADD `keywords` TEXT';
		$changes[] = 'ADD `metadata` MEDIUMTEXT';

		// InnoDB adds one full-text index at a time without a full rebuild
		$this->run('ALTER TABLE `variables` ENGINE=InnoDB, ' . implode(', ', $changes));
		$this->run('ALTER TABLE `variables` ADD FULLTEXT KEY `idx_nm_lbl_qstn` (`name`,`labl`,`qstn`,`catgry`)');
		$this->run('ALTER TABLE `variables` ADD FULLTEXT KEY `idx_nm_lbl_cat_qstn` (`name`,`labl`,`catgry`,`qstn`,`keywords`)');
		$this->forget_schema_cache();
	}

	/**
	 * Must stay the last step: one ALTER, so surveys.surveyid is only gone once all of it is done.
	 */
	private function convert_surveys()
	{
		$this->emit('Converting surveys' . PHP_EOL);
		$this->emit_flush();

		$this->add_columns('surveys', array(
			'type'       => 'VARCHAR(15) DEFAULT NULL',
			'created_by' => 'INT DEFAULT NULL',
			'changed_by' => 'INT DEFAULT NULL',
		));
		$this->run("UPDATE `surveys` SET `type` = 'survey' WHERE `type` IS NULL");
		$this->run("UPDATE `surveys` SET `titl` = '' WHERE `titl` IS NULL");
		$this->run('ALTER TABLE `surveys` MODIFY `authenty` TEXT');
		$this->convert_authoring_entities();

		$changes = $this->drop_index_clauses('surveys', array('idx_srvy_unq', 'ft_titl', 'ft_all'));

		foreach (array(
			'titlstmt', 'geogcover', 'topic', 'scope', 'sername', 'producer', 'sponsor', 'refno', 'proddate',
			'ddi_sh', 'isshared', 'isdeleted', 'countryid', 'kindofdata',
			'ie_program', 'ie_project_id', 'ie_project_name', 'ie_project_uri', 'ie_team_leaders',
			'project_id', 'project_name', 'project_uri',
		) as $column) {
			if ($this->column_exists('surveys', $column)) {
				$changes[] = "DROP `{$column}`";
			}
		}

		// 4.4 already uses metafile
		if ($this->column_exists('surveys', 'ddifilename')) {
			$changes[] = 'CHANGE `ddifilename` `metafile` VARCHAR(255) DEFAULT NULL';
		}

		$this->run('ALTER TABLE `surveys` ENGINE=InnoDB, ' . implode(', ', array_merge($changes, array(
			'CHANGE `surveyid` `idno` VARCHAR(200) NOT NULL',
			"CHANGE `titl` `title` VARCHAR(255) NOT NULL DEFAULT ''",
			'CHANGE `authenty` `authoring_entity` TEXT',
			"CHANGE `data_coll_start` `year_start` INT DEFAULT '0'",
			"CHANGE `data_coll_end` `year_end` INT DEFAULT '0'",
			'MODIFY `repositoryid` VARCHAR(100) DEFAULT NULL',
			"MODIFY `nation` VARCHAR(150) DEFAULT ''",
			'MODIFY `varcount` INT DEFAULT NULL',
			'ADD `doi` VARCHAR(200) DEFAULT NULL',
			'ADD `subtitle` VARCHAR(255) DEFAULT NULL',
			'ADD `data_class_id` INT DEFAULT NULL',
			'ADD `ts_time` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
			'ADD `thumbnail` VARCHAR(300) DEFAULT NULL',
			'ADD `metadata` MEDIUMTEXT',
			'ADD `var_keywords` MEDIUMTEXT',
			'ADD UNIQUE KEY `surveyid_UNIQUE` (`idno`)',
			'ADD UNIQUE KEY `idx_srvy_unq` (`idno`,`repositoryid`)',
			'ADD FULLTEXT KEY `ft_titl` (`title`)',
			'ADD FULLTEXT KEY `ft_keywords` (`keywords`,`var_keywords`)',
		))));
		$this->forget_schema_cache();
	}

	/**
	 * NADA 4 stored the authoring entities as a JSON list, NADA 5 stores plain text.
	 */
	private function convert_authoring_entities()
	{
		$rows = $this->run("SELECT `id`, `authenty` FROM `surveys` WHERE `authenty` LIKE '[%'")->result_array();

		foreach ($rows as $row) {
			$names = json_decode($row['authenty'], TRUE);

			if (is_array($names) && $names === array_filter($names, 'is_string')) {
				$this->run('UPDATE `surveys` SET `authenty` = ' . $this->db->escape(implode(', ', $names))
					. ' WHERE `id` = ' . (int) $row['id']);
			}
		}
	}

	/**
	 * @param string $table
	 * @param array<string,string> $columns name => definition
	 */
	private function add_columns($table, array $columns)
	{
		$changes = array();

		foreach ($columns as $name => $definition) {
			if (!$this->column_exists($table, $name)) {
				$changes[] = "ADD `{$name}` {$definition}";
			}
		}

		if ($changes) {
			$this->run("ALTER TABLE `{$table}` " . implode(', ', $changes));
			$this->forget_schema_cache();
		}
	}

	private function drop_columns($table, array $columns)
	{
		foreach ($columns as $name) {
			if ($this->column_exists($table, $name)) {
				$this->run("ALTER TABLE `{$table}` DROP `{$name}`");
			}
		}
		$this->forget_schema_cache();
	}

	private function drop_index_clauses($table, array $indexes)
	{
		$clauses = array();

		foreach ($indexes as $index) {
			if ($this->index_exists($table, $index)) {
				$clauses[] = "DROP INDEX `{$index}`";
			}
		}

		return $clauses;
	}

	/**
	 * Any failure stops the migration. assert_db_query() ignores "already applied" errors,
	 * which here would hide a combined ALTER that changed nothing.
	 */
	private function run($sql)
	{
		$result = $this->db->query($sql);

		if ($result === FALSE) {
			$error = $this->db->error();
			$this->fail("NADA 4 upgrade failed (error {$error['code']}): {$error['message']}\nSQL: {$sql}");
		}

		return $result;
	}

	/**
	 * The command line does not print exceptions, only logs them, so print the reason first.
	 */
	private function fail($message)
	{
		$this->emit(PHP_EOL . 'ERROR: ' . $message . PHP_EOL);
		throw new Exception($message);
	}

	/**
	 * CI3 caches table and column names; raw ALTER TABLE does not update them.
	 */
	private function forget_schema_cache()
	{
		unset($this->db->data_cache['table_names'], $this->db->data_cache['field_names']);
	}

	public function down()
	{
		throw new Exception('Rollback not supported. Restore from database backup if needed.');
	}
}
