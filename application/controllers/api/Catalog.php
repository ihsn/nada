<?php

require(APPPATH.'/libraries/MY_REST_Controller.php');

class Catalog extends MY_REST_Controller
{
	public function __construct()
	{
		parent::__construct();
		$this->load->helper("date");
		$this->load->model('Catalog_model');
		$this->load->model('Search_helper_model');
		$this->load->model('Dataset_model');
		$this->load->model('Data_file_model');
		$this->load->model('Variable_model');
		$this->load->model("Form_model");
		$this->load->library('Dataset_manager');
		$this->load->model('Facet_model');
		$this->load->config("facets");
	}

	/**
	 * 
	 * Get page size
	 * 
	 */
	private function get_page_size()
	{
		$page_size_max=100; // the most NADA-AI's searches serve in one page

		$page_size=(int)$this->input->get('ps');

		if ($page_size<1){
			return 15;//default page size
		}

		return min($page_size, $page_size_max);
	}

	/**
	 * Unpublished studies are returned only to a caller with study view.
	 * Everyone else gets the same not-found error as a missing id.
	 *
	 * @param int $sid
	 * @return void
	 */
	private function _require_public_dataset($sid)
	{
		$uid = $this->get_api_user_id();
		if ($this->acl_manager->dataset_is_publicly_readable($sid, $uid ? (int) $uid : null)) {
			return;
		}

		throw new Exception('DATASET_NOT_FOUND');
	}

	/**
	 * Page size for per-study variable listing (no keyword).
	 */
	private function get_variables_list_page_size()
	{
		$page_size_min = 1;
		$page_size_max = 1000;
		$page_size = (int) $this->input->get('ps');

		if ($page_size >= $page_size_min && $page_size <= $page_size_max) {
			return $page_size;
		}

		return 100;
	}

	/**
	 * Same rules as web Catalog: keyword listing → relevance desc; browse → site default / title.
	 *
	 * @return array{0:string,1:string}
	 */
	private function _normalize_catalog_sort_for_listing($fulltext_keywords, $sort_by, $sort_order)
	{
		$allowed_fields = array('year','title','nation','country','popularity','rank','relevance');
		$allowed_order  = array('asc','desc');
		$sb = trim((string) $sort_by);
		$so = strtolower(trim((string) $sort_order));
		if (! in_array($sb, $allowed_fields, true)) {
			$sb = '';
		}
		if (! in_array($so, $allowed_order, true)) {
			$so = '';
		}
		if (! class_exists('Catalog_study_sort', false)) {
			require_once APPPATH . 'libraries/Catalog_study_sort.php';
		}
		return Catalog_study_sort::resolve(
			trim((string) $fulltext_keywords),
			$sb,
			$so,
			$this->config->item('catalog_default_sort_by'),
			$this->config->item('catalog_default_sort_order')
		);
	}
	
	/**
	 * 
	 * Get a single dataset
	 * @copy of datasets/single_get
	 * 
	 */
	function index_get($idno=null)
	{	
		try{

			if(empty($idno)){
				return $this->search_get();
			}

			$sid=$this->get_sid_from_idno($idno);
			$this->_require_public_dataset($sid);

			$result=$this->Dataset_model->get_row($sid);
			array_walk($result, 'unix_date_to_gmt_row',array('created','changed'));
				
			if(!$result){
				throw new Exception("DATASET_NOT_FOUND");
			}

			// geospatial: rebuilds feature types from data_files/variables
			$result['metadata']=$result['type']==='geospatial'
				? $this->dataset_manager->get_metadata($sid,'geospatial')
				: $this->Dataset_model->get_metadata($sid);
			
			$response=array(
				'status'=>'success',
				'dataset'=>$result
			);			
			$this->set_response($response, REST_Controller::HTTP_OK);
		}
		catch(Exception $e){
			$error_output=array(
				'status'=>'failed',
				'message'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}
		catch(Error $e){
			$error_output=array(
				'status'=>'failed',
				'message'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}
	}


	/**
	 * DDI documentation PDF on-disk status (same rules as Catalog_admin::get_study_pdf).
	 *
	 * GET /api/catalog/pdf_documentation/{idno}
	 * GET /api/catalog/pdf_documentation?idno=...
	 *
	 * Query id_format=id when using numeric surveys.id. Response pdf_documentation.status: uptodate | outdated | na.
	 */
	function pdf_documentation_get($idno = null)
	{
		try {
			if ($idno === null || $idno === '') {
				$q = $this->input->get('idno');
				$idno = ($q !== null && trim((string) $q) !== '') ? trim((string) $q) : null;
			}

			if (! $idno) {
				throw new Exception('IDNO-NOT-PROVIDED');
			}

			$sid = $this->get_sid_from_idno($idno);
			$this->_require_public_dataset($sid);

			$this->load->library('catalog_admin');
			$info = $this->catalog_admin->get_study_pdf($sid);

			if (isset($info['path'])) {
				$info['filename'] = basename($info['path']);
				unset($info['path']);
			}

			$this->set_response(
				array(
					'status'             => 'success',
					'pdf_documentation'  => $info,
				),
				REST_Controller::HTTP_OK
			);
		}
		catch (Exception $e) {
			$this->set_response(
				array(
					'status'  => 'failed',
					'message' => $e->getMessage(),
				),
				REST_Controller::HTTP_BAD_REQUEST
			);
		}
		catch (Error $e) {
			$this->set_response(
				array(
					'status'  => 'failed',
					'message' => $e->getMessage(),
				),
				REST_Controller::HTTP_BAD_REQUEST
			);
		}
	}


	/**
	 * 
	 * Return a list of all study IDNOs in the catalog
	 * 
	 * 
	 */
	function list_idno_get($type=null)
	{	
		try{

			$result=$this->Dataset_model->get_list_all($type,$published=1);

			$response=array(
				'status'=>'success',
				'total'=>count($result),
				'records'=>$result				
			);			
			$this->set_response($response, REST_Controller::HTTP_OK);
		}
		catch(Exception $e){
			$error_output=array(
				'status'=>'failed',
				'message'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}
		catch(Error $e){
			$error_output=array(
				'status'=>'failed',
				'message'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}
	}
	
	
	/**
	 * 
	 * Search catalog
	 * 
	 */
	function search_get()
	{
		$include_facets = $this->input->get('include_facets');
		$catalog_browse = $this->input->get('catalog_browse');
		if ($include_facets === '1' || $include_facets === 1 || $catalog_browse === '1' || $catalog_browse === 1) {
			return $this->_browse_search_get($include_facets === '1' || $include_facets === 1);
		}

		$search_options=new StdClass;
		$limit=$this->get_page_size();

		//page parameters
		$search_options->collection		=xss_clean($this->input->get("collection"));
		$search_options->sk				=trim(xss_clean($this->input->get("sk")));
		$search_options->country		=xss_clean($this->input->get("country"));
		$search_options->view			=xss_clean($this->input->get("view"));
		$search_options->topic			=xss_clean($this->input->get("topic"));
		$search_options->from			=xss_clean($this->input->get("from"));
		$search_options->to				=xss_clean($this->input->get("to"));
		$search_options->sort_by		=xss_clean($this->input->get("sort_by"));
		$search_options->sort_order		=xss_clean($this->input->get("sort_order"));
		$search_options->page			=(int)xss_clean($this->input->get("page"));
		$search_options->page			=($search_options->page >0) ? $search_options->page : 1;		
		$search_options->dtype			=xss_clean($this->input->get("dtype"));
		$search_options->tag			=xss_clean($this->input->get("tag"));
		$search_options->sid			=xss_clean($this->input->get("sid"));
		$search_options->type			=xss_clean($this->input->get("type"));
		$search_options->country_iso3	=xss_clean($this->input->get("country_iso3"));
		$search_options->tab_type		=xss_clean($this->input->get("tab_type"));
		$search_options->ps				=xss_clean($this->input->get("ps"));
		$offset=						($search_options->page-1)*$limit;

		$repo_for_tab = xss_clean($this->input->get("repo"));
		$search_options->tab_type = $this->Search_helper_model->validate_catalog_tab_type(
			$search_options->tab_type,
			($repo_for_tab !== false && $repo_for_tab !== null && trim((string) $repo_for_tab) !== '') ? $repo_for_tab : null
		);

		if($search_options->tab_type!=''){
			$search_options->type=$search_options->tab_type;
		} else {
			$search_options->type = $this->Search_helper_model->filter_catalog_type_param($search_options->type);
		}

		list($sort_by_resolved, $sort_order_resolved) = $this->_normalize_catalog_sort_for_listing(
			$search_options->sk,
			$search_options->sort_by,
			$search_options->sort_order
		);

		$params=array(
			'collections'		=> $search_options->collection,
			'study_keywords'	=> $search_options->sk,
			'countries'			=> $search_options->country,
			'topics'			=> $search_options->topic,
			'regions'			=> $this->_parse_search_ids_param($this->input->get('region')),
			'data_class'		=> $this->_parse_search_ids_param($this->input->get('data_class')),
			'from'				=> $search_options->from,
			'to'				=> $search_options->to,
			'tags'				=> $search_options->tag,
			'sort_by'			=> $sort_by_resolved,
			'sort_order'		=> $sort_order_resolved,
			//'repo'=>$search_options->filter->repo,
			'repo'				=> $this->security->xss_clean($this->input->get("repo")),
			'dtype'				=> $this->Form_model->map_name_to_id($search_options->dtype),
			'sid'				=> $search_options->sid,
			'type'				=> $search_options->type,
			'country_iso3'		=> $search_options->country_iso3,
			'ps'				=> $this->security->xss_clean($this->input->get("ps")),
			'created'			=> $this->security->xss_clean($this->input->get("created")),
			// a browse (no keyword) past max_offset studies continues by cursor (next_cursor/prev_cursor of a result)
			'cursor'			=> trim((string) $this->security->xss_clean($this->input->get("cursor"))),
		);

		$varcount_param=xss_clean($this->input->get('varcount'));
		if ($varcount_param!=='' && $varcount_param!==false){
			$params['varcount']=$varcount_param;
		}

		// Keywords only — never log the full query string / filters into sitelogs.keyword. Logged after the search,
		// with its outcome (catalog_search_log()).
		$api_sk = isset($params['study_keywords']) ? trim((string) $params['study_keywords']) : '';

		//convert country names or iso codes into country IDs
		$params['countries']=$this->get_countries_id($params['countries']);

		//collections to array — support both ?collection=a,b and ?collection[]=a&collection[]=b
		$col = $this->input->get('collection');
		if (is_array($col)) {
			$params['collections'] = array_values(array_filter(array_map('xss_clean', $col)));
		} elseif ($col === false || $col === null || $col === '') {
			$params['collections'] = array();
		} else {
			$params['collections'] = explode(',', xss_clean($col));
		}		

		//Enabled user-defined facets are passed through raw, whichever catalog tab shows them. Core
		//filters (dtype, type, country, region, collection, ...) are parsed and validated above;
		//disabled facets are ignored.
		$custom_filters_list_active=array_keys($this->Facet_model->select_all($facet_type='user', $is_enabled=1));

		foreach($custom_filters_list_active as $custom_filter){
			if ($this->input->get($custom_filter)){
				$params[$custom_filter]=xss_clean($this->input->get($custom_filter));
			}
		}
		
		$page=(int)$this->input->get('page');		
		$page= ($page >0) ? $page : 1;
		$offset=($page-1)*$limit;

		$this->load->helper('catalog');
		$this->load->library('search_engine_resolver');
		$engine = $this->search_engine_resolver->engine();
		$started = microtime(true);
		try{
			try {
				$this->load->library('catalog_search',$params);
				$engine = $this->catalog_search->engine();
				$raw = $this->catalog_search->search($limit,$offset);
			} catch (Throwable $e) {
				catalog_search_log_failure('api/catalog/search', $engine, 'study', $api_sk, $e);
				catalog_search_log(array('api-search' => $api_sk), null, $engine, $started, $e);
				throw $e;
			}
			catalog_search_log(array('api-search' => $api_sk), $raw, $engine, $started);

			$result=catalog_browse_sanitize_search_result($raw);

			if(isset($result['rows'])){
				
				$result['page']=catalog_search_result_page($result, $page);

				$iso3_codes=array();

				if ($this->input->get("inc_iso")){
					//iso3 codes
					$iso3_codes=$this->Dataset_model->get_dataset_country_codes(array_column($result['rows'],'id') );	
				}

				//include countries list
				if ($this->input->get("inc_countries")){					
					$country_names=$this->Survey_country_model->get_survey_country_names(array_column($result['rows'],'id'));
				}

				//include external resources
				$include_resources=$this->input->get("include_resources");
				$resources=array();
				if ($include_resources=='true'){
					if (isset($result['rows'][0]['idno'])){
						$resources_iterator=$this->Survey_resource_model->get_resources_by_studies(array_column($result['rows'],'idno'),array("resources.title","resources.dcformat"));
						foreach($resources_iterator as $resource){
							$resources[$resource['idno']][]=array(
								'resource_id'=>$resource['resource_id'],
								'link'=>$resource['link'],
								'ext'=>$resource['ext'],
								'title'=>$resource['title']
							);
						}						
					}
				}
				
				//convert date format
				array_walk($result['rows'], 'unix_date_to_gmt',array('created','changed'));
				
				foreach($result['rows'] as $idx=>$row)
				{
					//add study link
					$result['rows'][$idx]['url'] = site_url('catalog/'.$row['id']);
					
					//attach iso3 codes to study
					if (isset($iso3_codes[$row['id']])){
						$result['rows'][$idx]['iso3'] = implode(",",$iso3_codes[$row['id']]);
					}

					//attach country names
					if (isset($country_names[$row['id']])){
						$result['rows'][$idx]['countries'] = $country_names[$row['id']];
					}					

					//attach external resources
					if ($include_resources=='true'){
						if (isset($resources[$row['idno']])){
							$result['rows'][$idx]['resources']=$resources[$row['idno']];
						}	
					}
				}

				//unset
				if(isset($result['citations'])){
					unset($result['citations']);
				}

				$response=array(
					'status' => 'success',
					'result'=>$result,
					'params'=>$params
				);

				if (!empty($result['semantic_note'])) {
					$response['semantic_note'] = $result['semantic_note'];
				}
				if (!empty($result['semantic_fallback'])) {
					$response['semantic_fallback'] = $result['semantic_fallback'];
				}
				if (!empty($result['search_fallback'])) {
					$response['search_fallback'] = $result['search_fallback'];
				}
			}
			else{
				$response=array(
					'status' => 'success',
					'found'=>0,
					'rows'=>array()
				);
			}

			$this->set_response($response, REST_Controller::HTTP_OK);			
		}
		catch(Exception $e){
			$error_output=array(
				'status'=>'failed',
				'errors'=>$e->getMessage()
			);
			// a browse page past max_offset asked by number, or a cursor of another search (error_code)
			$this->load->helper('catalog');
			$paging = catalog_search_paging_error($e);
			if ($paging !== null) {
				$error_output = array('status' => 'failed', 'errors' => $paging['message']) + $paging;
			}
			$error_output = array_merge($error_output, $this->nada_ai_debug_for_exception($e));
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}		
	}

	/**
	 * Interactive catalog browse/search (Vue UI): same behavior as legacy HTML catalog.
	 * GET /api/catalog/search?include_facets=1  — results + sidebar facets
	 * GET /api/catalog/search?catalog_browse=1 — results only (facets cached client-side)
	 */
	private function _browse_search_get($load_facets = true)
	{
		$this->load->library('catalog_browse_service');

		$repo = $this->input->get('repo');
		$this->catalog_browse_service->set_active_repo($repo ? $repo : 'central');
		$this->catalog_browse_service->active_tab = $this->catalog_browse_service->validate_tab_type(
			(string) $this->input->get('tab_type')
		);

		try {
			$data = $this->catalog_browse_service->run_search($load_facets);
			$response = $this->catalog_browse_service->build_browse_client_response($data, $load_facets);
			$this->set_response($response, REST_Controller::HTTP_OK);
		} catch (Exception $e) {
			// a variable search paged past what it can serve (error_code): the client starts again from the first page
			$this->load->helper('catalog');
			$paging = catalog_search_paging_error($e);
			$response = $paging !== null
				? array('status' => 'failed') + $paging
				: array('status' => 'failed', 'message' => $e->getMessage());
			$response = array_merge($response, $this->nada_ai_debug_for_exception($e));
			$status = ($paging !== null || $e instanceof RuntimeException)
				? REST_Controller::HTTP_BAD_REQUEST
				: REST_Controller::HTTP_INTERNAL_SERVER_ERROR;
			$this->set_response($response, $status);
		}
	}

	/**
	 * When semantic search debugging is on for this user, attach API request/response to error payloads.
	 *
	 * @param Exception $e
	 * @return array<string, mixed>
	 */
	private function nada_ai_debug_for_exception($e)
	{
		if (!nada_ai_debug_enabled()) {
			return array();
		}

		require_once APPPATH . 'libraries/Semantic_search_api_exception.php';
		if (!($e instanceof Semantic_search_api_exception)) {
			return array();
		}

		return array('semantic_debug' => $e->debug_payload());
	}

	


	/**
	 * 
	 * Get catalog entries by collection
	 * 
	 */
	function datasets_get($repo_id=null)
	{
		try{
			if(!($repo_id)){
				throw new Exception("MISSING_PARAM: repositoryId");
			}			
			
			$repo=$this->Repository_model->get_repository_by_repositoryid($repo_id);
			
			if(!$repo){
				throw new Exception("REPOSITORY-NOT-FOUND");
			}

			$datasets=$this->Repository_model->get_all_repo_studies($repo_id, 1);

			// get_all_repo_studies() returns false when the query fails; count(false) is a fatal error on PHP 8
			if ($datasets===false){
				throw new Exception("DB_ERROR");
			}

			$response=array(
				'status'=>'success',
				'total'=>count($datasets),
				'datasets'=>$datasets
			);
			
			$this->set_response($response, REST_Controller::HTTP_OK);			
		}
		catch(Exception $e){
			$error_output=array(
				'status'=>'failed',
				'errors'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}		
	}

	
	
	/**
	*
	* Returns all country names from db
	*
	**/
	function country_codes_get()
	{
		try{
			$this->db->select("countries.countryid,name,iso");
			$query=$this->db->get("countries");
			$content=NULL;
			
			if ($query){
				$content=$query->result_array();
			}
					
			if (!$content){
				$content=array('error'=>'NO_RECORDS_FOUND');    	
			}

			$response=array(
					'status'=>'success',					
					'country_codes'=>$content
				);
				
			$this->set_response($response, REST_Controller::HTTP_OK);			
		}
		catch(Exception $e){
			$error_output=array(
				'status'=>'failed',
				'errors'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}
	}



	/**
	*
	* Returns data access codes
	*
	**/
	function data_access_codes_get()
	{
		try{			
			$content=$this->Form_model->get_all();

			$output=array();
			foreach($content as $row){
				$output[]=array(
					'id'=>$row['formid'],
					'type'=>$row['model'],
					'title'=>$row['fname']
				);
			}
					
			if (!$output){
				$output=array('error'=>'NO_RECORDS_FOUND');    	
			}

			$response=array(
					'codes'=>$output
				);
				
			$this->set_response($response, REST_Controller::HTTP_OK);			
		}
		catch(Exception $e){
			$error_output=array(
				'status'=>'failed',
				'errors'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}
	}



	/**
	*
	* Returns the most recent studies
	*
	* @country	string	filter by single country name
	* @order	bit		order by date created 0=desc;1=asc
	*
	*
	**/
	function latest_get()
	{
		$country=$this->get("country");
		$limit=(int)$this->get("limit");
		
		if ($limit<1 ){
			$limit=15;
		}
		
		try{
			if ($country){
				$this->db->where("nation",$country);
			}
			
			$this->db->select("id,idno,title,nation,created,changed");
			$this->db->where("published",1);
			$this->db->limit($limit);
			$this->db->order_by("created","desc");
			
			$query=$this->db->get("surveys");
			$content=NULL;
			
			if ($query){
				$content=$query->result_array();
			}
					
			if (!$content){
				$content=array('error'=>'NO_RECORDS_FOUND');    	
			}
			else{
				foreach($content as $key=>$value){
					$content[$key]['url']=site_url().'/catalog/'.$value['id'];
					$content[$key]['created']=date("M-d-Y",$value["created"]);
					$content[$key]['changed']=date("M-d-Y",$value["changed"]);
				}		
			}
			
			$response=array(
				'limit'=>$limit,
				'found'=>count($content),
				'result'=>$content
			);
		
			$this->set_response($response, REST_Controller::HTTP_OK);			
		}
		catch(Exception $e){
			$error_output=array(
				'status'=>'failed',
				'errors'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}
	}



	/**
	 * Parse comma- or pipe-separated positive integers for search filters
	 * (e.g. region IDs, data_class_id values)
	 *
	 * @param mixed $raw GET parameter (string, array, or false)
	 * @return int[]
	 */
	private function _parse_search_ids_param($raw)
	{
		if ($raw===false || $raw===null || $raw===''){
			return array();
		}
		if (is_array($raw)){
			$raw=implode(',',$raw);
		}
		$raw=(string)$raw;
		$parts=preg_split('/[|,\s]+/',$raw,-1,PREG_SPLIT_NO_EMPTY);
		$out=array();
		foreach ($parts as $p){
			$p=trim($p);
			if ($p!=='' && ctype_digit($p)){
				$n=(int)$p;
				if ($n>0){
					$out[]=$n;
				}
			}
		}
		return $out;
	}

	/**
	 *
	 *
	 * find country id for country names and iso codes
	 *
	 * Accepts country IDs, names, ISO2/ISO3 codes and aliases, case-insensitively.
	 * When values are supplied but none resolve, returns the resolver's no-match sentinel
	 * so the filter yields no results instead of being silently dropped.
	 *
	 * @countries - string - pipe separated
	 */
	private function get_countries_id($countries,$delimited='|')
	{
		if(empty($countries)){
			return false;
		}

		if(!is_array($countries)){
			$countries=explode($delimited,$countries);
		}

		require_once APPPATH.'libraries/Catalog_country_resolver.php';

		$output=Catalog_country_resolver::resolve($countries);

		if(empty($output)){
			return false;
		}

		return $output;
	}


	/**
	 * 
	 * list study data files
	 * 
	 */
	function data_files_get($idno=null, $fid=null)
	{
		if($fid)
		{
			return $this->data_file_single_get($idno, $fid);
		}

		try{			
			$sid=$this->get_sid_from_idno($idno);
			$this->_require_public_dataset($sid);

			$user_id=$this->get_api_user_id();        
			$survey=$this->Dataset_model->get_row($sid);

			if(!$survey){
				throw new exception("STUDY_NOT_FOUND");
			}

			$survey_datafiles=$this->Data_file_model->get_all_by_survey($sid);
			
			//format dates
			//array_walk($project, 'unix_date_to_gmt_row',array('created','changed','submitted_date','administer_date'));

			$response=array(
				'datafiles'=>$survey_datafiles
			);

			$this->set_response($response, REST_Controller::HTTP_OK);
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
	 * Return a single data file by file ID
	 * 
	 */
	function data_file_single_get($idno=null, $fid=null)
	{

		try{			
			$sid=$this->get_sid_from_idno($idno);
			$this->_require_public_dataset($sid);

			$user_id=$this->get_api_user_id();        
			$survey=$this->Dataset_model->get_row($sid);

			if(!$survey){
				throw new exception("STUDY_NOT_FOUND");
			}

			$file=$this->Data_file_model->get_file_by_id($sid,$fid);

			if(!$file){
				throw new exception("ID-NOT-FOUND");
			}
			
			$response=array(
				'datafile'=>$file
			);

			$this->set_response($response, REST_Controller::HTTP_OK);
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
	 * List variables by data file
	 * 
	 */
	function data_file_variables_get($idno=null,$file_id=null)
	{
		try{
			$sid=$this->get_sid_from_idno($idno);
			$this->_require_public_dataset($sid);
			$user_id=$this->get_api_user_id();        
			$survey=$this->Dataset_model->get_row($sid);

			if(!$survey){
				throw new exception("STUDY_NOT_FOUND");
			}

			if($file_id==null){
				throw new exception("FILE-ID-REQUIRED");
			}

			$survey_variables=$this->Variable_model->list_by_dataset($sid,$file_id,$metadata_detailed=$this->input->get("metadata_detailed")=='true');
			
			$response=array(
				'total'=> count($survey_variables),
				'variables'=>$survey_variables
			);

			$this->set_response($response, REST_Controller::HTTP_OK);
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
	 * List or search variables.
	 *
	 * idno and var_id may be supplied as URL segments or querystring params:
	 *   /api/catalog/{idno}/variables/{var_id}
	 *   /api/catalog/variables?idno=xyz&var_id=v1
	 *
	 * Behaviour:
	 *   idno + var_id  → single variable
	 *   idno + ?sk=    → per-study keyword search (v_quick_search)
	 *   idno           → paginated variable list (?page=, ?ps= default 100, max 1000)
	 *   (no idno)      → catalog-wide variable search (vsearch)
	 *
	 */
	function variables_get($idno=null,$var_id=null)
	{
		// Accept idno and var_id from querystring when not in URL
		if (empty($idno)) {
			$idno = xss_clean($this->input->get('idno')) ?: null;
		}
		if (empty($var_id)) {
			$var_id = xss_clean($this->input->get('var_id')) ?: null;
		}

		// Single variable
		if ($var_id) {
			return $this->variable_get($idno, $var_id);
		}

		// Catalog-wide variable search
		if (empty($idno)) {
			return $this->_vsearch_get();
		}

		// Per-study: list or keyword search
		try{
			$sid    = $this->get_sid_from_idno($idno);
			$this->_require_public_dataset($sid);
			$survey = $this->Dataset_model->get_row($sid);

			if(!$survey){
				throw new Exception("STUDY_NOT_FOUND");
			}

			$sk = trim(xss_clean($this->input->get('sk')));

			if ($sk !== '') {
				$limit  = $this->get_page_size();
				$page   = max(1, (int)$this->input->get('page'));
				$offset = ($page - 1) * $limit;

				list($vsb, $vso) = $this->_normalize_catalog_sort_for_listing(
					$sk,
					xss_clean($this->input->get('sort_by')),
					xss_clean($this->input->get('sort_order'))
				);

				$params = array(
					'study_keywords'    => $sk,
					'variable_keywords' => $sk,
					'sort_by'           => $vsb,
					'sort_order'        => $vso,
					'cursor'            => trim((string) xss_clean($this->input->get('cursor'))),
				);
				$this->load->library('catalog_search', $params);
				$variables = $this->catalog_search->v_quick_search($sid, $limit, $offset);

				$this->load->helper('catalog');
				$response = array(
					'found'                => $variables['found']  ?? 0,
					'found_is_lower_bound' => $variables['found_is_lower_bound'] ?? false,
					'total'                => $variables['total']  ?? 0,
					'limit'                => $variables['limit']  ?? $limit,
					'offset'               => $variables['offset'] ?? $offset,
					'page'                 => catalog_search_result_page($variables, $page),
					'max_offset'           => $variables['max_offset'] ?? null,
					'next_cursor'          => $variables['next_cursor'] ?? null,
					'prev_cursor'          => $variables['prev_cursor'] ?? null,
					'variables'            => $variables['rows']   ?? array(),
				);
			} else {
				$limit  = $this->get_variables_list_page_size();
				$page   = max(1, (int) $this->input->get('page'));
				$offset = ($page - 1) * $limit;
				$total  = $this->Variable_model->get_variables_count($sid);
				$variables = $this->Variable_model->list_by_dataset($sid, null, false, $limit, $offset);

				$response = array(
					'found'     => $total,
					'total'     => $total,
					'limit'     => $limit,
					'offset'    => $offset,
					'page'      => $page,
					'variables' => $variables,
				);
			}

			$this->set_response($response, REST_Controller::HTTP_OK);
		}
		catch(Exception $e){
			$this->load->helper('catalog');
			$paging = catalog_search_paging_error($e);
			$this->set_response(
				$paging !== null
					? array('status' => 'failed') + $paging
					: array('status' => 'failed', 'message' => $e->getMessage()),
				REST_Controller::HTTP_BAD_REQUEST
			);
		}
	}


	/**
	 *
	 * Catalog-wide variable search — called by variables_get() when no idno is provided.
	 *
	 * Query parameters:
	 *   sk          keyword(s)
	 *   country     pipe-separated country names / ISO codes
	 *   from, to    year range
	 *   dtype       data access type (model name)
	 *   type        dataset type
	 *   sort_by, sort_order
	 *   page, ps    pagination by page number, for the first max_offset results
	 *   cursor      a next_cursor/prev_cursor of an earlier page of the same search, in place of page: pages past
	 *               max_offset (see the result's next_cursor, prev_cursor, max_offset, found_is_lower_bound)
	 *
	 * A page number past max_offset answers 400 page_out_of_range; a cursor of another search answers 400
	 * cursor_invalid (error_code in the body).
	 */
	private function _vsearch_get()
	{
		$limit  = $this->get_page_size();
		$page   = max(1, (int)$this->input->get('page'));
		$offset = ($page - 1) * $limit;

		$sk      = trim(xss_clean($this->input->get('sk')));
		$country = xss_clean($this->input->get('country'));
		$from    = xss_clean($this->input->get('from'));
		$to      = xss_clean($this->input->get('to'));
		$dtype   = xss_clean($this->input->get('dtype'));
		$type    = $this->Search_helper_model->filter_catalog_type_param(xss_clean($this->input->get('type')));

		list($vsb, $vso) = $this->_normalize_catalog_sort_for_listing(
			$sk,
			xss_clean($this->input->get('sort_by')),
			xss_clean($this->input->get('sort_order'))
		);

		$params = array(
			'study_keywords'    => $sk,
			'variable_keywords' => $sk,
			'countries'         => $this->get_countries_id($country),
			'from'              => $from,
			'to'                => $to,
			'dtype'             => $this->Form_model->map_name_to_id($dtype),
			'type'              => $type,
			'sort_by'           => $vsb,
			'sort_order'        => $vso,
			'cursor'            => trim((string) xss_clean($this->input->get('cursor'))),
		);

		// served by the engine the resolver names for variables, as the catalog's variable view
		// (Catalog_browse_service)
		$this->load->library('search_engine_resolver');
		if ($this->search_engine_resolver->provider_for(Search_engine_resolver::VARIABLES) === Search_engine_resolver::DATABASE) {
			$params['search_engine'] = 'database';
		}

		try{
			$this->load->helper('catalog');
			$this->load->library('catalog_search', $params);
			$result         = $this->catalog_search->vsearch($limit, $offset);
			$result['page'] = catalog_search_result_page($result, $page);

			// Nest study context fields — keep sid at row level, move title/idno/nation under study{}
			if (!empty($result['rows'])) {
				foreach ($result['rows'] as &$row) {
					$row['study'] = array(
						'id'     => $row['sid'],
						'idno'   => $row['idno'],
						'title'  => $row['title'],
						'nation' => $row['nation'],
					);
					unset($row['idno'], $row['title'], $row['nation']);
				}
				unset($row);
			}

			$response = array(
				'result' => $result,
				'params' => array(
					'sk'      => $sk,
					'country' => $country,
					'from'    => $from,
					'to'      => $to,
					'dtype'   => $dtype,
					'type'    => $type,
				),
			);

			$this->set_response($response, REST_Controller::HTTP_OK);
		}
		catch(Exception $e){
			$paging = catalog_search_paging_error($e);
			$this->set_response(
				$paging !== null
					? array('status' => 'failed', 'errors' => $paging['message']) + $paging
					: array('status' => 'failed', 'errors' => $e->getMessage()),
				REST_Controller::HTTP_BAD_REQUEST
			);
		}
	}

	/**
	 * 
	 *  Return a single variable with full metadata
	 * 
	 */
	function variable_get($idno=null,$var_id=null)
	{
		try{						
			if(!$var_id){
				throw new Exception("MISSING_PARAM::VAR_ID");
			}

			$sid=$this->get_sid_from_idno($idno);
			$this->_require_public_dataset($sid);
			$user_id=$this->get_api_user_id();        
			$variable=$this->Variable_model->get_var_by_vid($sid,$var_id);

			if(!$variable){
				throw new Exception("VARIABLE-NOT-FOUND");
			}
			
			//format dates
			//array_walk($project, 'unix_date_to_gmt_row',array('created','changed','submitted_date','administer_date'));

			$response=array(
				'variable'=>$variable
			);

			$this->set_response($response, REST_Controller::HTTP_OK);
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
	 * 
	 * Get all Collections
	 * 
	 * 
	 */
	function collections_get($repo_id=null)
	{	
		if($repo_id){
			return $this->single_collection_get($repo_id);
		}

		try{			
			$repos=$this->Repository_model->select_all($published=1);

			$output=array();
			$fields=array(
				'id'=>'id',
				'repositoryid'=>'repositoryid',
				'title'=>'title',
				'thumbnail'=>'thumbnail',
				'short_text'=>'short_text',
				'long_text'=>'long_text',
			);

			foreach($repos as $row){
				$tmp=array();
				foreach($fields as $idx=>$name){
					$tmp[$name]=$row[$idx];
				}

				$output[]=$tmp;
			}

			$response=array(
				'status'=>'success',
				'total'=>count($repos),
				'collections'=>$output
			);

			$this->set_response($response, REST_Controller::HTTP_OK);
		}
		catch(Exception $e){
			$this->set_response($e->getMessage(), REST_Controller::HTTP_BAD_REQUEST);
		}
	}


	

	/**
	 * 
	 * Get a single collection
	 * 
	 */
	function single_collection_get($repo_id=null)
	{
		try{
			if(!($repo_id)){
				throw new Exception("MISSING_PARAM: repositoryId");
			}			
			
			$repo=$this->Repository_model->get_repository_by_repositoryid($repo_id);
			
			if(!$repo){
				throw new Exception("REPOSITORY-NOT-FOUND");
			}

			$repo=array(
				'id'=>$repo['id'],
				'repositoryid'=>$repo['repositoryid'],
				'title'=>$repo['title'],
				'short_text'=>$repo['short_text'],
				'long_text'=>$repo['long_text'],
				'thumbnail'=>$repo['thumbnail']
			);
			
			$this->set_response($repo, REST_Controller::HTTP_OK);			
		}
		catch(Exception $e){
			$error_output=array(
				'status'=>'failed',
				'errors'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}		
	}






	/**
	 * 
	 * Get DDI
	 * 
	 */
	function ddi_get($idno=null)
	{
		try{			
			$sid=$this->get_sid_from_idno($idno);
			$this->_require_public_dataset($sid);
			$dataset=$this->Dataset_model->get_row($sid);

			if (!$dataset){
				throw new Exception("IDNO_NOT_FOUND");
			}

			if($dataset['type']!='survey'){
				throw new Exception("DDI is only available for Survey/MICRODATA types");
			}
            $this->Dataset_model->download_metadata_ddi($sid);
			die();
        }		
		catch(Exception $e){
			$error_output=array(
				'status'=>'failed',
				'errors'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}		
	}



	/**
	 * 
	 * Get JSON or JSON Lines
	 * 
	 * Query parameters:
	 *   format - 'json' (default) or 'jsonl' for JSON Lines format
	 *   pretty - 'true' to pretty print JSON (only for JSON format)
	 *   download - 'true' to download the file instead of streaming
	 *   dsd_export - for timeseries only: 'reference' (default) or 'inline' — full DSD + components + codelists
	 *   include_resources - 'true' to embed external resources as `external_resources` (same row shape as resources_get + url)
	 * 
	 */
	function json_get($idno=null)
	{
		try{			
			$sid=$this->get_sid_from_idno($idno);
			$this->_require_public_dataset($sid);
			
			if (!$sid){
				throw new Exception("IDNO_NOT_FOUND");
			}

			$this->load->library('JSON_Writer');
			
			$format = strtolower($this->input->get('format'));
			if (!in_array($format, array('json', 'jsonl'))) {
				$format = 'json';
			}

			$pretty = $this->input->get('pretty') === 'true' || $this->input->get('pretty') === '1';
			$download = $this->input->get('download') === 'true' || $this->input->get('download') === '1';
			$include_resources = $this->input->get('include_resources') === 'true' || $this->input->get('include_resources') === '1';
			$dsd_export = strtolower(trim((string) $this->input->get('dsd_export'))) === JSON_Writer::DSD_EXPORT_INLINE
				? JSON_Writer::DSD_EXPORT_INLINE
				: JSON_Writer::DSD_EXPORT_REFERENCE;

			if ($download) {
				$this->json_writer->download($sid, $format, $pretty, false, $dsd_export, $include_resources);
			} else {
				$this->json_writer->stream($sid, $format, $pretty, $dsd_export, $include_resources);
			}
        }		
		catch(Exception $e){
			$error_output=array(
				'status'=>'failed',
				'errors'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}		
	}

	/**
	 * 
	 * Download RDF for external resources
	 * 
	 */
	function rdf_get($idno=null)
	{
		try{			
			$sid=$this->get_sid_from_idno($idno);
			$this->_require_public_dataset($sid);
			$this->load->model('Catalog_model');

			header("Content-Type: application/xml");
			header('Content-Encoding: UTF-8');
			header( "Content-Disposition: attachment;filename=study-$idno.rdf");

			echo $this->Catalog_model->get_survey_rdf($sid, true);
			die();
        }		
		catch(Exception $e){
			$error_output=array(
				'status'=>'failed',
				'errors'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}		
	}


	/**
	 * 
	 * Get study external resources
	 * 
	 */
	function resources_get($idno=null)
	{
		try{
			$sid=$this->get_sid_from_idno($idno);
			$this->_require_public_dataset($sid);
			$this->load->model("Survey_resource_model");
			$resources=$this->Survey_resource_model->get_survey_resources($sid);
			$access=$this->Form_model->get_form_by_survey($sid);
			if (isset($access['model']) && $access['model']==='licensed'){
				$kept=array();
				foreach($resources as $resource){
					$type=isset($resource['resource_type']) ? $resource['resource_type'] : null;
					$dctype=isset($resource['dctype']) ? $resource['dctype'] : '';
					if ($this->Survey_resource_model->is_microdata_resource_type($type) || $this->Survey_resource_model->is_microdata_resource($dctype)){
						continue;
					}
					$kept[]=$resource;
				}
				$resources=$kept;
			}
			array_walk($resources, 'unix_date_to_gmt',array('created','changed'));
			
			foreach($resources as $idx=>$resource){				
				if($this->form_validation->valid_url($resource['filename'])){
					$resources[$idx]['url']=$resource['filename'];
				}else{
					$resources[$idx]['url']=site_url("catalog/{$resource['survey_id']}/download/{$resource['resource_id']}/".rawurlencode($resource['filename']) );
				}				
			}
			
			$response=array(
				'status'=>'success',
				'total'=>count($resources),
				'resources'=>$resources
			);
			
			$this->set_response($response, REST_Controller::HTTP_OK);			
		}
		catch(Exception $e){
			$error_output=array(
				'status'=>'failed',
				'errors'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}		
	}


	/**
	 * Stream a local PDF resource inline for in-app viewing (e.g. PDF.js).
	 *
	 * GET /api/catalog/{idno}/resources/{resource_id}/pdf-stream
	 *
	 * Rejects external URL resources. Same access rules as file download.
	 */
	function pdf_stream_get($idno = null, $resource_id = null)
	{
		try {
			if (! $resource_id) {
				throw new Exception('RESOURCE_ID_NOT_PROVIDED');
			}

			$sid = $this->get_sid_from_idno($idno);
			$this->_require_public_dataset($sid);
			$this->load->model('Survey_resource_model');
			$this->load->library('Downloads_service');

			$user = $this->api_user();
			$resource = $this->downloads_service->get_resource_info($sid, $resource_id);

			if (! $resource) {
				throw new Exception('RESOURCE_NOT_FOUND');
			}

			if (in_array($resource['data_access_type'], array('public', 'licensed')) && ! $user) {
				throw new Exception('LOGIN_REQUIRED');
			}

			$allow_download = $this->Survey_resource_model->user_has_download_access($user ? $user->id : false, $sid, $resource);

			if ($allow_download === false) {
				throw new Exception("You don't have permissions to access the file.");
			}

			$this->Survey_resource_model->stream_pdf_inline($user, $sid, $resource_id);
			die();
		}
		catch (Exception $e) {
			$error_output = array(
				'status'  => 'failed',
				'errors'  => $e->getMessage(),
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}
	}


	/**
	 * 
	 * Get thumbnail
	 * 
	 */
	function thumbnail_get($idno=null)
	{
		try{			
			$sid=$this->get_sid_from_idno($idno);
			$this->_require_public_dataset($sid);
			$thumbnail=$this->Dataset_model->get_thumbnail($sid);

			if (!$thumbnail){
				throw new Exception("THUMBNAIL_NOT_FOUND");
			}

			//thumbnail path
			$thumbnail_path=base_url().'files/thumbnails/'.$thumbnail;

			$response=array(
				'status'=>'success',
				'thumbnail'=>$thumbnail_path
			);

			$this->set_response($response, REST_Controller::HTTP_OK);
        }		
		catch(Exception $e){
			$error_output=array(
				'status'=>'failed',
				'errors'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}		
	}



	/**
	 * 
	 * Get search filters
	 * 
	 * @filter_name - string - filter name
	 *  - countries
	 *  - years
	 *  - topics
	 * 
	 */
	function filters_get($filter_name=null)
	{
		try{
			$this->load->model('Facet_model');
			$this->load->model('Search_helper_model');
			
			// disabled facets are not filters
			$filters=$this->Facet_model->select_all(null, 1);
			$filters_list=array_keys($filters);
			$result=[];

			if ($filter_name){
				if (!in_array($filter_name,$filters_list)){
					throw new Exception("FILTER_NOT_FOUND");
				}
				
				foreach($filters as $fc){
					// facets are listed and looked up by name (the title is the display text)
					if ($fc['name']==$filter_name && $fc['facet_type']=='user'){
						$result=array(
							'type'=>$fc['facet_type'],
							'title'=>$fc['title'],
							'values'=>$this->Facet_model->get_facet_values(
								$fc['id'],
								$published=1,
								$sort_='value',
								$sort_order_='ASC'
							)
						);
					}
				}

				//country
				if ($filter_name=='country'){
					$result=$this->Search_helper_model->get_active_countries();
				}

				//years
				if ($filter_name=='year'){
					$result=$this->Search_helper_model->get_min_max_years();
				}
				
				//collection
				if ($filter_name=='collection'){
					$result=$this->Search_helper_model->get_active_repositories();
				}

				//dtype
				if ($filter_name=='dtype'){
					$result=$this->Search_helper_model->get_active_data_types();
				}

				//region
				if ($filter_name=='region'){
					$result=$this->Search_helper_model->get_active_regions();
				}

			}
			else{
				$result=[
					'message'=>'Please provide a filter name',
					'filters'=>$filters_list
				];
			}
			
			$response=array(
				'status'=>'success',
				'values'=>$result
			);

			$this->set_response($response, REST_Controller::HTTP_OK);
        }		
		catch(Exception $e){
			$error_output=array(
				'status'=>'failed',
				'errors'=>$e->getMessage()
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}		
	}

	/**
	 * Public catalog headline stats (published content only, cached 10 minutes).
	 *
	 * GET /api/catalog/stats
	 */
	function stats_get()
	{
		try {
			$this->load->model('Stats_model');
			$stats = $this->Stats_model->get_public_catalog_stats_cached();

			$response = array(
				'status' => 'success',
				'values' => array(
					'studies'             => (int)$stats['studies'],
					'variables'           => (int)$stats['variables'],
					'citations'           => (int)$stats['citations'],
					'countries_with_data' => (int)$stats['countries_with_data'],
					'year_range'          => array(
						'min' => (int)$stats['min_year'],
						'max' => (int)$stats['max_year'],
					),
				),
			);

			$this->set_response($response, REST_Controller::HTTP_OK);
		}
		catch (Exception $e) {
			$error_output = array(
				'status' => 'failed',
				'errors' => $e->getMessage(),
			);
			$this->set_response($error_output, REST_Controller::HTTP_BAD_REQUEST);
		}
	}
}
