<?php
class Catalog extends MY_Controller {

	/** @var bool the requested page or cursor could not be served (see _search()): answered 410, without a search */
	private $paging_not_found = false;

		//active repository object
		var $active_repo=NULL;

		var $active_repo_id=NULL;

		//active tab - default ALL
		var $active_tab=NULL;

		//facets data + count
		var $facets= array();

		//enable filters
		var $enabled_filters=array();

		//list of all filters
		var $filters_list=array();

    public function __construct()
	{
		parent::__construct($skip_auth=TRUE);

		$this->template->set_template('default');
		$this->load->helper('pagination_helper');
		$this->load->model('Search_helper_model');
		$this->load->model('Catalog_model');
		$this->load->model('Vocabulary_model');
		$this->load->model('Repository_model');
		$this->load->model('Form_model');
		$this->load->model('Data_classification_model');
		$this->load->model('Facet_model');

		//load facets configurations
		$this->load->config("facets");
		//$this->enabled_filters=$this->config->item('facets_by_type');

		if ($this->input->get("debug") && $this->input->get("debug")=='m1'){
			$this->output->enable_profiler(TRUE);
		}
		
		//$this->output->enable_profiler(TRUE);
		$this->filters_list=array_keys($this->Facet_model->select_all());

		//language files
		$this->lang->load('general');
		$this->lang->load('catalog_search');
		$this->load->helper('catalog');

		//configuration settings
		//$this->topic_search=true;//($this->config->item("topic_search")===FALSE) ? 'no' : $this->config->item("topic_search");
		$this->regional_search=($this->config->item("regional_search")===FALSE) ? 'no' : $this->config->item("regional_search");
		$this->collection_search=($this->config->item("collection_search")===FALSE) ? 'no' : $this->config->item("collection_search");
		$this->da_search=($this->config->item("da_search")===FALSE) ? 'no' : $this->config->item("da_search");
		$this->data_types_nav_bar=$this->config->item("data_types_nav_bar");
		$this->search_box_orientation=$this->config->item("search_box_orientation")== FALSE ? 'default' : $this->config->item("search_box_orientation");
	}


	/**
	 * 
	 * 
	 * Get data type for the active tab/page
	 * 
	 */
	private function get_active_data_type()
	{
		if($this->active_tab==''){
			return 'all';
		}else
		{
			return $this->active_tab;
		}
	}

	
	private function validate_tab_type($tab_type)
	{
		return $this->Search_helper_model->validate_catalog_tab_type($tab_type, $this->active_repo_id);
	}


	/**
	 * 
	 * Load data for all facets
	 * 
	 */
	private function load_facets_data($active_tab=null)
	{

		$facets=(array)$this->enabled_filters;
		$filters=$this->filters_list;


		//get years
		//if ($this->is_facet_enabled($this->active_tab,'year')){
			$years_range=$this->Search_helper_model->get_min_max_years();//get_years_range();
			$this->facets['years']=$years_range;
		//}

		$repo_id='';

		if(isset($this->active_repo['repositoryid'])){
			$repo_id=$this->active_repo['repositoryid'];
		}

		//core facets
		$this->facets['repositories']=$this->Search_helper_model->get_active_repositories(
			$this->active_tab,
			$this->input->get("collection")
		);

		$this->facets['regions']=array();
		if ($this->is_facet_enabled($this->active_tab,'region')){
			$this->facets['regions']=$this->Search_helper_model->get_active_regions(
				$repo_id,
				$this->active_tab,
				$this->input->get("region")
			);
		}
		
		// Study/survey-level facets for both study and variable search (catalog metadata, not keyword-scoped).
		$this->facets['da_types'] = $this->Search_helper_model->get_active_data_types(
			$repo_id,
			$this->active_tab,
			$this->input->get("dtype")
		);

		$this->facets['data_class']=$this->Search_helper_model->get_active_data_classifications($repo_id);

		$this->facets['countries'] = $this->Search_helper_model->get_active_countries(
			$repo_id,
			$this->active_tab,
			$this->input->get("country")
		);

		$this->facets['tags']=$this->Search_helper_model->get_active_tags(
			$repo_id,
			$this->active_tab,
			$this->input->get("tag")
		);

		$this->facets['types'] = $this->Search_helper_model->get_dataset_types($repo_id);
		
		//load user defined facets from db
		$facets_list=$this->Facet_model->select_all();

		foreach($facets_list as $fc){
			if($fc['facet_type']=='user' 
					//&& $this->is_facet_enabled($this->active_tab,$fc['name'])
					){												
				$this->facets[$fc['name']]=array(
					'type'=>$fc['facet_type'],
					'title'=>$fc['title'],
					'values'=>$this->Facet_model->get_facet_values($fc['id'],
						$published=1,
						$sort_='value',
						$sort_order_='ASC',
						$this->active_tab,						
						$this->input->get($fc['name'])
					)
				);
			}
		}

	}


	/**
	 * 
	 * Render HTML for all enabled facets with user defined order
	 * 
	 */
	private function load_facets_html()
	{
		// custom labels of the system facets (admin > facets); others keep the translated label
		$core_titles = $this->Facet_model->custom_core_titles();

		// Variable search: only years, collections, countries, license (dtype), dataset type
		if ($this->input->get('view') === 'v') {
			$v = array(
				'year' => $this->load->view('search/filter_years',
					array('years' => $this->facets['years'], 'is_enabled' => true), true),
				'country' => $this->load->view('search/facet',
					array('items' => $this->facets['countries'], 'filter_id' => 'country', 'is_enabled' => true), true),
				'da_type' => $this->load->view('search/facet',
					array('items' => $this->facets['da_types'], 'filter_id' => 'dtype', 'is_enabled' => true), true),
				'data_type' => $this->load->view('search/facet',
					array('items' => $this->facets['types'], 'filter_id' => 'type', 'is_enabled' => true), true),
			);
			if (! isset($this->active_repo_id)) {
				$v = array(
					'year' => $v['year'],
					'repositories' => $this->load->view('search/facet',
						array(
							'items' => $this->facets['repositories'],
							'filter_id' => 'collection',
							'is_enabled' => true,
						), true),
					'country' => $v['country'],
					'da_type' => $v['da_type'],
					'data_type' => $v['data_type'],
				);
			}
			return $v;
		}

		//enabled filters with user defined order
		$filters=(array)$this->enabled_filters;

		//add filters that are not in the list
		foreach($this->filters_list as $filter_key){
			if(!in_array($filter_key,$filters)){
				$filters[]=$filter_key;
			}
		}

		//flip to keep the keys for sorting facets
		$filters=array_flip($filters);
		foreach($filters as $key=>$val){
			$filters[$key]=null;
		}		

		//tags
		$filters['tag']=$this->load->view('search/facet', 
			array(
				'items'=>$this->facets['tags'], 
				'filter_id'=>'tag',
				'title'=>isset($core_titles['tag']) ? $core_titles['tag'] : null,
				'is_enabled'=>$this->is_facet_enabled($this->active_tab,'tag')
			),true);
			
		$filters['year']=$this->load->view('search/filter_years',
			array(
				'years'=>$this->facets['years'],
				'is_enabled'=>$this->is_facet_enabled($this->active_tab,'year'),
				'title'=>isset($core_titles['year']) ? $core_titles['year'] : null
			),true);
		
		if(!isset($this->active_repo_id)){
			$filters['repositories']=$this->load->view('search/facet', 
			array(
				'items'=>$this->facets['repositories'], 
				'filter_id'=>'collection',
				'title'=>isset($core_titles['collection']) ? $core_titles['collection'] : null,
				'is_enabled'=>$this->is_facet_enabled($this->active_tab,'collection')
			),true);
		}

		//regions
		$filters['region']=$this->load->view('search/facet', 
			array(
				'items'=>$this->facets['regions'], 
				'filter_id'=>'region',
				'title'=>isset($core_titles['region']) ? $core_titles['region'] : null,
				'is_enabled'=>$this->is_facet_enabled($this->active_tab,'region')
			),true);

		//data classifications
		$filters['data_class']=$this->load->view('search/facet', 
			array(
				'items'=>$this->facets['data_class'], 
				'filter_id'=>'data_class',
				'title'=>isset($core_titles['data_class']) ? $core_titles['data_class'] : null,
				'is_enabled'=>$this->is_facet_enabled($this->active_tab,'data_class')
			),true);


		//data types
		
		$filters['da_type']=$this->load->view('search/facet', 
			array(
				'items'=>$this->facets['da_types'], 
				'filter_id'=>'dtype',
				'title'=>isset($core_titles['dtype']) ? $core_titles['dtype'] : null,
				'is_enabled'=>$this->is_facet_enabled($this->active_tab,'dtype')
			),true);	
		
		//countries
		
		$filters['country']=$this->load->view('search/facet', 
			array(
				'items'=>$this->facets['countries'], 
				'filter_id'=>'country',
				'title'=>isset($core_titles['country']) ? $core_titles['country'] : null,
				'is_enabled'=>$this->is_facet_enabled($this->active_tab,'country')
			),true);
		
		//types filter
		if(!$this->active_tab){
			if ($this->is_facet_enabled($this->active_tab,'type')){
				$filters['data_type']=$this->load->view('search/facet', 
				array(
					'items'=>$this->facets['types'], 
					'filter_id'=>'type',
					'title'=>isset($core_titles['type']) ? $core_titles['type'] : null
				),true);
			}
		}

		//user defined facets
		foreach($this->facets as $facet_key=>$facet){
			if(isset($facet['type']) && $facet['type'] === 'user'){
				$filters[$facet_key]=$this->load->view('search/facet', 
				array(
					'items'=>$facet['values'],
					'filter_id'=>$facet_key,
					'title'=>$facet['title'],
					'is_enabled'=>$this->is_facet_enabled($this->active_tab,$facet_key)
				),true);
			}
		}
		return $filters;
	}


	private function is_facet_enabled($type,$facet)
	{
		if ($type==''){
			$type='all';
		}
		if ( in_array($facet,$this->enabled_filters)){
			return true;
		}
		return false;
	}

	private function get_facets_by_type($type)
	{
		if ($type==''){
			$type='all';
		}

		if (isset($this->enabled_filters[$type])){
			return $this->enabled_filters[$type];
		}
		return false;
	}

	
	/**
	 * 
	 * Load filters/facets, search interface and UI
	 * 
	 * calls the /search to load the search results
	 * 
	 */
	function index()
    {
		if ($this->_vue_public_search_ui_active()) {
			$this->load->library('catalog_public_search_vue');
			$this->catalog_public_search_vue->render($this, $this->active_repo_id, $this->active_repo);
			return;
		}

		$this->active_tab = $this->validate_tab_type((string)$this->input->get("tab_type"));
		$dataset_view=$this->get_type_pageview($this->active_tab);
		
		$output= $this->_search();
		if ($this->paging_not_found) {
			$this->_paging_gone_page();
			return;
		}
		$output['tab_type']=$this->active_tab;
		$output['facets']=$this->facets;
		$this->_search_robots_meta();
		
		//enable/disable types navbar tabs
		$output['data_types_nav_bar']=$this->data_types_nav_bar;
		$output['search_box_orientation']=$this->search_box_orientation;

		if ($output['search_type']=='variable'){
			$output['search_output']=$this->load->view('search/variables', $output,true);
		}
		else{
			$view_data = $output;
			$view_data['surveys'] = $output['surveys'];
			$output['search_output']=$this->load->view($dataset_view, $view_data,true);
		}
		

		$filters_html=$this->load_facets_html();

		$output['filters']=$filters_html;

		//tabs
		$tabs=array();
		$tabs['types']=$this->facets['types'];

		//variable view is enabled
		if(isset($output['variables'])){
			$tabs['search_counts_by_type']=array();
			$tabs['active_tab']="survey";
		}else{
			//get search counts by type
			if (isset($output['surveys']['search_counts_by_type']) && !empty($output['surveys']['search_counts_by_type'])) {
				$tabs['search_counts_by_type'] = $output['surveys']['search_counts_by_type'];
			} else {
				//fallback - get survey counts
				$tabs['search_counts_by_type'] = array('survey' => isset($output['surveys']['found']) ? $output['surveys']['found'] : 0);
			}
			$tabs['active_tab'] = $this->validate_tab_type(xss_clean((string)$this->input->get("tab_type")));
		}

		$output['tabs']=$tabs;		

		$this->template->add_js('javascript/jquery.history.min.js');		

		$content=$this->load->view('search/layout',$output,true);
		$this->template->write('title', t('data_catalog'),true);
		$this->template->write('content', $content,true);
		$this->template->render();
	}
	

	/**
	 * 
	 * 
	 * Return search results without facts or filters
	 * 
	 */
	function search()
	{
		if ($this->_vue_public_search_ui_active()) {
			show_404();
			return;
		}

		$this->active_tab = $this->validate_tab_type($this->input->get("tab_type"));
		$dataset_view=$this->get_type_pageview($this->active_tab);
		//$this->load_facets_data();

		$output= $this->_search();
		if ($this->paging_not_found) {
			// only an old link or a crawler gets here (the page script never asks a page past the limit): no search
			$this->output->set_status_header(410);
			echo $this->load->view('search/paging_gone', array('catalog_url' => $this->_catalog_url()), true);
			return;
		}

		$output['facets']=$this->facets;
		$output['tab_type']=$this->active_tab;

		if ($output['search_type']=='variable'){
			return $this->load->view('search/variables', $output);
		}
		else{
			return $this->load->view($dataset_view, $output);
		}
	}

	/**
	 * A catalog URL that pages past what the search serves (a page number past max_offset, or a cursor of another
	 * search): only old links, crawlers and scrapers ask these. HTTP 410, so crawlers drop the URL, and a small page
	 * with a link to the catalog: no search runs, so the answer costs next to nothing.
	 *
	 * Public for Catalog_public_search_vue; CodeIgniter does not route a method that starts with "_".
	 *
	 * @param string $template the template to render with (public_vue for the Vue catalog)
	 */
	public function _paging_gone_page($template = 'default')
	{
		$this->output->set_status_header(410);
		$this->template->set_template($template);
		$this->template->add_meta('robots', 'noindex,nofollow');
		$this->template->write('title', t('catalog_page_gone_title'), true);
		$this->template->write('content', $this->load->view('search/paging_gone', array('catalog_url' => $this->_catalog_url()), true), true);
		$this->template->render();
	}

	/** The catalog's first page: of the active collection, if any. */
	private function _catalog_url()
	{
		return site_url($this->active_repo_id ? 'catalog/' . $this->active_repo_id : 'catalog');
	}

	/**
	 * A search page other than the catalog's own landing page (a page number, a cursor, a keyword, a filter, a sort,
	 * a page size): noindex, so search engines keep the studies and not millions of search-page variants. "follow"
	 * keeps the studies on the page reachable. Public for Catalog_public_search_vue (not routed: it starts with "_").
	 */
	public function _search_robots_meta()
	{
		if (array_diff(array_keys((array) $this->input->get()), array('tab_type')) !== array()) {
			$this->template->add_meta('robots', 'noindex,follow');
		}
	}


	function _search()
	{
		$this->load->library('catalog_browse_service');

		$repo = $this->active_repo_id ? $this->active_repo_id : 'central';
		$this->catalog_browse_service->set_active_repo($repo);
		$this->catalog_browse_service->active_tab = $this->validate_tab_type(
			xss_clean((string) $this->input->get('tab_type'))
		);

		try {
			$data = $this->catalog_browse_service->run_search(true);
		} catch (Exception $e) {
			// a search thrown mid-build leaves its joins in the shared query builder: drop them before the error
			// page runs its own queries (the menus)
			$this->db->reset_query();
			// a page number past what the search pages by number, or a cursor of another search (an old link, a
			// crawler): the caller answers 410 without searching again (see _paging_gone_page())
			if (catalog_search_paging_error($e) === null) {
				if ($e instanceof RuntimeException) {
					show_error($e->getMessage());
					return array();
				}
				throw $e;
			}
			$this->paging_not_found = true;
			return array();
		}

		$this->facets = $this->catalog_browse_service->facets;
		$this->enabled_filters = $this->catalog_browse_service->enabled_filters;

		return $data;
	}


	/**
	 * 
	 * 
	 * Variable search for a single Survey
	 * 
	 */
	function vsearch($sid=NULL)
	{
		if ($sid==NULL || !is_numeric($sid)){
			die(t('error_invalid_parameters'));			
		}

		$params=array(
			'study_keywords'=>$this->input->get_post('sk'),
			'variable_keywords'=>$this->input->get_post('sk'),
			'variable_fields'=>$this->input->get_post('vf'),
			'countries'=>$this->input->get_post('country'),			
			'from'=>$this->input->get_post('from'),
			'to'=>$this->input->get_post('to'),
			'sort_by'=>$this->input->get_post('sort_by'),
			'sort_order'=>$this->input->get_post('sort_order'),
			'repo'=>$this->input->get_post('repo')
		);

		$this->load->library('catalog_search',$params);
		$var_result = $this->catalog_search->v_quick_search($sid);
		$data['variables'] = isset($var_result['rows']) ? $var_result['rows'] : $var_result;
		$this->load->view("catalog_search/var_quick_list", $data); 
	}



	/**
	 * 
	 * Catalog history
	 * 
	 */
	function history()
	{
		$this->load->library("pagination");
		$this->load->model("Catalog_history_model");

		$per_page = $this->input->get("ps");

		if($per_page===FALSE || !is_numeric($per_page)){
			$per_page=100;
		}

		$curr_page=$this->input->get('per_page');
		$filter=array();
		$data['rows']=$this->Catalog_history_model->search($per_page, $curr_page,$filter);
		$total = $this->Catalog_history_model->search_count;

		if ($curr_page>$total){
			$curr_page=$total-$per_page;
			$data['rows']=$this->Catalog_history_model->search($per_page, $curr_page,$filter);
		}

		//set pagination options
		$base_url = site_url('catalog/history');
		$config['base_url'] = $base_url;
		$config['total_rows'] = $total;
		$config['per_page'] = $per_page;
		$config['page_query_string'] = TRUE;
		$config['additional_querystring']=get_querystring( array('sort_by','sort_order','keywords', 'field','ps'));//pass any additional querystrings
		$config['next_link'] = t('page_next');
		$config['num_links'] = 5;
		$config['prev_link'] = t('page_prev');
		$config['first_link'] = t('page_first');
		$config['last_link'] = t('last');
		$config['full_tag_open'] = '<ul class="pagination pagination-md page-nums">' ;
		$config['full_tag_close'] = '</ul>';
		
		$this->pagination->initialize($config);
		$content=$this->load->view('search/history', $data,true);
		$this->template->write('content', $content,true);
		$this->template->write('title', t('catalog_history'),true);
	  	$this->template->render();	
	}


	function export($format='print')
	{
		$output= $this->_search();
		$this->active_tab = $this->validate_tab_type((string) $this->input->get('tab_type'));
		$output['tab_type'] = $this->active_tab;
		$output['facets'] = $this->facets;

		switch($format){
			case 'print':
				$content=$this->load->view('search/surveys', $output,TRUE);
				$this->template->set_template('blank');
				$this->template->write('title', t('studies'),true);
				$this->template->write('content', $content,true);
				$this->template->render();
			break;

			case 'csv':
				$rows=$output['surveys']['rows'];
				$cols=explode(",",'id,idno,title,nation,authoring_entity,year_start,year_end,created,changed');
				$filename='search-'.date("m-d-y-his").'.csv';
				header( 'Content-Type: text/csv; charset=UTF-8' );
				header( 'Content-Disposition: attachment;filename='.$filename);
				$fp = fopen('php://output', 'w');

				echo "\xEF\xBB\xBF"; // UTF-8 BOM

				//add column names
				fputcsv($fp, $cols);

				foreach($rows as $row){
					$data=array();
					foreach($cols as $col){
						$data[$col]=$row[$col];
					}

					if( isset($data['changed'])){
						$data['changed']=date("M-d-y",$data['changed']);
						$data['created']=date("M-d-y",$data['created']);
					}

					fputcsv($fp, $data);
				}

				fclose($fp);

			break;
		}
	}



	/**
	 * 
	 * Get pageview by dataset type
	 * 
	 */
	private function get_type_pageview($type) 
	{
		//default view
		$dataset_view='search/surveys';

		switch($type){
			case 'image':
			case 'video':
			//case 'document':
			//case 'script':
			//case 'timeseries':
				$dataset_view='search/images';
				break;
			/*case 'table':
				$dataset_view='search/tables';
				break;	*/
			default:
				$dataset_view='search/surveys';
				break;
		}

		return $dataset_view;
	}


	function _remap($method)
	{
		$method=strtolower($method);

		if ($method=='search'){
			$this->_set_active_repo($this->input->get("repo"));
			$this->search();
		}
		else if (in_array(($method), array_map('strtolower', get_class_methods($this))) ){
		  $uri = $this->uri->segment_array();
          unset($uri[1]);
          unset($uri[2]);
          call_user_func_array(array($this, $method), $uri);
		}
		else{

			//get repository id
			$repo_code=$this->uri->segment(2);

			//set active repos
			$this->_set_active_repo($method);
			
			//valid repo?
			if ($this->active_repo || $repo_code=='central'){
				//about?
				if ($this->uri->segment(3)=='about'){
					$this->about_repository();
					return;
				}
				//load the default listing page
				$this->index();
			}
			else{
				//show_404();
				$this->index();
			}
		}
	  }
	  

	private function _vue_public_search_ui_active()
	{
		return catalog_public_search_ui() === 'vue';
	}

	private function _set_active_repo($repo)
	{
		$this->load->model("repository_model");
		$repo=(string)$repo;

		$repo=trim(strtolower($repo));
		//get an array of all valid repository names from db
		$repositories=$this->Catalog_model->get_repository_array();
		$repositories[]='central';

		//repo names to lower case
		foreach($repositories as $key=>$value){
			$repositories[$key]=strtolower($value);
		}

		//check if URI matches to a repository name
		if (in_array($repo,$repositories)){
			//repository options
			if ($repo=='central'){
				$this->active_repo=null;
				$this->active_repo_id=null;
				//$this->active_repo=$this->repository_model->get_central_catalog_array();
			}
			else{
				//set active repo
				$this->active_repo=$this->repository_model->get_repository_by_repositoryid($repo);
				$this->active_repo_id=$this->active_repo['repositoryid'];
			}
		}
	}


	function about_repository()
	{		
		$repositoryid=$this->uri->segment(2);
		redirect('collections/'.$repositoryid);		
	}



	/**
	*
	* Perform variable comparison
	*
	**/
	function compare($option=NULL, $format=NULL)
	{		
		$this->lang->load('ddi_fields');
		$this->lang->load('fields_timeseries');
		$this->lang->load('catalog_search');
		$this->load->model("Dataset_model");
		$this->load->model("Variable_model");
		$this->load->model("Data_file_model");
		$this->load->helper("metadata_view");		

		$cookie_value = $this->input->cookie('variable-compare', TRUE);
		$items = array();
		if ($cookie_value !== false && $cookie_value !== null && $cookie_value !== '') {
			foreach (explode(',', (string) $cookie_value) as $value) {
				$value = trim($value);
				if ($value !== '' && strpos($value, '/') !== false) {
					$items[] = $value;
				}
			}
		}
		$list=array();

		//JSON /CSV export
		if ($option=='export'){
			if($format=='json' || $format=='csv'){
				foreach($items as $item=>$value){
					$tmp=explode('/',$value);
					if (isset($tmp[1])){
						$item_data=array();

						$dataset=$this->Dataset_model->get_row($tmp[0]);
						$variable=$this->Variable_model->get_var_by_vid($tmp[0],$tmp[1]);

						$item_data=$variable['metadata'];
						$item_data['sid']=$tmp[0];
						$item_data['survey_idno']=$dataset['idno'];
						
						$list[]=$item_data;
					}
				}

				if ($format=='json'){
					$this->output
						->set_content_type('application/json')
						->set_output(json_encode($list));
					return;
				}
				else if($format=='csv'){
					$this->Variable_model->export($list,'csv');
					return;
				}
			}
		}

		foreach($items as $item=>$value){
			$tmp=explode('/',$value);
			if (isset($tmp[1])){
				$item_data=array(
					'sid'=>$tmp[0], 
					'vid'=>$tmp[1],
					'variable'=>$this->Variable_model->get_var_by_vid($tmp[0],$tmp[1]),
					'file'=>$this->Data_file_model->get_file_by_varid($tmp[0],$tmp[1]),
					'dataset'=>$this->Dataset_model->get_row($tmp[0])
				);

				if (empty($item_data['variable']) || empty($item_data['dataset']) || empty($item_data['file'])) {
					continue;
				}

				$type=isset($item_data['dataset']['type']) ? $item_data['dataset']['type'] : '';
				$view_name=catalog_variable_detail_view($type);
				$item_data['html']=$this->load->view('survey_info/'.$view_name,$item_data,true);
				$list[]=$item_data;
			}
		}		
		
		$data['list']=$list;

		if ($option=='print'){
			if ($format!=='pdf'){
				echo $this->load->view("catalog_search/compare_print",$data,true);exit;
			}
			else if ($format==='pdf'){
				$this->load->library('pdf_export');
				$contents=$this->load->view("catalog_search/compare_print",$data,TRUE);
				$this->pdf_export->create_pdf($contents);
				exit;
			}
		}

		$this->template->set_template('blank');
		$this->template->add_js('javascript/dragtable.js');
		$content=$this->load->view("catalog_search/compare",$data,TRUE);
		$this->template->write('title', t('title_compare_variables'),true);
		$this->template->write('content', $content,true);
	  	$this->template->render();
	}

	/**
	*
	* List all variables selected for comparison
	*
	**/
	function variable_cart()
	{
		$this->lang->load('ddi_fields');
		$this->lang->load('catalog_search');
		$this->load->model("Dataset_model");
		$this->load->model("Variable_model");
		$this->load->model("Data_file_model");
		$this->load->helper("metadata_view");		

		$items=explode(",",$this->input->cookie('variable-compare', TRUE));
		$list=array();

		if (!$items){
			return false;
		}

		foreach($items as $item=>$value){
			$tmp=explode('/',$value);
			if (isset($tmp[1])){
				$variable=$this->Variable_model->variable_basic_info($tmp[0],$tmp[1]);
				if(!empty($variable)){
					$list[]=$variable;
				}
			}
		}
		
		$this->output
			->set_content_type('application/json')
			->set_output(json_encode($list));
		return;
	}


	function idno($codebookid=NULL){
		return $this->study($codebookid); 
	}

	function study($codebookid=NULL)
	{		
		if ($codebookid==NULL){
			show_404();
		}

		$sid=$this->Catalog_model->get_survey_uid($codebookid);

		if ($sid){
			redirect('catalog/'.$sid);
		}
		else{
			show_404();
		}
	}

	
	private function get_featured_study($surveys)
	{
		if (!is_array($surveys)){
			return FALSE;
		}

		$repos=NULL;

		//build an array of repositoryid
		foreach($surveys as $survey){
			if($survey['repositoryid']){
				$repos[]=$survey['repositoryid'];
			}
		}

		if (!$repos){
			return FALSE;
		}
		
		//count values for each repository
		$repo_counts = array_count_values($repos);

		//find the repo with most surveys
		$repositoryid = array_search(max($repo_counts), $repo_counts);

		//echo $repositoryid;

		//get the featured study for the selected repositoryid
		$featured_study=$this->Repository_model->get_featured_study($repositoryid);

		return $featured_study;
	}

}    
