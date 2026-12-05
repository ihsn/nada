<?php

require(APPPATH.'/libraries/MY_REST_Controller.php');

/**
 * Admin Solr ops API.
 *
 * Base URL: /api/admin/solr
 * Auth: session or API key; ACL configurations/edit (same gate as admin/Solr).
 * Cookie-session writes require CSRF (require_session_csrf).
 */
class Solr extends MY_REST_Controller
{
	public function __construct()
	{
		parent::__construct();
		$this->load->library('Solr_manager');
		$this->load->library('search_index_manager');
		$this->is_authenticated_or_die();
		$this->require_access('configurations', 'edit');
		$this->require_session_csrf();
	}


    function ping_get()
    {
        try{
			$output=$this->solr_manager->ping_test();
			$output=array(
                'status'=>'success',
                'result'=>$output
			);
			$this->set_response($output, REST_Controller::HTTP_OK);			
		}
		catch(Exception $e){
            $error_output=array(
				'status'=>'failed',
				'message'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);			
		}
    }


    /**
	 *
	 * Import surveys in batches
	 *
	 * @start_row start importing from a row number or NULL to start from first id
	 * @limit number of records to read at a time
	 *
	 * */
	public function import_surveys_batch_post($start_row=NULL, $limit=10)
	{
        if ($this->_refuse_while_background()) {
            return;
        }
        $debug = $this->get('debug') === 'true' || $this->get('debug') === true;
        
        if ($debug) {
            $this->db->save_queries = TRUE;
        }
		        
        try{
			$since=time();
			$output=$this->solr_manager->import_surveys_batch($start_row, $limit, $loop=false);
			if (is_array($output) && !empty($output['last_row_id'])) {
				$this->_track('survey', (int) $start_row, (int) $output['last_row_id'], $since, array(Search_index_manager::CLASS_PARTIAL));
			}
			$response=array(
                'status'=>'success',
                'result'=>$output
			);
			
			if ($debug) {
				$profiler_data = array(
					'query_count' => $this->db->query_count,
					'queries' => array(),
					'total_time' => 0
				);
				
				if (isset($this->db->queries) && is_array($this->db->queries)) {
					$total_time = 0;
					foreach ($this->db->queries as $key => $query) {
						$time = isset($this->db->query_times[$key]) ? $this->db->query_times[$key] : 0;
						$total_time += $time;
						$profiler_data['queries'][] = array(
							'query' => $query,
							'time' => $time
						);
					}
					$profiler_data['total_time'] = $total_time;
				}
				
				$response['debug'] = $profiler_data;
			}
			
			$this->set_response($response, REST_Controller::HTTP_OK);			
		}
		catch(Exception $e){
            $error_output=array(
				'status'=>'failed',
				'message'=>$e->getMessage()
			);
			
			if ($debug) {
				$profiler_data = array(
					'query_count' => isset($this->db->query_count) ? $this->db->query_count : 0,
					'queries' => array(),
					'total_time' => 0
				);
				
				if (isset($this->db->queries) && is_array($this->db->queries)) {
					$total_time = 0;
					foreach ($this->db->queries as $key => $query) {
						$time = isset($this->db->query_times[$key]) ? $this->db->query_times[$key] : 0;
						$total_time += $time;
						$profiler_data['queries'][] = array(
							'query' => $query,
							'time' => $time
						);
					}
					$profiler_data['total_time'] = $total_time;
				}
				
				$error_output['debug'] = $profiler_data;
			}
			
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);			
		}
    }
    

    /**
	 *
	 * Import variables in batches
	 *
	 * @start_row start importing from a row number or NULL to start from first id
	 * @limit total number of records to process (not batch size)
	 * @max_time_seconds maximum execution time in seconds (default: 25)
	 * @internal_batch_size number of rows to fetch per database query (default: 100)
	 *
	 * */
	public function import_variables_batch_post($start_row=0, $limit=100)
	{
        if ($this->_refuse_while_background()) {
            return;
        }
        $debug = $this->get('debug') === 'true' || $this->get('debug') === true;
        $max_time_seconds = (int)$this->get('max_time_seconds');
        if ($max_time_seconds <= 0) {
            $max_time_seconds = 25;
        }
        
        $internal_batch_size = (int)$this->get('internal_batch_size');
        if ($internal_batch_size <= 0) {
            $internal_batch_size = 100;
        }
        
        if ($debug) {
            $this->db->save_queries = TRUE;
        }
        
        try{
            $start_time = microtime(true);
            $current_start_row = $start_row;
            $total_processed = 0;
            $batches_processed = 0;
            $last_row_id = null;
            $limit_reached = false;
            $time_limit_reached = false;
            $no_more_rows = false;
            
            set_time_limit($max_time_seconds + 5);
            
            while (true) {
                $elapsed_time = microtime(true) - $start_time;
                
                if ($elapsed_time >= $max_time_seconds) {
                    $time_limit_reached = true;
                    break;
                }
                
                if ($total_processed >= $limit) {
                    $limit_reached = true;
                    break;
                }
                
                $remaining_needed = $limit - $total_processed;
                $batch_size = min($internal_batch_size, $remaining_needed);
                
                $batch_result = $this->solr_manager->import_variables_batch($current_start_row, $batch_size, $loop=false);
                
                if ($batch_result === false || !isset($batch_result['rows_processed']) || $batch_result['rows_processed'] == 0) {
                    $no_more_rows = true;
                    break;
                }
                
                $rows_in_batch = $batch_result['rows_processed'];
                $total_processed += $rows_in_batch;
                $batches_processed++;
                $last_row_id = $batch_result['last_row_id'];
                $current_start_row = $last_row_id;
                
                if ($rows_in_batch < $batch_size) {
                    $no_more_rows = true;
                    break;
                }
            }
            
            $elapsed_time = microtime(true) - $start_time;
            
            $output = array(
                'rows_processed' => $total_processed,   // alias used by UI progress tracker
                'total_processed' => $total_processed,
                'target_limit' => $limit,
                'remaining' => max(0, $limit - $total_processed),
                'batches_processed' => $batches_processed,
                'last_row_id' => $last_row_id,
                'elapsed_time' => round($elapsed_time, 2),
                'limit_reached' => $limit_reached,
                'time_limit_reached' => $time_limit_reached,
                'has_more' => !$limit_reached && !$time_limit_reached && !$no_more_rows && $last_row_id !== null
            );
            
			$response=array(
                'status'=>'success',
                'result'=>$output
			);
			
			if ($debug) {
				$profiler_data = array(
					'query_count' => $this->db->query_count,
					'queries' => array(),
					'total_time' => 0
				);
				
				if (isset($this->db->queries) && is_array($this->db->queries)) {
					$total_time = 0;
					foreach ($this->db->queries as $key => $query) {
						$time = isset($this->db->query_times[$key]) ? $this->db->query_times[$key] : 0;
						$total_time += $time;
						$profiler_data['queries'][] = array(
							'query' => $query,
							'time' => $time
						);
					}
					$profiler_data['total_time'] = $total_time;
				}
				
				$response['debug'] = $profiler_data;
			}
			
			$this->set_response($response, REST_Controller::HTTP_OK);			
		}
		catch(Exception $e){
            $error_output=array(
				'status'=>'failed',
				'message'=>$e->getMessage()
			);
			
			if ($debug) {
				$profiler_data = array(
					'query_count' => isset($this->db->query_count) ? $this->db->query_count : 0,
					'queries' => array(),
					'total_time' => 0
				);
				
				if (isset($this->db->queries) && is_array($this->db->queries)) {
					$total_time = 0;
					foreach ($this->db->queries as $key => $query) {
						$time = isset($this->db->query_times[$key]) ? $this->db->query_times[$key] : 0;
						$total_time += $time;
						$profiler_data['queries'][] = array(
							'query' => $query,
							'time' => $time
						);
					}
					$profiler_data['total_time'] = $total_time;
				}
				
				$error_output['debug'] = $profiler_data;
			}
			
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);			
		}
		
    }


    /**
     * Import all variables for a single survey with survey metadata loaded once
     * @param int $survey_id Survey ID
     * @param int $start_row Starting variable row number (default: 0)
     * @param int $limit Number of variables per batch (default: 200)
     */
    public function import_variables_by_survey_batch_post($survey_id, $start_row=0, $limit=200)
    {
        if ($this->_refuse_while_background()) {
            return;
        }
        try{            
            $auto_process_all = ($start_row == 0 && $limit == 200);
            $loop = $auto_process_all ? true : false;
            
            log_message('info', 'Starting variable import for survey ' . $survey_id . ' - Auto process all: ' . ($auto_process_all ? 'Yes' : 'No'));
            
            $since = time();
            $output = $this->solr_manager->import_variables_by_survey_batch($survey_id, $start_row, $limit, $loop);
            if ($auto_process_all) {
                // every variable of the study in this request
                $this->_track('survey', (int) $survey_id - 1, (int) $survey_id, $since, array(Search_index_manager::CLASS_VARIABLES));
            }
            $output = array(
                'status' => 'success',
                'result' => $output,
                'auto_process_all' => $auto_process_all
            );
            $this->set_response($output, REST_Controller::HTTP_OK);			
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);			
        }
    }


    /**
	 *
	 * Import citations in batches
	 *
	 * @start_row start importing from a row number or NULL to start from first id
	 * @limit number of records to read at a time
	 *
	 * */
	public function import_citations_batch_post($start_row=0, $limit=5000)
	{
        if ($this->_refuse_while_background()) {
            return;
        }
        try{
			$since=time();
			$output=$this->solr_manager->import_citations_batch($start_row, $limit, $loop=false);
			if (is_array($output) && !empty($output['last_row_id'])) {
				$this->_track('citation', (int) $start_row, (int) $output['last_row_id'], $since,
					array(Search_index_manager::CLASS_PARTIAL, Search_index_manager::CLASS_FULL));
			}
			$output=array(
                'status'=>'success',
                'result'=>$output
			);
			$this->set_response($output, REST_Controller::HTTP_OK);			
		}
		catch(Exception $e){
            $error_output=array(
				'status'=>'failed',
				'message'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);			
		}
		
    }
    

    public function db_counts_get()
    {	 
        try{
            $output=$this->solr_manager->count_database_records();
            $output=array(
                'status'=>'success',
                'result'=>$output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);			
        }
        catch(Exception $e){
            $error_output=array(
                'status'=>'failed',
                'message'=>$e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);			
        }
    }

    public function index_counts_get()
    {
        try{
            $output=$this->solr_manager->count_solr_records();
            
            try {
                $output['last_dataset']=$this->solr_manager->get_last_document_id(1);
            } catch (Exception $e) {
                $output['last_dataset'] = null;
            }
            
            try {
                $output['last_variable']=$this->solr_manager->get_last_document_id(2);
            } catch (Exception $e) {
                $output['last_variable'] = null;
            }
            
            try {
                $output['last_citation']=$this->solr_manager->get_last_document_id(3);
            } catch (Exception $e) {
                $output['last_citation'] = null;
            }

            $output=array(
                'status'=>'success',
                'result'=>$output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);			
        }
        catch(Exception $e){
            $error_output=array(
                'status'=>'failed',
                'message'=>$e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);			
        }
    }

    public function index_last_document_id_get()
    {
        try{
            $output=$this->solr_manager->get_last_document_id();
            $output=array(
                'status'=>'success',
                'result'=>$output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);			
        }
        catch(Exception $e){
            $error_output=array(
                'status'=>'failed',
                'message'=>$e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);			
        }
    }


    public function clear_index_post()
    {
        if ($this->_refuse_while_background()) {
            return;
        }
        try{
            $output=$this->solr_manager->clear_index();
            $output=array(
                'status'=>'success',
                'result'=>$output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);			
        }
        catch(Exception $e){
            $error_output=array(
                'status'=>'failed',
                'message'=>$e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);			
        }
    }

    public function commit_get()
    {        
        try{
            $output=$this->solr_manager->commit_index_changes();
            $output=array(
                'status'=>'success',
                'result'=>$output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);			
        }
        catch(Exception $e){
            $error_output=array(
                'status'=>'failed',
                'message'=>$e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);			
        }
    }

    /**
     * Schema Management Methods
     */
    
    public function schema_get()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            $output = $schema_manager->get_schema();
            $output = array(
                'status' => 'success',
                'result' => $output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_fields_get()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            $output = $schema_manager->get_fields();
            $output = array(
                'status' => 'success',
                'result' => $output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_setup_variables_get()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            // Check if replace parameter is provided
            $replace_existing = $this->get('replace') === 'true' || $this->get('replace') === '1';
            
            $output = $schema_manager->setup_variable_fields($replace_existing);
            $output = array(
                'status' => 'success',
                'result' => $output,
                'replace_existing' => $replace_existing
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_setup_surveys_get()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            //check if replace parameter is provided
            $replace_existing = $this->get('replace') === 'true' || $this->get('replace') === '1';
            
            //survey fields for embedding in variable documents (denormalized)
            $output = $schema_manager->setup_survey_fields($replace_existing);
            $output = array(
                'status' => 'success',
                'result' => $output,
                'replace_existing' => $replace_existing,
                'note' => 'This sets up survey fields for embedding in variable documents (denormalized model)'
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_setup_survey_documents_get()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            //check if replace parameter is provided
            $replace_existing = $this->get('replace') === 'true' || $this->get('replace') === '1';
            
            //comprehensive schema for actual survey documents (doctype=1)
            $output = $schema_manager->setup_survey_document_fields($replace_existing);
            $output = array(
                'status' => 'success',
                'result' => $output,
                'replace_existing' => $replace_existing,
                'note' => 'This sets up comprehensive schema for actual survey documents (doctype=1)'
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_setup_complete_get()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            $replace_existing = $this->get('replace') === 'true' || $this->get('replace') === '1';
            
            $output = $schema_manager->setup_complete_schema($replace_existing);
            $output = array(
                'status' => 'success',
                'result' => $output,
                'replace_existing' => $replace_existing
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_validate_get()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            $output = $schema_manager->validate_schema();
            $output = array(
                'status' => 'success',
                'result' => $output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_setup_status_get()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            $output = $schema_manager->check_schema_setup_status();
            $output = array(
                'status' => 'success',
                'result' => $output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage(),
                'result' => array(
                    'setup_complete' => false,
                    'can_index' => false,
                    'status' => 'error'
                )
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_stats_get()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            $output = $schema_manager->get_schema_stats();
            $output = array(
                'status' => 'success',
                'result' => $output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_debug_get()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            $config_check = array(
                'solr_schema_fields' => $this->config->item('solr_schema_fields', 'solr'),
                'all_solr_config' => $this->config->item('solr'),
                'config_file_loaded' => $this->config->is_loaded('solr')
            );
            
            $output = array(
                'config_check' => $config_check,
                'configured_variable_fields' => $schema_manager->get_configured_variable_fields(),
                'configured_survey_fields' => $schema_manager->get_configured_survey_fields(),
                'all_configured_fields' => $schema_manager->get_all_configured_fields()
            );
            
            $output = array(
                'status' => 'success',
                'result' => $output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_connection_test_get()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            $output = $schema_manager->test_connection();
            $output = array(
                'status' => 'success',
                'result' => $output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_test_command_get()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            $output = $schema_manager->test_schema_command();
            $output = array(
                'status' => 'success',
                'result' => $output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_field_usage_get($field_name)
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            $output = $schema_manager->get_field_usage($field_name);
            $output = array(
                'status' => 'success',
                'result' => $output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_copy_fields_get()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            $output = $schema_manager->get_copy_fields();
            $output = array(
                'status' => 'success',
                'result' => $output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_delete_copy_field_post()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            $source = $this->post('source');
            $dest = $this->post('dest');
            
            if (empty($source) || empty($dest)) {
                $this->set_response(array(
                    'status' => 'failed',
                    'message' => 'source and dest are required'
                ), REST_Controller::HTTP_BAD_REQUEST);
                return;
            }
            
            $output = $schema_manager->delete_copy_field($source, $dest);
            $output = array(
                'status' => 'success',
                'result' => $output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_field_types_get()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            $output = $schema_manager->get_available_field_types();
            $output = array(
                'status' => 'success',
                'result' => $output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_replace_field_post()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            $field_name = $this->post('field_name');
            $new_definition = $this->post('new_definition');
            
            if (empty($field_name) || empty($new_definition)) {
                $this->set_response(array(
                    'status' => 'failed',
                    'message' => 'field_name and new_definition are required'
                ), REST_Controller::HTTP_BAD_REQUEST);
                return;
            }
            
            $output = $schema_manager->replace_field($field_name, $new_definition);
            $output = array(
                'status' => 'success',
                'result' => $output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_update_field_properties_post()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            $field_name = $this->post('field_name');
            $properties = $this->post('properties');
            
            if (empty($field_name) || empty($properties)) {
                $this->set_response(array(
                    'status' => 'failed',
                    'message' => 'field_name and properties are required'
                ), REST_Controller::HTTP_BAD_REQUEST);
                return;
            }
            
            $output = $schema_manager->update_field_properties($field_name, $properties);
            $output = array(
                'status' => 'success',
                'result' => $output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    public function schema_copy_field_post()
    {
        try{
            $this->load->library('Solr_schema_manager');
            $schema_manager = new Solr_schema_manager();
            
            $source_field = $this->post('source_field');
            $dest_field = $this->post('dest_field');
            
            if (empty($source_field) || empty($dest_field)) {
                $this->set_response(array(
                    'status' => 'failed',
                    'message' => 'source_field and dest_field are required'
                ), REST_Controller::HTTP_BAD_REQUEST);
                return;
            }
            
            $output = $schema_manager->copy_field($source_field, $dest_field);
            $output = array(
                'status' => 'success',
                'result' => $output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Survey metadata configuration methods
     */
    
    public function survey_metadata_config_get()
    {
        try{
            $output = array(
                'solr_variable_include_survey_metadata' => $this->config->item('solr_variable_include_survey_metadata'),
                'solr_survey_metadata_fields' => $this->config->item('solr_survey_metadata_fields')
            );
            
            $output = array(
                'status' => 'success',
                'result' => $output
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Get all survey IDs from database
     */
    public function get_all_survey_ids_get()
    {
        try{
            $this->load->model('catalog_model');
            $survey_ids = $this->catalog_model->get_all_survey_ids();
            
            $output = array(
                'status' => 'success',
                'result' => array(
                    'survey_ids' => $survey_ids
                )
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Core Management Methods
     */
    
    /**
     * Create a new Solr core
     * POST /api/admin/solr/core_create/{core_name}?instance_dir={dir}&config_set={set}
     */
    public function core_create_post($core_name)
    {
        try{
            $instance_dir = $this->get('instance_dir') ?: $core_name;
            // Allow empty config_set - if not provided or empty, don't set it (let Solr use default)
            $config_set = $this->get('config_set');
            if (empty($config_set)) {
                $config_set = null; // Don't set configSet parameter
            }
            
            $result = $this->solr_manager->create_core($core_name, $instance_dir, $config_set);
            
            $output = array(
                'status' => 'success',
                'result' => $result
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    /**
     * List all Solr cores
     * GET /api/admin/solr/core_list
     */
    public function core_list_get()
    {
        try{
            $cores = $this->solr_manager->list_cores();
            
            $output = array(
                'status' => 'success',
                'result' => $cores
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    /**
     * Get status of a specific core
     * GET /api/admin/solr/core_status/{core_name}
     */
    public function core_status_get($core_name)
    {
        try{
            $status = $this->solr_manager->get_core_status($core_name);
            
            if ($status === null) {
                $output = array(
                    'status' => 'failed',
                    'message' => "Core '$core_name' not found"
                );
                $this->set_response($output, REST_Controller::HTTP_NOT_FOUND);
            } else {
                $output = array(
                    'status' => 'success',
                    'result' => $status
                );
                $this->set_response($output, REST_Controller::HTTP_OK);
            }
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    /**
     * Check if configured core exists and get its status
     * GET /api/admin/solr/core_check_configured
     */
    public function core_check_configured_get()
    {
        try{
            //get configured core name from Solr_manager
            $configured_core = $this->solr_manager->get_configured_core_name();            
            $configured_core = trim($configured_core);
                        
            if (empty($configured_core)) {
                $output = array(
                    'status' => 'error',
                    'message' => 'No core configured in solr.php config file. Please set $config[\'solr_collection\']',
                    'configured_core' => null,
                    'exists' => false
                );
                $this->set_response($output, REST_Controller::HTTP_OK);
                return;
            }
            
            $status = null;
            $exists = false;
            $status_error = null;
            
            try {
                $status = $this->solr_manager->get_core_status($configured_core);
                $exists = ($status !== null && $status !== false && (is_array($status) ? !empty($status) : true));
            } catch (Exception $e) {
                log_message('debug', 'Core status check exception (core may not exist): ' . $e->getMessage());
                $status = null;
                $exists = false;
                $status_error = $e->getMessage();
            }
            
            $output = array(
                'status' => 'success',
                'configured_core' => $configured_core,
                'exists' => $exists,
                'core_status' => $status,
                'status_error' => $status_error
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            log_message('error', 'Error checking configured core: ' . $e->getMessage());
            log_message('error', 'Error stack trace: ' . $e->getTraceAsString());
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    /**
     * Get Solr system information including version
     * GET /api/admin/solr/system_info
     */
    public function system_info_get()
    {
        try{
            $system_info = $this->solr_manager->get_solr_system_info();
            
            $output = array(
                'status' => 'success',
                'result' => $system_info
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    /**
     * Delete/unload a Solr core
     * POST /api/admin/solr/core_delete/{core_name}?delete_index=true&delete_data_dir=true&delete_instance_dir=true
     */
    public function core_delete_post($core_name)
    {
        try{
            $delete_index = $this->get('delete_index') !== 'false';
            $delete_data_dir = $this->get('delete_data_dir') !== 'false';
            $delete_instance_dir = $this->get('delete_instance_dir') !== 'false';
            
            $result = $this->solr_manager->delete_core($core_name, $delete_index, $delete_data_dir, $delete_instance_dir);
            
            $output = array(
                'status' => 'success',
                'result' => $result
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }
    
    /**
     * Reload a Solr core
     * GET /api/admin/solr/core_reload/{core_name}
     */
    public function core_reload_get($core_name)
    {
        try{
            $result = $this->solr_manager->reload_core($core_name);
            
            $output = array(
                'status' => 'success',
                'result' => $result
            );
            $this->set_response($output, REST_Controller::HTTP_OK);
        }
        catch(Exception $e){
            $error_output = array(
                'status' => 'failed',
                'message' => $e->getMessage()
            );
            $this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
        }
    }

    // -------------------------------------------------------------------------
    // Indexing in the background: the NADA worker (cli/worker, install/WORKER_SERVICE.md)
    // -------------------------------------------------------------------------

    /**
     * GET background: the worker (running, heartbeat), the newest background run (Solr_index_job::latest()), and the
     * search index queue for Solr (processing mode, pending, failed).
     */
    public function background_get()
    {
        try {
            $this->load->library('search_index_manager');
            $tables = $this->db->table_exists('worker_jobs');
            $run = null;
            $blocking = false;
            if ($tables) {
                $this->load->library('solr_index_job');
                $run = $this->solr_index_job->latest();
                $blocking = $this->solr_index_job->blocking();
            }
            $status = $this->search_index_manager->status();
            $tracking = null;
            if ($status['index_engine'] === 'solr' && $status['tracking_enabled']) {
                // what search_index_state says against the catalog: recorded indexed, missing, stale
                try {
                    $m = $this->search_index_manager;
                    $tracking = array(
                        'tracked_since' => $status['tracked'] ? $status['tracked']['tracked_since'] : null,
                        'indexed'       => (int) $status['state']['indexed'],
                        'failed'        => (int) $status['state']['failed'],
                        'missing'       => array(
                            'studies'   => $m->diff_missing('survey', 1)['total'],
                            'citations' => $m->diff_missing('citation', 1)['total'],
                        ),
                        'stale'         => array(
                            'studies'   => $m->diff_stale('survey', 1)['total'],
                            'citations' => $m->diff_stale('citation', 1)['total'],
                        ),
                    );
                } catch (Search_index_exception $e) {
                    $tracking = null;
                }
            }
            $this->set_response(array(
                'status' => 'success',
                'result' => array(
                    'worker_tables' => $tables,
                    'worker'        => $status['worker'],
                    'run'           => $run,
                    // browser indexing and Clear index wait: a run is active and a worker is running
                    'blocking'      => $blocking,
                    'index_engine'  => $status['index_engine'],
                    'processing'    => $status['processing'],
                    'queue'         => array(
                        'pending'           => (int) $status['queue']['pending'],
                        'failed'            => (int) $status['queue']['failed'],
                        'oldest_pending_at' => $status['queue']['oldest_pending_at'],
                    ),
                    'tracking'      => $tracking,
                    'now'           => time(),
                ),
            ), REST_Controller::HTTP_OK);
        }
        catch (Exception $e) {
            $this->set_response(array('status' => 'failed', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
        }
    }

    /**
     * POST background_start {"what": "all|studies|variables|citations|survey", "sid": 12}: queue a reindex for the
     * worker. 409 when a run is already queued or running.
     */
    public function background_start_post()
    {
        try {
            if (!$this->db->table_exists('worker_jobs')) {
                throw new InvalidArgumentException('The worker tables are missing: run the migrations (php index.php cli/migrate latest).');
            }
            $body = $this->_json_body();
            $what = (string) ($body['what'] ?? $this->input->post('what') ?? '');
            $sid = $body['sid'] ?? $this->input->post('sid');
            $this->load->library('solr_index_job');
            $id = $this->solr_index_job->queue($what, $sid);
            $this->set_response(array('status' => 'success', 'result' => array('job_id' => $id, 'run' => $this->solr_index_job->latest())), REST_Controller::HTTP_OK);
        }
        catch (RuntimeException $e) {
            $this->set_response(array('status' => 'failed', 'message' => $e->getMessage()), REST_Controller::HTTP_CONFLICT);
        }
        catch (Exception $e) {
            $this->set_response(array('status' => 'failed', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
        }
    }

    /** POST background_cancel: cancel the background run (a running slice finishes first, up to a few seconds). */
    public function background_cancel_post()
    {
        try {
            $n = 0;
            if ($this->db->table_exists('worker_jobs')) {
                $this->load->library('worker_jobs');
                $this->load->library('solr_index_job');
                $n = $this->worker_jobs->cancel(Solr_index_job::JOB_TYPE);
            }
            $this->set_response(array('status' => 'success', 'result' => array('cancelled' => $n)), REST_Controller::HTTP_OK);
        }
        catch (Exception $e) {
            $this->set_response(array('status' => 'failed', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
        }
    }

    /**
     * POST tracking_sync: queue the studies and citations the tracking has not recorded indexed (missing) and the
     * documents of deleted ones (stale), for the worker (Search_index_manager::sync()).
     */
    public function tracking_sync_post()
    {
        try {
            $counts = $this->search_index_manager->sync('all');
            $this->set_response(array('status' => 'success', 'result' => $counts), REST_Controller::HTTP_OK);
        }
        catch (Exception $e) {
            $this->set_response(array('status' => 'failed', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
        }
    }

    /** POST queue_retry_failed: the failed search index changes back to pending, for the worker (or the next edit). */
    public function queue_retry_failed_post()
    {
        try {
            $this->load->library('search_index_manager');
            $n = $this->search_index_manager->requeue_failed();
            $this->set_response(array('status' => 'success', 'result' => array('requeued' => $n)), REST_Controller::HTTP_OK);
        }
        catch (Exception $e) {
            $this->set_response(array('status' => 'failed', 'message' => $e->getMessage()), REST_Controller::HTTP_BAD_REQUEST);
        }
    }

    /**
     * Indexing from the browser while a worker runs a reindex would index the same documents twice: refused (409).
     * Only while a worker is running (Solr_index_job::blocking()): a run waiting for a worker blocks nothing.
     * Returns true when refused (the response is set).
     */
    private function _refuse_while_background()
    {
        $this->load->library('solr_index_job');
        if (!$this->solr_index_job->blocking()) {
            return false;
        }
        $this->set_response(array(
            'status'  => 'failed',
            'message' => 'The worker is running a background indexing run. Wait for it, or cancel it, first.',
        ), REST_Controller::HTTP_CONFLICT);
        return true;
    }

    /**
     * Record a browser batch in the search index tracking (Search_index_manager::record_indexed()). A browser pass
     * over the variables (import_variables_batch) is not recorded: a page may stop or resume anywhere, so it never
     * knows that a whole pass was done; the background run does.
     */
    private function _track($object_type, $after, $through, $since, array $classes)
    {
        $this->load->library('search_index_manager');
        $this->search_index_manager->record_indexed($object_type, $after, $through, $since, $classes);
    }

    private function _json_body()
    {
        $raw = trim((string) $this->input->raw_input_stream);
        if ($raw === '') {
            return array();
        }
        $data = json_decode($raw, true);
        return is_array($data) ? $data : array();
    }
}