<?php
defined('BASEPATH') OR exit('No direct script access allowed');

class MY_Migration extends CI_Migration {

    protected $migration_report = array();
    
    public function __construct()
    {
        parent::__construct();
        $this->prevent_timeouts();
    }
    
    /**
     * Prevent timeouts during long-running migrations
     * 
     * Sets appropriate limits for:
     * - PHP execution time
     * - Memory usage
     * - Database timeouts
     */
    protected function prevent_timeouts()
    {
        set_time_limit(0);
        ini_set('max_execution_time', '0');

        $current_memory = ini_get('memory_limit');
        $current_bytes = $this->parse_memory_limit($current_memory);
        $recommended_bytes = 512 * 1024 * 1024;

        if ($current_bytes < $recommended_bytes) {
            ini_set('memory_limit', '512M');
        }

        if ($this->is_cli_migration()) {
            $this->emit("⚙ Timeout prevention configured:\n");
            $this->emit("  • PHP execution time: unlimited\n");
            if ($current_bytes < $recommended_bytes) {
                $this->emit("  • Memory limit: increased to 512M (was {$current_memory})\n");
            } else {
                $this->emit("  • Memory limit: {$current_memory} (sufficient)\n");
            }
        }
    }

    protected function is_cli_migration()
    {
        return php_sapi_name() === 'cli';
    }

    /**
     * Write progress for CLI or for the admin UI output buffer.
     * Do not flush on web — that sends the body and then admin_vue cannot set headers.
     */
    protected function emit($text)
    {
        echo $text;
    }

    protected function emit_flush()
    {
        if (!$this->is_cli_migration()) {
            return;
        }

        if (ob_get_level() > 0) {
            @ob_flush();
        }
        flush();
    }
    
    /**
     * Parse memory limit string to bytes
     * Handles formats like: 128M, 1G, 512K
     */
    protected function parse_memory_limit($limit)
    {
        if ($limit == -1) {
            return PHP_INT_MAX;
        }
        
        $limit = trim($limit);
        $last = strtolower($limit[strlen($limit)-1]);
        $value = (int)$limit;
        
        switch($last) {
            case 'g':
                $value *= 1024;
            case 'm':
                $value *= 1024;
            case 'k':
                $value *= 1024;
        }
        
        return $value;
    }
    
    protected function execute_sql_file($filename)
    {
        $templine = '';
        $lines = file($filename);
        $statement_num = 0;
        $succeeded = 0;
        $skipped = 0;
        $failed = 0;
        
        echo "\n" . str_repeat('=', 80) . "\n";
        echo "Migration Report: " . basename($filename) . "\n";
        echo str_repeat('=', 80) . "\n\n";
        $this->emit_flush();
        
        foreach ($lines as $line_num => $line) {
            if (substr(trim($line), 0, 2) == '--' || substr(trim($line), 0, 1) == '#' || trim($line) == '') {
                continue;
            }
            
            $templine .= $line;
            
            if (substr(trim($line), -1, 1) == ';' || strtoupper(substr(trim($line), -2)) == 'GO') {
                $templine = str_replace(';', '', $templine);
                $templine = str_replace('GO', '', $templine);
                $templine = trim($templine);
                
                if (!empty($templine)) {
                    $statement_num++;
                    
                    // Show statement being executed
                    echo "Statement #{$statement_num} (line {$line_num}):\n";
                    echo $this->format_sql_for_display($templine) . "\n";
                    $this->emit_flush();
                    
                    // Execute with error suppression
                    $start_time = microtime(true);
                    $result = @$this->db->query($templine);
                    $execution_time = round((microtime(true) - $start_time) * 1000, 2);
                    
                    if ($result === FALSE) {
                        $error = $this->db->error();
                        $error_code = $error['code'];
                        
                        // Check if error is safe to skip (handles "42S21/2705" format internally)
                        if ($this->is_safe_to_skip_error($error_code, $this->db->dbdriver, $error['message'])) {
                            $skipped++;
                            echo "✓ SKIPPED (already applied) - Error {$error_code}: {$error['message']}\n";
                            echo "  Time: {$execution_time}ms\n\n";
                            $this->emit_flush();
                            
                            log_message('info', "Skipped (error {$error_code}): " . substr($templine, 0, 100) . '...');
                            
                            $this->migration_report[] = array(
                                'statement' => $statement_num,
                                'line' => $line_num,
                                'sql' => $templine,
                                'status' => 'SKIPPED',
                                'error_code' => $error_code,
                                'message' => $error['message'],
                                'time_ms' => $execution_time
                            );
                        } else {
                            $failed++;
                            echo "✗ FAILED - Error {$error_code}: {$error['message']}\n";
                            echo "  Time: {$execution_time}ms\n\n";
                            $this->emit_flush();
                            
                            $error_msg = "Migration failed at line {$line_num}\n";
                            $error_msg .= "Error {$error_code}: {$error['message']}\n";
                            $error_msg .= "SQL: {$templine}";
                            log_message('error', $error_msg);
                            
                            $this->migration_report[] = array(
                                'statement' => $statement_num,
                                'line' => $line_num,
                                'sql' => $templine,
                                'status' => 'FAILED',
                                'error_code' => $error_code,
                                'message' => $error['message'],
                                'time_ms' => $execution_time
                            );
                            
                            $this->print_migration_summary($succeeded, $skipped, $failed);
                            throw new Exception($error_msg);
                        }
                    } else {
                        $succeeded++;
                        $affected_rows = $this->db->affected_rows();
                        echo "✓ SUCCESS";
                        if ($affected_rows >= 0) {
                            echo " - {$affected_rows} row(s) affected";
                        }
                        echo "\n  Time: {$execution_time}ms\n\n";
                        $this->emit_flush();
                        
                        log_message('info', 'Migration statement succeeded: ' . substr($templine, 0, 100) . '...');
                        
                        $this->migration_report[] = array(
                            'statement' => $statement_num,
                            'line' => $line_num,
                            'sql' => $templine,
                            'status' => 'SUCCESS',
                            'affected_rows' => $affected_rows,
                            'time_ms' => $execution_time
                        );
                    }
                }
                
                $templine = '';
            }
        }
        
        $this->print_migration_summary($succeeded, $skipped, $failed);
        
        log_message('info', "SQL file execution completed: {$filename} (Success: {$succeeded}, Skipped: {$skipped}, Failed: {$failed})");
    }
    
    protected function format_sql_for_display($sql, $max_length = 200)
    {
        $sql = preg_replace('/\s+/', ' ', $sql);
        if (strlen($sql) > $max_length) {
            return substr($sql, 0, $max_length) . '...';
        }
        return $sql;
    }
    
    protected function print_migration_summary($succeeded, $skipped, $failed)
    {
        echo str_repeat('=', 80) . "\n";
        echo "Migration Summary\n";
        echo str_repeat('=', 80) . "\n";
        echo "✓ SUCCESS: {$succeeded} statement(s)\n";
        echo "⊘ SKIPPED: {$skipped} statement(s) (already applied)\n";
        echo "✗ FAILED:  {$failed} statement(s)\n";
        echo str_repeat('=', 80) . "\n\n";
        $this->emit_flush();
    }
    
    public function get_migration_report()
    {
        return $this->migration_report;
    }
    
    /**
     * Extract native error code from database error
     * 
     * SQL Server ODBC returns errors in format: "SQLSTATE/NativeCode" (e.g., "42S11/1913")
     * This extracts the native code for consistent checking
     * 
     * @param mixed $error_code Error code from database
     * @return int Native error code
     */
    protected function extract_native_error_code($error_code)
    {
        // SQL Server ODBC format: "42S11/1913" -> extract 1913
        if (is_string($error_code) && strpos($error_code, '/') !== false) {
            $parts = explode('/', $error_code);
            return (int)$parts[1];
        }
        
        // Already numeric or standard format
        return (int)$error_code;
    }
    
    protected function is_safe_to_skip_error($error_code, $db_driver, $error_message = '')
    {
        if (in_array($db_driver, array('mysql', 'mysqli'))) {
            $safe_errors = array(
                1060,  // Duplicate column name
                1061,  // Duplicate key name
                1091,  // Can't DROP - doesn't exist
                1050,  // Table already exists
                1068,  // Multiple primary keys
                1146,  // Table doesn't exist
                1826,  // Duplicate foreign key constraint name
            );
            
            // MySQL SQLSTATE codes (fallback)
            $safe_sqlstates = array('42S01', '42S02', '42S21', '42S22');

            // MariaDB / older MySQL report a duplicate FK constraint name as
            // 1005 "Can't create table ... (errno: 121 ...)" instead of 1826
            if ($this->extract_native_error_code($error_code) === 1005
                && strpos((string)$error_message, 'errno: 121') !== false) {
                return true;
            }
            
        } elseif ($db_driver == 'sqlsrv') {
            $safe_errors = array(
                1712,  // Cannot ALTER TABLE because clustered index is being rebuilt
                1913,  // The operation failed because an index or statistics already exists
                2705,  // Column already exists
                2714,  // Object already exists (table/view)
                3728,  // Could not drop constraint (does not exist)
                15723, // Object already exists (SQL Server)
            );
            
            // SQL Server SQLSTATE codes (fallback)
            $safe_sqlstates = array(
                '42S01',  // Base table or view already exists
                '42S02',  // Base table or view not found
                '42S11',  // Index already exists
                '42S21',  // Column already exists
                '42S22',  // Column not found
            );
            
        } else {
            $safe_errors = array();
            $safe_sqlstates = array();
        }
        
        // Extract native error code from compound format (e.g., "42S21/2705" -> 2705)
        $native_code = $this->extract_native_error_code($error_code);
        
        // Extract SQLSTATE from compound format (e.g., "42S21/2705" -> "42S21")
        $sqlstate = $this->extract_sqlstate_code($error_code);
        
        // Check native error code
        if (in_array($native_code, $safe_errors)) {
            return true;
        }
        
        // Check SQLSTATE code
        if (isset($safe_sqlstates) && in_array($sqlstate, $safe_sqlstates)) {
            return true;
        }
        
        // Check original error code (in case it's already numeric or plain SQLSTATE)
        if (in_array($error_code, $safe_errors)) {
            return true;
        }
        
        if (isset($safe_sqlstates) && in_array($error_code, $safe_sqlstates)) {
            return true;
        }
        
        return false;
    }
    
    /**
     * Extract SQLSTATE code from compound format
     * 
     * @param mixed $error_code Error code from database
     * @return string SQLSTATE code or original if not compound
     */
    protected function extract_sqlstate_code($error_code)
    {
        // SQL Server ODBC format: "42S21/2705" -> extract "42S21"
        if (is_string($error_code) && strpos($error_code, '/') !== false) {
            $parts = explode('/', $error_code);
            return trim($parts[0]);
        }
        
        // Return as-is if it's already a string (might be SQLSTATE)
        return (string)$error_code;
    }
    
    protected function get_sql_file_path($filename)
    {
        $db_driver = $this->db->dbdriver;

        if (in_array($db_driver, array('mysql', 'mysqli'))) {
            $db_driver = 'mysql';
        }

        return APPPATH . '../install/' . $filename . '-' . $db_driver . '.sql';
    }

    /**
     * Run an install/*.sql script (one statement per line; safe-skip on re-run).
     *
     * @param string $basename Filename without driver suffix, e.g. nada56-filestore
     * @return void
     */
    protected function execute_install_sql($basename)
    {
        $path = $this->get_sql_file_path($basename);

        if (!is_file($path)) {
            throw new Exception('SQL file not found: ' . $path);
        }

        $this->execute_sql_file($path);
        $this->forget_table_cache();
    }

    /**
     * Throw if a database query returned FALSE (db_debug off does not raise).
     *
     * @param mixed  $result      Return value from $this->db->query()
     * @param string $description Short context for the error message
     * @return void
     */
    protected function assert_db_query($result, $description)
    {
        if ($result !== FALSE) {
            return;
        }

        $error = $this->db->error();
        $code = isset($error['code']) ? $error['code'] : '';
        $message = isset($error['message']) ? $error['message'] : 'unknown error';

        if ($this->is_safe_to_skip_error($code, $this->db->dbdriver, $message)) {
            log_message('info', "Skipped (already applied) {$description}: {$message}");
            return;
        }

        $detail = $code !== '' && $code !== 0 ? "{$description} (error {$code}): {$message}" : "{$description}: {$message}";

        throw new Exception($detail);
    }

    /**
     * Rename a SQL Server table. ODBC may return FALSE for sp_rename warning 15477
     * even when the rename succeeded — verify the new table exists before failing.
     *
     * @param string $old_name
     * @param string $new_name
     * @return void
     */
    protected function sqlsrv_rename_table($old_name, $new_name)
    {
        if ($this->db->dbdriver !== 'sqlsrv') {
            throw new Exception('sqlsrv_rename_table requires sqlsrv driver');
        }

        $sql = 'EXEC sp_rename ' . $this->db->escape($old_name) . ', ' . $this->db->escape($new_name);
        $result = $this->db->query($sql);

        unset($this->db->data_cache['table_names']);

        if ($this->db->table_exists($new_name)) {
            return;
        }

        $this->assert_db_query($result, $sql);
    }

    /**
     * Drop CI3's cached table list after raw CREATE/DROP TABLE.
     * dbforge updates this cache; $this->db->query() does not.
     *
     * @return void
     */
    protected function forget_table_cache()
    {
        unset($this->db->data_cache['table_names']);
    }

    /**
     * Run archived migration steps bundled into a consolidated release migration.
     * Each step must be idempotent (safe to re-run after partial failure).
     *
     * @param array<int,string> $filenames Basenames under application/migrations/archived/
     * @return void
     */
    protected function run_archived_steps(array $filenames)
    {
        $total = count($filenames);
        $index = 0;

        foreach ($filenames as $filename) {
            $index++;
            echo "\n" . str_repeat('=', 72) . "\n";
            echo "Bundled step {$index}/{$total}: {$filename}\n";
            echo str_repeat('=', 72) . "\n\n";
            $this->emit_flush();

            $this->run_archived_step($filename);
        }
    }

    /**
     * @param string $filename Basename under application/migrations/archived/
     * @return void
     */
    protected function run_archived_step($filename)
    {
        $path = APPPATH . 'migrations/archived/' . $filename;

        if (!is_file($path)) {
            throw new Exception('Archived migration not found: ' . $path);
        }

        require_once $path;

        $class = $this->archived_migration_class($filename);

        if (!class_exists($class, FALSE)) {
            throw new Exception("Migration class not found: {$class} (from {$filename})");
        }

        $migration = new $class();

        if (!method_exists($migration, 'up')) {
            throw new Exception("Migration {$class} has no up() method");
        }

        $migration->up();
    }

    /**
     * @param string $filename
     * @return string Fully-qualified migration class name
     */
    protected function archived_migration_class($filename)
    {
        $base = basename($filename, '.php');
        $parts = explode('_', $base);
        array_shift($parts);

        return 'Migration_' . ucfirst(strtolower(implode('_', $parts)));
    }

    /**
     * @param string $table
     * @param string $column
     * @return bool
     */
    protected function column_exists($table, $column)
    {
        return $this->db->field_exists($column, $table);
    }

    /**
     * @param string $table
     * @return bool
     */
    protected function table_exists($table)
    {
        return $this->db->table_exists($table);
    }

    /**
     * Reliable SQL Server column check (do not use OBJECT_ID(?) with bound params).
     *
     * @param string $table
     * @param string $column
     * @return bool
     */
    /**
     * Named sqlsrv_has_column (not sqlsrv_column_exists) to avoid clashing with
     * private sqlsrv_column_exists() helpers in archived migration classes.
     */
    protected function sqlsrv_has_column($table, $column)
    {
        if ($this->db->dbdriver !== 'sqlsrv') {
            return $this->column_exists($table, $column);
        }

        $result = $this->db->query(
            'SELECT 1 AS present FROM sys.columns c
             INNER JOIN sys.tables t ON c.object_id = t.object_id
             WHERE t.name = ' . $this->db->escape($table) . '
             AND c.name = ' . $this->db->escape($column)
        );

        return $result && $result->num_rows() > 0;
    }

    /**
     * @param string $constraint_name
     * @return bool
     */
    protected function sqlsrv_constraint_exists($constraint_name)
    {
        if ($this->db->dbdriver !== 'sqlsrv') {
            return FALSE;
        }

        $result = $this->db->query(
            "SELECT 1 AS present FROM sys.objects
             WHERE name = " . $this->db->escape($constraint_name) . "
             AND type IN ('F','PK','UQ','C','D')"
        );

        return $result && $result->num_rows() > 0;
    }

    /**
     * @param string $table
     * @param string $index_name
     * @return bool
     */
    protected function index_exists($table, $index_name)
    {
        $driver = $this->db->dbdriver;

        if (in_array($driver, array('mysql', 'mysqli'), TRUE)) {
            $result = $this->db->query(
                'SHOW INDEX FROM `' . str_replace('`', '', $table) . '` WHERE Key_name = ' . $this->db->escape($index_name)
            );

            return $result && $result->num_rows() > 0;
        }

        if ($driver === 'sqlsrv') {
            $result = $this->db->query(
                "SELECT 1 AS present FROM sys.indexes i
                 INNER JOIN sys.tables t ON i.object_id = t.object_id
                 WHERE t.name = " . $this->db->escape($table) . "
                 AND i.name = " . $this->db->escape($index_name)
            );

            return $result && $result->num_rows() > 0;
        }

        return FALSE;
    }

    /**
     * Convert MySQL tables to InnoDB when they are not already InnoDB.
     *
     * Installs from NADA 4 / early NADA 5 created surveys, variables and citations
     * as MyISAM. MyISAM silently ignores FOREIGN KEY clauses on ALTER TABLE, and an
     * InnoDB table cannot reference a MyISAM table (error 1005, errno 150), so any
     * table referenced by a foreign key must be converted first. No-op on SQL Server.
     *
     * @param string[] $tables
     * @return void
     */
    protected function ensure_innodb(array $tables)
    {
        if (!in_array($this->db->dbdriver, array('mysql', 'mysqli'), TRUE)) {
            return;
        }

        foreach ($tables as $table) {
            if (!$this->table_exists($table)) {
                continue;
            }

            $query = $this->db->query(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                array($table)
            );
            $row = $query ? $query->row_array() : NULL;
            $engine = $row && isset($row['ENGINE']) ? $row['ENGINE'] : '';

            if ($engine === '' || strcasecmp($engine, 'InnoDB') === 0) {
                continue;
            }

            echo "Converting {$table} from {$engine} to InnoDB (may take a while on large tables)\n";
            $this->emit_flush();

            $this->assert_db_query(
                $this->db->query('ALTER TABLE `' . $table . '` ENGINE=InnoDB'),
                "Convert {$table} to InnoDB"
            );
            log_message('info', "Converted {$table} from {$engine} to InnoDB");
        }

        $this->forget_table_cache();
    }

    /**
     * @param string $name configurations.name
     * @param array<string,mixed> $row
     * @return void
     */
    protected function insert_configuration_if_missing($name, array $row)
    {
        if (!$this->table_exists('configurations')) {
            return;
        }

        $this->db->where('name', $name);
        $query = $this->db->get('configurations', 1);

        if ($query && $query->num_rows() > 0) {
            echo "SKIP: configurations.{$name} already exists\n";
            return;
        }

        $row['name'] = $name;
        $this->db->insert('configurations', $row);
    }
}

